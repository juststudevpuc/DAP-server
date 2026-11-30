<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminClearTelegramTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_clear_telegram_link_and_user_can_link_a_new_account(): void
    {
        Http::fake();

        $admin = User::factory()->create(['role' => 'super_admin']);
        $target = User::factory()->create([
            'telegram_chat_id' => 'old-chat-id',
            'telegram_verify_token' => 'stale-verification-token',
            'telegram_notifications_enabled' => true,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/users/{$target->id}/clear-telegram")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('user.id', $target->id)
            ->assertJsonPath('user.telegram_chat_id', null)
            ->assertJsonPath('user.telegram_verify_token', null)
            ->assertJsonPath('user.telegram_notifications_enabled', true);

        $this->assertDatabaseHas('users', [
            'id' => $target->id,
            'telegram_chat_id' => null,
            'telegram_verify_token' => null,
        ]);

        $target->refresh();
        $linkResponse = $this->actingAs($target, 'sanctum')->getJson('/api/telegram/link');
        $linkResponse->assertOk()->assertJsonPath('is_linked', false);
        $token = $target->fresh()->telegram_verify_token;

        $_ENV['TELEGRAM_WEBHOOK_SECRET'] = 'test-webhook-secret';
        $_SERVER['TELEGRAM_WEBHOOK_SECRET'] = 'test-webhook-secret';
        putenv('TELEGRAM_WEBHOOK_SECRET=test-webhook-secret');
        $this->postJson('/api/telegram/test-webhook-secret/webhook', [
            'message' => [
                'text' => "/start {$token}",
                'chat' => [
                    'id' => 987654321,
                    'first_name' => 'New Telegram Account',
                ],
            ],
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertDatabaseHas('users', [
            'id' => $target->id,
            'telegram_chat_id' => '987654321',
            'telegram_verify_token' => null,
        ]);
    }

    public function test_clear_telegram_returns_not_found_for_unknown_user(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/admin/users/999999/clear-telegram')
            ->assertNotFound()
            ->assertJsonPath('success', false);
    }

    public function test_regular_admin_and_user_cannot_clear_telegram(): void
    {
        $target = User::factory()->create([
            'telegram_chat_id' => 'existing-chat-id',
        ]);

        foreach (['admin', 'user'] as $role) {
            $actor = User::factory()->create(['role' => $role]);

            $this->actingAs($actor, 'sanctum')
                ->patchJson("/api/admin/users/{$target->id}/clear-telegram")
                ->assertForbidden()
                ->assertJsonPath('message', 'Unauthorized. Super Admin access required.');
        }

        $this->assertDatabaseHas('users', [
            'id' => $target->id,
            'telegram_chat_id' => 'existing-chat-id',
        ]);
    }

    public function test_clear_telegram_requires_admin_authentication(): void
    {
        $target = User::factory()->create();

        $this->patchJson("/api/admin/users/{$target->id}/clear-telegram")
            ->assertUnauthorized();
    }
}
