<?php

namespace Tests\Feature;

use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SecurityCenterTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_liveness_check_does_not_query_database_even_with_database_cache(): void
    {
        config(['cache.default' => 'database']);
        DB::enableQueryLog();

        try {
            $this->getJson('/api/health')->assertOk()->assertExactJson(['status' => 'ok']);
            $this->assertSame([], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_registration_is_recorded_and_alerted_only_to_linked_admin_chats(): void
    {
        config(['services.telegram.bot_token' => 'test-bot-token']);
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);
        User::factory()->create([
            'role' => 'admin',
            'telegram_chat_id' => 'authorized-chat',
        ]);
        User::factory()->create([
            'role' => 'user',
            'telegram_chat_id' => 'regular-user-chat',
        ]);

        $this->postJson('/api/register', [
            'name' => 'New Member',
            'email' => 'NEW.MEMBER@example.com',
            'password' => 'secure-password',
            'password_confirmation' => 'secure-password',
        ])->assertCreated()
            ->assertJsonPath('user.email', 'new.member@example.com');

        $this->assertDatabaseHas('security_events', [
            'event_type' => 'registration.created',
            'email' => 'new.member@example.com',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user.registered',
            'subject_type' => User::class,
        ]);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool =>
            $request['chat_id'] === 'authorized-chat'
            && str_contains($request['text'], 'registration created')
        );
    }

    public function test_failed_logins_are_recorded_rate_limited_and_alerted_at_threshold(): void
    {
        config(['services.telegram.bot_token' => 'test-bot-token']);
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);
        User::factory()->create([
            'role' => 'super_admin',
            'telegram_chat_id' => 'admin-chat',
        ]);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/login', [
                'email' => 'unknown@example.com',
                'password' => 'incorrect',
            ])->assertUnauthorized();
        }

        $this->postJson('/api/login', [
            'email' => 'unknown@example.com',
            'password' => 'incorrect',
        ])->assertTooManyRequests()
            ->assertJsonPath('retry_after', fn ($value): bool => $value > 0);

        $this->assertSame(5, SecurityEvent::query()->where('event_type', 'login.failed')->count());
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'login.repeated_failures',
            'severity' => 'high',
        ]);
        Http::assertSentCount(1);
    }

    public function test_account_login_limit_applies_across_different_ips(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$attempt}"])
                ->postJson('/api/login', [
                    'email' => 'distributed@example.com',
                    'password' => 'incorrect',
                ])->assertUnauthorized();
        }

        $this->assertSame(
            5,
            SecurityEvent::query()
                ->where('event_type', 'login.failed')
                ->distinct()
                ->count('ip_address'),
        );

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.6'])
            ->postJson('/api/login', [
                'email' => 'distributed@example.com',
                'password' => 'incorrect',
            ])->assertTooManyRequests();
    }

    public function test_login_records_device_metadata_and_does_not_promote_a_user_by_email(): void
    {
        config(['services.telegram.bot_token' => 'test-bot-token']);
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);
        User::factory()->create([
            'role' => 'super_admin',
            'telegram_chat_id' => 'admin-chat',
        ]);
        $user = User::factory()->create([
            'email' => 'ahseven@trainer.com',
            'password' => Hash::make('secure-password'),
            'role' => 'user',
        ]);

        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/125.0'])
            ->postJson('/api/login', [
                'email' => $user->email,
                'password' => 'secure-password',
            ])->assertOk();

        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Safari/604.1'])
            ->postJson('/api/login', [
                'email' => $user->email,
                'password' => 'secure-password',
            ])->assertOk();

        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $user->id,
            'device_type' => 'mobile',
            'browser' => 'Safari',
            'operating_system' => 'iOS',
        ]);
        $event = SecurityEvent::query()->where('event_type', 'login.suspicious')->firstOrFail();
        $this->assertTrue($event->metadata['new_device']);
        $this->assertSame('user', $user->fresh()->role);
        Http::assertSentCount(1);
    }

    public function test_security_dashboard_is_super_admin_only_and_can_update_alert_settings(): void
    {
        config(['services.telegram.bot_token' => 'test-bot-token']);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/super-admin/security')
            ->assertForbidden();

        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'telegram_chat_id' => 'admin-chat',
        ]);
        $session = $superAdmin->createToken('test-device');
        $session->accessToken->forceFill([
            'ip_address' => '203.0.113.12',
            'user_agent' => 'Mozilla/5.0 Chrome/125.0',
            'device_type' => 'desktop',
            'browser' => 'Chrome',
            'operating_system' => 'Windows',
        ])->saveOrFail();
        SecurityEvent::create([
            'event_type' => 'registration.created',
            'severity' => 'info',
            'email' => 'member@example.com',
            'description' => 'A new workspace account was registered.',
        ]);

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/super-admin/security')
            ->assertOk()
            ->assertJsonPath('stats.active_sessions', 1)
            ->assertJsonPath('stats.new_registrations_7d', 1)
            ->assertJsonPath('sessions.0.browser', 'Chrome')
            ->assertJsonPath('settings.telegram_configured', true)
            ->assertJsonMissingPath('sessions.0.token');

        $this->putJson('/api/super-admin/security/settings', [
            'telegram_alerts_enabled' => false,
        ])->assertOk()->assertJsonPath('telegram_alerts_enabled', false);

        $this->assertDatabaseHas('app_settings', [
            'key' => 'security_telegram_alerts',
            'value' => '0',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $superAdmin->id,
            'action' => 'security.telegram_alerts_changed',
        ]);
    }

    public function test_admin_password_reset_revokes_existing_sessions(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $target = User::factory()->create(['role' => 'user']);
        $session = $target->createToken('existing-device');

        $this->actingAs($superAdmin, 'sanctum')
            ->putJson("/api/admin/users/{$target->id}/reset-password", [
                'password' => 'new-secure-password',
                'password_confirmation' => 'new-secure-password',
            ])->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $session->accessToken->id,
        ]);
    }
}
