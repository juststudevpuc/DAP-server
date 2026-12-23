<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BackupTelegramBotTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.telegram_backup.bot_token' => '123456:backup-test-token',
            'services.telegram_backup.webhook_secret' => 'backup-test-secret',
            'services.telegram_backup.admin_ids' => ['123456789'],
            'services.telegram_backup.channel_id' => '-100123456789',
            'services.backup_github.token' => 'mock-github-token',
            'services.backup_github.repository' => 'example/dap',
            'services.backup_github.ref' => 'main',
        ]);

        // The webhook must work even when Neon is unavailable.
        DB::shouldReceive('connection')->never();
        Http::preventStrayRequests();
        Http::fake([
            'https://api.telegram.org/bot123456:backup-test-token/sendMessage' => Http::response(['ok' => true]),
            'https://api.telegram.org/bot123456:backup-test-token/answerCallbackQuery' => Http::response(['ok' => true]),
        ]);
    }

    public function test_admin_can_open_menu_with_all_twelve_buttons_without_database_access(): void
    {
        foreach (['/start', '/menu', '/help'] as $command) {
            $this->postJson('/api/backup-telegram/webhook', [
                'message' => [
                    'from' => ['id' => 123456789],
                    'chat' => ['id' => 123456789, 'type' => 'private'],
                    'text' => $command,
                ],
            ], $this->headers())->assertOk();
        }

        Http::assertSentCount(3);
        Http::assertSent(function (Request $request) {
            $buttons = array_merge(...$request['reply_markup']['inline_keyboard']);

            return str_ends_with($request->url(), '/sendMessage')
                && $request['chat_id'] === 123456789
                && array_column($buttons, 'callback_data') === [
                    'backup_now', 'history', 'export_sql', 'export_csv', 'verify', 'download',
                    'ai_summary', 'compute', 'schedule', 'statistics', 'restore_test', 'failure_alerts',
                ];
        });
    }

    public function test_wrong_or_unconfigured_webhook_secret_is_rejected(): void
    {
        $this->postJson('/api/backup-telegram/webhook', [])->assertForbidden();
        $this->postJson('/api/backup-telegram/webhook', [], [
            'X-Telegram-Bot-Api-Secret-Token' => 'wrong-secret',
        ])->assertForbidden();

        config(['services.telegram_backup.webhook_secret' => '']);
        $this->postJson('/api/backup-telegram/webhook', [])->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_non_admin_group_and_mismatched_private_chat_cannot_open_menu(): void
    {
        foreach ([
            [987654321, 987654321, 'private'],
            [123456789, -100123456789, 'supergroup'],
            [123456789, 987654321, 'private'],
        ] as [$userId, $chatId, $chatType]) {
            $this->postJson('/api/backup-telegram/webhook', [
                'message' => [
                    'from' => ['id' => $userId],
                    'chat' => ['id' => $chatId, 'type' => $chatType],
                    'text' => '/menu',
                ],
            ], $this->headers())->assertOk();
        }

        Http::assertNothingSent();
    }

    public function test_admin_callback_acknowledges_future_feature_and_unknown_action(): void
    {
        foreach (['compute' => 'Phase 5', 'ai_summary' => 'Phase 6', 'unexpected' => 'Unknown menu action'] as $action => $expected) {
            $this->postJson('/api/backup-telegram/webhook', $this->callbackPayload(123456789, $action), $this->headers())
                ->assertOk();

            Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/answerCallbackQuery')
                && $request['callback_query_id'] === 'callback-test'
                && str_contains($request['text'], $expected));
        }

        Http::assertSentCount(3);
    }

    public function test_callback_from_non_admin_or_group_is_denied(): void
    {
        $this->postJson('/api/backup-telegram/webhook', $this->callbackPayload(987654321, 'backup_now'), $this->headers())
            ->assertOk();

        $groupCallback = $this->callbackPayload(123456789, 'backup_now');
        $groupCallback['callback_query']['message']['chat'] = ['id' => -100123456789, 'type' => 'supergroup'];
        $this->postJson('/api/backup-telegram/webhook', $groupCallback, $this->headers())->assertOk();

        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertStringEndsWith('/answerCallbackQuery', $request->url());
            $this->assertSame('Access denied.', $request['text']);
        }
    }

    public function test_missing_admin_configuration_fails_closed(): void
    {
        config(['services.telegram_backup.admin_ids' => []]);

        $this->postJson('/api/backup-telegram/webhook', $this->callbackPayload(123456789, 'backup_now'), $this->headers())
            ->assertOk();

        Http::assertSent(fn (Request $request) => $request['text'] === 'Access denied.');
    }

    public function test_backup_button_requires_confirmation_before_dispatch(): void
    {
        $this->postJson('/api/backup-telegram/webhook', $this->callbackPayload(123456789, 'backup_now'), $this->headers())
            ->assertOk();

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sendMessage')
            && $request['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'backup_confirm');
        Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.github.com/'));
    }

    public function test_confirmed_backup_dispatches_workflow_without_database_access(): void
    {
        Http::fake(['https://api.github.com/repos/example/dap/actions/workflows/*/dispatches' => Http::response(['workflow_run_id' => 123], 200)]);

        $this->postJson('/api/backup-telegram/webhook', $this->callbackPayload(123456789, 'backup_confirm'), $this->headers())
            ->assertOk();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/neon-telegram-backup.yml/dispatches')
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer mock-github-token')
            && $request['ref'] === 'main');
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/answerCallbackQuery')
            && str_contains($request['text'], 'Backup request accepted'));
    }

    public function test_failed_dispatch_reports_failure_and_does_not_claim_success(): void
    {
        Http::fake(['https://api.github.com/repos/example/dap/actions/workflows/*/dispatches' => Http::response([], 403)]);

        $this->postJson('/api/backup-telegram/webhook', $this->callbackPayload(123456789, 'backup_confirm'), $this->headers())
            ->assertOk();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/answerCallbackQuery')
            && str_contains($request['text'], 'could not be confirmed'));
    }

    public function test_schedule_status_and_updates_use_only_github(): void
    {
        $url = 'https://api.github.com/repos/example/dap/actions/variables/BACKUP_SCHEDULE_ENABLED';
        Http::fake([$url => Http::sequence()->push(['value' => 'false'])->push('', 204)->push('', 204)]);

        foreach (['schedule', 'schedule_enable', 'schedule_disable'] as $action) {
            $this->postJson('/api/backup-telegram/webhook', $this->callbackPayload(123456789, $action), $this->headers())
                ->assertOk();
        }

        Http::assertSent(fn (Request $request) => $request->url() === $url && $request->method() === 'GET');
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'Manual-only')
            && $request['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'schedule_enable');
        foreach (['true', 'false'] as $value) {
            Http::assertSent(fn (Request $request) => $request->url() === $url
                && $request->method() === 'PATCH' && $request['value'] === $value);
        }
    }

    public function test_unauthorized_administrative_actions_do_not_contact_github(): void
    {
        foreach (['backup_confirm', 'schedule', 'schedule_enable', 'schedule_disable', 'history', 'archive_download:123', 'archive_verify:123', 'archive_export_sql:123', 'archive_export_csv:123'] as $action) {
            $this->postJson('/api/backup-telegram/webhook', $this->callbackPayload(987654321, $action), $this->headers())
                ->assertOk();
        }

        Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.github.com/'));
    }

    public function test_history_lists_delivered_backups_and_excludes_daily_limit_skips(): void
    {
        Http::fake([
            'https://api.github.com/repos/example/dap/actions/workflows/neon-telegram-backup.yml/runs*' => Http::response(['workflow_runs' => [
                ['id' => 123, 'updated_at' => '2026-12-23T15:00:00Z'],
                ['id' => 124, 'updated_at' => '2026-12-23T16:00:00Z'],
            ]]),
            'https://api.github.com/repos/example/dap/actions/runs/123/jobs*' => Http::response($this->backupJob()),
            'https://api.github.com/repos/example/dap/actions/runs/124/jobs*' => Http::response($this->backupJob('skipped')),
        ]);

        $this->postJson('/api/backup-telegram/webhook', $this->callbackPayload(123456789, 'history'), $this->headers())->assertOk();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sendMessage')
            && $request['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'archive_download:123'
            && $request['reply_markup']['inline_keyboard'][0][1]['callback_data'] === 'archive_verify:123'
            && ! str_contains($request['text'], '124'));
    }

    public function test_download_forwards_original_encrypted_file_to_authorized_admin(): void
    {
        $this->fakeArchive('encrypted-data');

        $this->postJson('/api/backup-telegram/webhook', $this->callbackPayload(123456789, 'archive_download:123'), $this->headers())->assertOk();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/forwardMessage')
            && $request['from_chat_id'] === '-100123456789' && $request['chat_id'] === 123456789 && $request['message_id'] === 42);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/getFile'));
    }

    public function test_verify_hashes_actual_telegram_file_and_reports_match(): void
    {
        $this->fakeArchive('encrypted-data');

        $this->postJson('/api/backup-telegram/webhook', $this->callbackPayload(123456789, 'archive_verify:123'), $this->headers())->assertOk();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sendMessage') && str_contains($request['text'], 'SHA-256 PASSED'));
    }

    public function test_verify_reports_mismatch_for_changed_bytes_of_same_size(): void
    {
        $this->fakeArchive('encrypted-data', 'encrypted-xxxx');

        $this->postJson('/api/backup-telegram/webhook', $this->callbackPayload(123456789, 'archive_verify:123'), $this->headers())->assertOk();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sendMessage') && str_contains($request['text'], 'SHA-256 MISMATCH'));
    }

    public function test_verify_large_archive_explains_limit_without_downloading(): void
    {
        $this->fakeArchive('encrypted-data', null, 21000000);

        $this->postJson('/api/backup-telegram/webhook', $this->callbackPayload(123456789, 'archive_verify:123'), $this->headers())->assertOk();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sendMessage') && str_contains($request['text'], '20 MB'));
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/forwardMessage') || str_ends_with($request->url(), '/getFile'));
    }

    public function test_sql_and_csv_exports_dispatch_only_offline_workflow_with_verified_source_metadata(): void
    {
        $this->fakeArchive('encrypted-data');
        Http::fake(['https://api.github.com/repos/example/dap/actions/workflows/neon-telegram-export.yml/dispatches' => Http::response(['workflow_run_id' => 555], 200)]);

        foreach (['sql', 'csv'] as $format) {
            $this->postJson('/api/backup-telegram/webhook', $this->callbackPayload(123456789, "archive_export_{$format}:123"), $this->headers())->assertOk();
            Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/neon-telegram-export.yml/dispatches')
                && $request['inputs']['format'] === $format
                && $request['inputs']['file_id'] === 'mock-file-id'
                && $request['inputs']['sha256'] === hash('sha256', 'encrypted-data')
                && $request['inputs']['size'] === (string) strlen('encrypted-data'));
        }

        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/neon-telegram-backup.yml/dispatches'));
    }

    public function test_large_backup_export_is_rejected_before_workflow_dispatch(): void
    {
        $this->fakeArchive('encrypted-data', null, 21000000);

        $this->postJson('/api/backup-telegram/webhook', $this->callbackPayload(123456789, 'archive_export_csv:123'), $this->headers())->assertOk();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sendMessage') && str_contains($request['text'], '20 MB'));
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/dispatches'));
    }

    private function backupJob(string $conclusion = 'success'): array
    {
        return ['jobs' => [['id' => 321, 'steps' => [[
            'name' => 'Create and deliver encrypted backup', 'conclusion' => $conclusion, 'completed_at' => '2026-12-23T15:00:00Z',
        ]]]]];
    }

    private function fakeArchive(string $expected, ?string $actual = null, ?int $reportedSize = null): void
    {
        $filename = 'dap_prod_2026-12-23_15-00-00.dump.enc';
        $size = $reportedSize ?? strlen($expected);
        $sha = hash('sha256', $expected);
        Http::fake([
            'https://api.github.com/repos/example/dap/actions/runs/123' => Http::response(['path' => '.github/workflows/neon-telegram-backup.yml@main']),
            'https://api.github.com/repos/example/dap/actions/runs/123/jobs*' => Http::response($this->backupJob()),
            'https://api.github.com/repos/example/dap/actions/jobs/321/logs' => Http::response("Encrypted SHA-256   : {$sha}\nDocument          : {$filename}\nDocument size     : {$size} bytes\nMessage ID        : 42\nDelivery status   : SUCCESS\n"),
            'https://api.telegram.org/bot123456:backup-test-token/forwardMessage' => Http::response(['ok' => true, 'result' => ['document' => [
                'file_name' => $filename, 'file_size' => $size, 'file_id' => 'mock-file-id',
            ]]]),
            'https://api.telegram.org/bot123456:backup-test-token/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'documents/file_1.enc']]),
            'https://api.telegram.org/file/bot123456:backup-test-token/documents/file_1.enc' => Http::response($actual ?? $expected),
        ]);
    }

    private function headers(): array
    {
        return ['X-Telegram-Bot-Api-Secret-Token' => 'backup-test-secret'];
    }

    private function callbackPayload(int $userId, string $action): array
    {
        return ['callback_query' => [
            'id' => 'callback-test',
            'from' => ['id' => $userId],
            'message' => ['chat' => ['id' => $userId, 'type' => 'private']],
            'data' => $action,
        ]];
    }
}
