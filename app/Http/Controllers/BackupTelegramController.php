<?php

namespace App\Http\Controllers;

use App\Services\BackupWorkflowService;
use Illuminate\Http\Client\ConnectionException;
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
            'text' => "DAP Database Assistant\nBackup Now and Backup Schedule are available. More features will be enabled in later phases.",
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
        $token = (string) config('services.telegram_backup.bot_token');
        if ($token === '') {
            return response()->json(['ok' => false], 503);
        }

        try {
            $response = Http::connectTimeout(3)->timeout(8)
                ->post("https://api.telegram.org/bot{$token}/{$method}", $data);
        } catch (ConnectionException) {
            return response()->json(['ok' => false], 502);
        }

        $success = $response->successful() && $response->json('ok') === true;

        return response()->json(['ok' => $success], $success ? 200 : 502);
    }
}
