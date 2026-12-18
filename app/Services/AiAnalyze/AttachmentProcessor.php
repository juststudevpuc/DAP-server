<?php

namespace App\Services\AiAnalyze;

use App\Exceptions\AiAnalyzeException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

class AttachmentProcessor
{
    private const TEXT_EXTENSIONS = ['txt', 'md', 'csv', 'json', 'xml', 'html', 'log'];

    private const TEXT_MIMES = [
        'application/json',
        'application/xml',
        'application/csv',
        'application/x-ndjson',
    ];

    private const INLINE_MIMES = [
        'application/pdf',
        'image/png',
        'image/jpeg',
        'image/webp',
    ];

    /**
     * @return array{files: array<int, array{name: string, mime: string, size: int}>, inline_parts: array<int, array<string, mixed>>, text: string}
     */
    public function process(Request $request): array
    {
        $files = $request->file('files', []);
        if ($files instanceof UploadedFile) {
            $files = [$files];
        }
        if (! is_array($files)) {
            $files = [];
        }

        $metadata = [];
        $inlineParts = [];
        $blocks = [];
        $totalChars = 0;

        $maxFileChars = max(1000, (int) config('services.ai_analyze.max_file_chars', 20000));
        $maxTotalChars = max(1000, (int) config('services.ai_analyze.max_attachment_chars', 40000));

        foreach ($files as $file) {
            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                throw new AiAnalyzeException(
                    'One or more attached files could not be uploaded.',
                    422,
                    'invalid_attachment'
                );
            }

            $name = $file->getClientOriginalName() ?: 'file';
            $extension = strtolower((string) $file->getClientOriginalExtension());
            $mime = $file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream';
            $size = (int) ($file->getSize() ?: 0);

            $metadata[] = [
                'name' => $name,
                'mime' => $mime,
                'size' => $size,
            ];

            if ($this->isTextFile($extension, $mime)) {
                $raw = file_get_contents($file->getRealPath());
                if ($raw === false) {
                    throw new AiAnalyzeException(
                        "Unable to read attached file {$name}.",
                        422,
                        'invalid_attachment'
                    );
                }
                if (! mb_check_encoding($raw, 'UTF-8')) {
                    throw new AiAnalyzeException(
                        "Attached text file {$name} must be UTF-8 encoded.",
                        422,
                        'invalid_attachment'
                    );
                }

                $remaining = $maxTotalChars - $totalChars;
                if ($remaining <= 0) {
                    $blocks[] = "--- FILE: {$name} ({$mime}) omitted: attachment character limit reached ---";

                    continue;
                }

                $cap = min($maxFileChars, $remaining);
                $content = mb_substr($raw, 0, $cap);
                $truncated = mb_strlen($raw) > mb_strlen($content);
                $totalChars += mb_strlen($content);

                $blocks[] = "--- FILE: {$name} ({$mime}, {$size} bytes) ---\n"
                    .$content
                    .($truncated ? "\n[truncated]" : '');

                continue;
            }

            if (in_array($mime, self::INLINE_MIMES, true)) {
                $raw = file_get_contents($file->getRealPath());
                if ($raw === false) {
                    throw new AiAnalyzeException(
                        "Unable to read attached file {$name}.",
                        422,
                        'invalid_attachment'
                    );
                }

                $inlineParts[] = [
                    'inline_data' => [
                        'mime_type' => $mime,
                        'data' => base64_encode($raw),
                    ],
                ];
                $blocks[] = "--- FILE: {$name} ({$mime}, {$size} bytes) provided as an inline attachment ---";

                continue;
            }

            throw new AiAnalyzeException(
                "Unsupported attachment type for {$name}.",
                422,
                'unsupported_attachment'
            );
        }

        return [
            'files' => $metadata,
            'inline_parts' => $inlineParts,
            'text' => implode("\n\n", $blocks),
        ];
    }

    private function isTextFile(string $extension, string $mime): bool
    {
        return in_array($extension, self::TEXT_EXTENSIONS, true)
            || str_starts_with($mime, 'text/')
            || in_array($mime, self::TEXT_MIMES, true);
    }
}
