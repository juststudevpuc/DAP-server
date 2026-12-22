<?php

namespace App\Services\Security;

class SecurityTelemetrySanitizer
{
    public function path(?string $path): string
    {
        $path = (string) ($path ?? '/');
        $parsed = parse_url($path, PHP_URL_PATH);
        $path = is_string($parsed) && $parsed !== '' ? $parsed : '/';

        // Redact emails embedded in paths and webhook secrets.
        $path = (string) preg_replace(
            '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
            '[redacted-email]',
            $path,
        );
        $path = (string) preg_replace(
            '#/telegram/[^/]+/webhook#i',
            '/telegram/[redacted]/webhook',
            $path,
        );

        return mb_substr($path, 0, 2048);
    }

    public function userAgent(?string $userAgent): ?string
    {
        if ($userAgent === null || $userAgent === '') {
            return null;
        }

        $userAgent = (string) preg_replace(
            '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
            '[redacted-email]',
            $userAgent,
        );

        return mb_substr($userAgent, 0, 512);
    }

    public function metadata(array $metadata, int $depth = 0): array
    {
        $clean = [];

        foreach ($metadata as $key => $value) {
            if (count($clean) >= 50) {
                break;
            }

            $keyString = (string) $key;
            if (preg_match('/password|passwd|secret|token|authorization|cookie|api[_-]?key|email|phone/i', $keyString)) {
                $clean[$keyString] = '[redacted]';

                continue;
            }

            if (is_array($value)) {
                if ($depth >= 4) {
                    continue;
                }
                $clean[$keyString] = $this->metadata($value, $depth + 1);

                continue;
            }

            if (is_string($value)) {
                $value = (string) preg_replace(
                    '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
                    '[redacted-email]',
                    $value,
                );
                $clean[$keyString] = mb_substr($value, 0, 500);

                continue;
            }

            if (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
                $clean[$keyString] = $value;
            }
        }

        return $clean;
    }

    public function countryCode(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = strtoupper(trim($value));

        return preg_match('/^[A-Z]{2}$/', $value) === 1 ? $value : null;
    }
}
