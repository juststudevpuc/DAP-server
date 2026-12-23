<?php

namespace App\Http\Controllers;

use App\Services\BackupWorkflowService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class BackupTelegramController extends Controller
{
    public function __construct(private readonly BackupWorkflowService $workflow) {}

    private const MENU_ACTIONS = [
        'backup_now' => ['📦 Backup Now', 2],
        'history' => ['📁 Backup History', 3],
        'export_sql' => ['📄 Export SQL', 4],
        'export_csv' => ['📊 Export CSV', 4],
        'verify' => ['🛡️ Verify Backup', 3],
        'download' => ['📥 Download Backup', 3],
        'ai_summary' => ['🤖 AI Health Summary', 6],
        'compute' => ['📈 Compute Usage', 5],
        'schedule' => ['⏰ Backup Schedule', 2],
        'statistics' => ['📋 Database Statistics', 5],
        'restore_test' => ['🔄 Restore Test', 6],
        'failure_alerts' => ['🔔 Failure Alerts', 5],
    ];

    public function handleWebhook(Request $request): JsonResponse
    {
        $secret = (string) config('services.telegram_backup.webhook_secret');
        $providedSecret = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

        abort_unless($secret !== '' && hash_equals($secret, $providedSecret), 403);

        if ($request->has('callback_query')) {
            return $this->handleCallback($request);
        }

        $chatId = $request->input('message.chat.id');
        if (! $this->isAdministrator($request->input('message.from.id'), $chatId, $request->input('message.chat.type'))) {
            return response()->json(['ok' => true]);
        }

        $text = $request->input('message.text');
        if (! is_string($text) || ! in_array(trim($text), ['/start', '/menu', '/help'], true)) {
            return response()->json(['ok' => true]);
        }

        $buttons = [];
        foreach (self::MENU_ACTIONS as $action => [$label]) {
            $buttons[] = ['text' => $label, 'callback_data' => $action];
        }

        return $this->telegramReply('sendMessage', [
            'chat_id' => $chatId,
            'text' => "DAP Database Assistant\nBackup, Schedule, History, Download, Verify, SQL and CSV exports are available.",
            'reply_markup' => ['inline_keyboard' => array_chunk($buttons, 2)],
        ]);
    }

    private function handleCallback(Request $request): JsonResponse
    {
        $callbackId = $request->input('callback_query.id');
        if (! is_string($callbackId) || $callbackId === '') {
            return response()->json(['ok' => true]);
        }

        $authorized = $this->isAdministrator(
            $request->input('callback_query.from.id'),
            $request->input('callback_query.message.chat.id'),
            $request->input('callback_query.message.chat.type'),
        );

        $action = $request->input('callback_query.data');
        $message = 'Access denied.';
        if ($authorized) {
            if ($action === 'backup_now') {
                return $this->showBackupConfirmation($callbackId, $request->input('callback_query.message.chat.id'));
            }

            if ($action === 'backup_confirm') {
                $message = $this->workflow->dispatch();
                return $this->answerCallback($callbackId, $message);
            }

            if ($action === 'schedule') {
                return $this->showSchedule($callbackId, $request->input('callback_query.message.chat.id'));
            }

            if (in_array($action, ['schedule_enable', 'schedule_disable'], true)) {
                $enabled = $action === 'schedule_enable';
                $message = $this->workflow->setScheduleEnabled($enabled)
                    ? ($enabled ? 'Daily backup enabled at 11:59 PM (UTC+7).' : 'Daily backup disabled. Manual backups are available.')
                    : 'Schedule update could not be confirmed. Check GitHub settings.';

                return $this->answerCallback($callbackId, $message);
            }

            if (in_array($action, ['history', 'download', 'verify', 'export_sql', 'export_csv'], true)) {
                return $this->showHistory($callbackId, $request->input('callback_query.message.chat.id'), $action, 1);
            }

            if (is_string($action) && preg_match('/^(history|download|verify|export_sql|export_csv)_page:([1-9][0-9]{0,3})$/D', $action, $parts)) {
                return $this->showHistory($callbackId, $request->input('callback_query.message.chat.id'), $parts[1], (int) $parts[2]);
            }

            if (is_string($action) && preg_match('/^archive_(download|verify):([1-9][0-9]{0,17})$/D', $action, $parts)) {
                return $this->deliverArchive($callbackId, $request->input('callback_query.message.chat.id'), (int) $parts[2], $parts[1] === 'verify');
            }

            if (is_string($action) && preg_match('/^archive_export_(sql|csv):([1-9][0-9]{0,17})$/D', $action, $parts)) {
                return $this->requestConversion($callbackId, $request->input('callback_query.message.chat.id'), (int) $parts[2], $parts[1]);
            }

            $message = 'Unknown menu action. Send /menu to refresh.';
            if (is_string($action) && isset(self::MENU_ACTIONS[$action])) {
                [$label, $phase] = self::MENU_ACTIONS[$action];
                $message = "{$label} will be enabled in Phase {$phase}.";
            }
        }

        return $this->answerCallback($callbackId, $message);
    }

    private function answerCallback(string $callbackId, string $message): JsonResponse
    {
        return $this->telegramReply('answerCallbackQuery', [
            'callback_query_id' => $callbackId,
            'text' => $message,
            'show_alert' => true,
        ]);
    }

    private function showBackupConfirmation(string $callbackId, int|string $chatId): JsonResponse
    {
        $this->answerCallback($callbackId, 'Confirm when ready to back up.');

        return $this->telegramReply('sendMessage', [
            'chat_id' => $chatId,
            'text' => 'Create today’s encrypted database backup? Choose a time when your DAP system is already active to reduce extra Neon compute time.',
            'reply_markup' => ['inline_keyboard' => [[
                ['text' => 'Confirm backup', 'callback_data' => 'backup_confirm'],
            ]]],
        ]);
    }

    private function showSchedule(string $callbackId, int|string $chatId): JsonResponse
    {
        $enabled = $this->workflow->scheduleEnabled();
        if ($enabled === null) {
            return $this->answerCallback($callbackId, 'Schedule status unavailable. Check the GitHub repository variable and token.');
        }

        $this->answerCallback($callbackId, 'Backup schedule loaded.');

        return $this->telegramReply('sendMessage', [
            'chat_id' => $chatId,
            'text' => $enabled
                ? 'Automatic backup enabled at 11:59 PM (UTC+7). Manual backup remains available.'
                : 'Manual-only backup mode is active. Automatic backup is disabled.',
            'reply_markup' => ['inline_keyboard' => [[
                ['text' => 'Enable automatic backup', 'callback_data' => 'schedule_enable'],
                ['text' => 'Disable automatic backup', 'callback_data' => 'schedule_disable'],
            ]]],
        ]);
    }

    private function showHistory(string $callbackId, int|string $chatId, string $mode, int $page): JsonResponse
    {
        $this->answerCallback($callbackId, 'Loading backup history…');
        $history = $this->workflow->history($page);
        if ($history === null) {
            return $this->telegramReply('sendMessage', ['chat_id' => $chatId, 'text' => 'Backup history is unavailable. Check GitHub access and try again.']);
        }

        $title = match ($mode) {
            'download' => 'Choose a backup to download',
            'verify' => 'Choose a backup to verify',
            'export_sql' => 'Choose an existing backup to export as encrypted SQL',
            'export_csv' => 'Choose an existing backup to export as encrypted CSV',
            default => 'Backup history (UTC+7)',
        };
        $lines = [$title, 'Page '.$page];
        $buttons = [];
        foreach ($history['backups'] as $backup) {
            $id = $backup['id'];
            $date = \Illuminate\Support\Carbon::parse($backup['date'])->setTimezone('Asia/Bangkok')->format('Y-m-d H:i');
            $lines[] = "{$date} · Run {$id}";
            $row = [];
            if (in_array($mode, ['export_sql', 'export_csv'], true)) {
                $row[] = ['text' => "📄 {$date}", 'callback_data' => "archive_{$mode}:{$id}"];
                $buttons[] = $row;
                continue;
            }
            if ($mode !== 'verify') {
                $row[] = ['text' => "📥 {$date}", 'callback_data' => "archive_download:{$id}"];
            }
            if ($mode !== 'download') {
                $row[] = ['text' => "🛡️ {$date}", 'callback_data' => "archive_verify:{$id}"];
            }
            $buttons[] = $row;
        }
        if ($history['backups'] === []) {
            $lines[] = 'No successful deliveries on this page.';
        }

        $navigation = [];
        if ($page > 1) {
            $navigation[] = ['text' => 'Previous', 'callback_data' => "{$mode}_page:".($page - 1)];
        }
        if ($history['has_next'] && $page < 9999) {
            $navigation[] = ['text' => 'Next', 'callback_data' => "{$mode}_page:".($page + 1)];
        }
        if ($navigation !== []) {
            $buttons[] = $navigation;
        }

        return $this->telegramReply('sendMessage', [
            'chat_id' => $chatId,
            'text' => implode("\n", $lines),
            'reply_markup' => ['inline_keyboard' => $buttons],
        ]);
    }

    private function deliverArchive(string $callbackId, int|string $chatId, int $runId, bool $verify): JsonResponse
    {
        $this->answerCallback($callbackId, $verify ? 'Verifying the encrypted archive…' : 'Retrieving the encrypted archive…');
        $channel = (string) config('services.telegram_backup.channel_id');
        $metadata = $this->workflow->metadata($runId);
        if (! preg_match('/^-100[0-9]+$/D', $channel) || $metadata === null) {
            return $this->telegramReply('sendMessage', ['chat_id' => $chatId, 'text' => 'Backup metadata is unavailable. Check the channel ID and retained GitHub run logs.']);
        }

        if ($verify && $metadata['size'] > 20000000) {
            return $this->telegramReply('sendMessage', ['chat_id' => $chatId, 'text' => "This backup exceeds Telegram’s 20 MB bot download limit. Use Download Backup and compare its SHA-256 locally.\nExpected: {$metadata['sha256']}"]);
        }

        // Forwarding the original channel post returns its document file ID,
        // including for backups created before this feature was deployed.
        $document = $this->forwardArchive($chatId, $channel, $metadata);
        if ($document === null) {
            return $this->telegramReply('sendMessage', ['chat_id' => $chatId, 'text' => 'The original Telegram backup could not be retrieved or its file metadata differs from GitHub.']);
        }

        if (! $verify) {
            return $this->telegramReply('sendMessage', ['chat_id' => $chatId, 'text' => "Encrypted backup retrieved.\nSHA-256: {$metadata['sha256']}"]);
        }

        $fileId = $document['file_id'] ?? null;
        $actual = is_string($fileId) ? $this->archiveHash($fileId, $metadata['size']) : null;
        $status = $actual === null ? '⚠️ Verification unavailable' : (hash_equals($metadata['sha256'], $actual) ? '✅ SHA-256 PASSED' : '❌ SHA-256 MISMATCH');

        return $this->telegramReply('sendMessage', [
            'chat_id' => $chatId,
            'text' => "{$status}\nFile: {$metadata['filename']}\nExpected: {$metadata['sha256']}\nActual: ".($actual ?? 'Unavailable'),
        ]);
    }

    private function requestConversion(string $callbackId, int|string $chatId, int $runId, string $format): JsonResponse
    {
        $this->answerCallback($callbackId, 'Preparing offline conversion…');
        $channel = (string) config('services.telegram_backup.channel_id');
        $metadata = $this->workflow->metadata($runId);
        if (! preg_match('/^-100[0-9]+$/D', $channel) || $metadata === null) {
            return $this->telegramReply('sendMessage', ['chat_id' => $chatId, 'text' => 'Backup metadata is unavailable. Check the backup channel and GitHub history.']);
        }
        if ($metadata['size'] > 20000000) {
            return $this->telegramReply('sendMessage', ['chat_id' => $chatId, 'text' => 'This backup exceeds the Telegram bot download limit of 20 MB. Download and convert it locally.']);
        }

        $document = $this->forwardArchive($chatId, $channel, $metadata);
        $fileId = $document['file_id'] ?? null;
        if (! is_string($fileId) || $fileId === '') {
            return $this->telegramReply('sendMessage', ['chat_id' => $chatId, 'text' => 'The original encrypted backup could not be retrieved.']);
        }

        $accepted = $this->workflow->dispatchConversion($format, $fileId, $metadata);
        $message = $accepted
            ? strtoupper($format).' conversion requested. The encrypted result will arrive in the private backup channel.'
            : 'Conversion request could not be confirmed. Check GitHub Actions before retrying.';

        return $this->telegramReply('sendMessage', ['chat_id' => $chatId, 'text' => $message]);
    }

    private function forwardArchive(int|string $chatId, string $channel, array $metadata): ?array
    {
        $forwarded = $this->telegramResponse('forwardMessage', [
            'chat_id' => $chatId,
            'from_chat_id' => $channel,
            'message_id' => $metadata['message_id'],
        ]);
        $document = $forwarded?->json('result.document');
        if (! $forwarded?->successful() || $forwarded->json('ok') !== true || ! is_array($document)
            || ($document['file_name'] ?? null) !== $metadata['filename']
            || ($document['file_size'] ?? null) !== $metadata['size']) {
            return null;
        }

        return $document;
    }

    private function archiveHash(string $fileId, int $expectedSize): ?string
    {
        $file = $this->telegramResponse('getFile', ['file_id' => $fileId]);
        $path = $file?->json('result.file_path');
        if (! $file?->successful() || $file->json('ok') !== true || ! is_string($path)
            || ! preg_match('#^[A-Za-z0-9_-]+/[A-Za-z0-9_.-]+$#D', $path)) {
            return null;
        }

        $token = (string) config('services.telegram_backup.bot_token');
        try {
            $response = Http::connectTimeout(3)->timeout(25)->withOptions(['stream' => true, 'allow_redirects' => false])
                ->get("https://api.telegram.org/file/bot{$token}/{$path}");
            if (! $response->ok()) {
                return null;
            }

            $stream = $response->toPsrResponse()->getBody();
            $hash = hash_init('sha256');
            $bytes = 0;
            try {
                while (! $stream->eof()) {
                    $chunk = $stream->read(65536);
                    $bytes += strlen($chunk);
                    if ($bytes > 20000000 || ($chunk === '' && ! $stream->eof())) {
                        return null;
                    }
                    hash_update($hash, $chunk);
                }
                return $bytes === $expectedSize ? hash_final($hash) : null;
            } finally {
                $stream->close();
            }
        } catch (\Throwable) {
            return null;
        }
    }

    private function isAdministrator(mixed $userId, mixed $chatId, mixed $chatType): bool
    {
        return $chatType === 'private'
            && (is_int($userId) || is_string($userId))
            && (is_int($chatId) || is_string($chatId))
            && preg_match('/^[1-9][0-9]*$/D', (string) $userId) === 1
            && (string) $userId === (string) $chatId
            && in_array((string) $userId, config('services.telegram_backup.admin_ids', []), true);
    }

    private function telegramReply(string $method, array $data): JsonResponse
    {
        $response = $this->telegramResponse($method, $data);
        $success = $response?->successful() && $response->json('ok') === true;

        return response()->json(['ok' => $success], $success ? 200 : 502);
    }

    private function telegramResponse(string $method, array $data): ?Response
    {
        $token = (string) config('services.telegram_backup.bot_token');
        if ($token === '') {
            return null;
        }

        try {
            return Http::connectTimeout(3)->timeout(8)
                ->post("https://api.telegram.org/bot{$token}/{$method}", $data);
        } catch (ConnectionException) {
            return null;
        }
    }
}
