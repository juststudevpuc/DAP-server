<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SuperAdminModulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_overview_returns_real_user_and_telegram_counts(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        User::factory()->create(['role' => 'admin', 'telegram_chat_id' => 'chat-1']);
        User::factory()->create(['role' => 'user']);

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/super-admin/overview')
            ->assertOk()
            ->assertJsonPath('stats.total_users', 3)
            ->assertJsonPath('stats.admins', 2)
            ->assertJsonPath('stats.telegram_linked', 1)
            ->assertJsonPath('stats.telegram_percent', 33.3)
            ->assertJsonCount(3, 'recent_users');

        $this->getJson('/api/user')
            ->assertOk()
            ->assertJsonMissingPath('department_id');
    }

    public function test_settings_are_validated_persisted_and_audited(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $payload = [
            'workspace_name' => 'DAP Workspace',
            'timezone' => 'Asia/Phnom_Penh',
            'telegram_daily_ping' => true,
            'telegram_weekly_summary' => false,
            'enforce_2fa_super_admin' => true,
        ];

        $this->actingAs($superAdmin, 'sanctum')
            ->putJson('/api/super-admin/settings', $payload)
            ->assertOk()
            ->assertExactJson($payload);

        $this->assertDatabaseHas('app_settings', [
            'key' => 'workspace_name',
            'value' => 'DAP Workspace',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $superAdmin->id,
            'action' => 'settings.updated',
        ]);
        $this->getJson('/api/super-admin/settings')
            ->assertOk()
            ->assertExactJson($payload);

        $this->actingAs($superAdmin, 'sanctum')
            ->putJson('/api/super-admin/settings', array_merge($payload, ['timezone' => 'not/a-timezone']))
            ->assertUnprocessable()
            ->assertJsonStructure(['message'])
            ->assertJsonMissingPath('errors');
    }

    public function test_departments_crud_returns_member_counts_and_audits_changes(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $lead = User::factory()->create();
        $member = User::factory()->create();

        $created = $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/super-admin/departments', [
                'name' => 'Operations',
                'code' => 'OPS',
                'lead_id' => $lead->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.members_count', 0)
            ->json('data.id');

        $member->update(['department_id' => $created]);
        $this->getJson('/api/super-admin/departments')
            ->assertOk()
            ->assertJsonPath('data.0.members_count', 1);

        $this->putJson("/api/super-admin/departments/{$created}", [
            'name' => 'Operations Team',
            'code' => 'OPS',
            'lead_id' => $lead->id,
        ])->assertOk()->assertJsonPath('data.name', 'Operations Team');

        $this->deleteJson("/api/super-admin/departments/{$created}")
            ->assertOk()
            ->assertJsonPath('message', 'Department deleted.');

        $this->assertDatabaseHas('audit_logs', ['action' => 'department.created']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'department.updated']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'department.deleted']);
    }

    public function test_role_changes_are_audited_and_self_changes_are_rejected(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $target = User::factory()->create(['role' => 'user']);

        $this->actingAs($superAdmin, 'sanctum')
            ->patchJson("/api/super-admin/users/{$target->id}/role", ['role' => 'admin'])
            ->assertOk()
            ->assertJsonPath('user.role', 'admin');

        $this->patchJson("/api/super-admin/users/{$superAdmin->id}/role", ['role' => 'admin'])
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'You cannot change your own role.']);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $superAdmin->id,
            'action' => 'user.role_changed',
        ]);
    }

    public function test_password_reset_and_user_deletion_are_audited(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $target = User::factory()->create(['role' => 'user']);

        $this->actingAs($superAdmin, 'sanctum')
            ->putJson("/api/admin/users/{$target->id}/reset-password", [
                'password' => 'new-secure-password',
                'password_confirmation' => 'new-secure-password',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->deleteJson("/api/super-admin/users/{$target->id}")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $superAdmin->id,
            'action' => 'user.password_reset',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $superAdmin->id,
            'action' => 'user.deleted',
        ]);
        $this->assertDatabaseMissing('users', ['id' => $target->id]);
    }

    public function test_last_super_admin_and_self_deletion_are_protected(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $lastSuperAdmin = User::factory()->create(['role' => 'super_admin']);
        $target = User::factory()->create(['role' => 'user']);

        $this->actingAs($superAdmin, 'sanctum')
            ->deleteJson("/api/super-admin/users/{$superAdmin->id}")
            ->assertForbidden()
            ->assertExactJson([
                'success' => false,
                'message' => 'You cannot delete your own super admin account.',
            ]);

        DB::table('users')->where('id', $superAdmin->id)->update(['role' => 'user']);
        $this->patchJson("/api/super-admin/users/{$lastSuperAdmin->id}/role", ['role' => 'admin'])
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Cannot demote the last super admin.']);
        $this->deleteJson("/api/super-admin/users/{$lastSuperAdmin->id}")
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Cannot delete the last super admin.']);

        $this->assertDatabaseHas('users', ['id' => $superAdmin->id, 'role' => 'user']);
        $this->assertDatabaseHas('users', ['id' => $lastSuperAdmin->id, 'role' => 'super_admin']);
        $this->assertDatabaseHas('users', ['id' => $target->id]);
    }

    public function test_announcement_delivery_counts_recipients_and_persists_audit(): void
    {
        config(['services.telegram.bot_token' => 'test-bot-token']);
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        User::factory()->create(['role' => 'user', 'telegram_chat_id' => 'user-chat']);
        User::factory()->create(['role' => 'admin', 'telegram_chat_id' => 'admin-chat']);

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/super-admin/announcements', [
                'title' => 'Maintenance',
                'message' => 'Planned maintenance tonight.',
                'audience' => 'users',
            ])
            ->assertCreated()
            ->assertJsonPath('delivered_count', 1)
            ->assertJsonPath('failed_count', 0)
            ->assertJsonPath('data.audience', 'users');

        Http::assertSentCount(1);
        $this->assertDatabaseHas('announcements', [
            'title' => 'Maintenance',
            'audience' => 'users',
            'delivered_count' => 1,
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'announcement.delivery_completed']);
    }

    public function test_integrations_and_sanctum_sessions_are_exposed_without_token_secrets(): void
    {
        config(['services.telegram.bot_token' => 'test-bot-token']);
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['id' => 123, 'username' => 'example_bot'],
            ], 200),
        ]);
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $token = $superAdmin->createToken('dashboard-session');

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/super-admin/integrations/telegram/test')
            ->assertOk()
            ->assertJsonPath('status', 'connected')
            ->assertJsonPath('bot.username', 'example_bot');

        $this->getJson('/api/super-admin/sessions')
            ->assertOk()
            ->assertJsonPath('data.0.id', $token->accessToken->id)
            ->assertJsonMissingPath('data.0.token')
            ->assertDontSee($token->plainTextToken);

        $this->deleteJson("/api/super-admin/sessions/{$token->accessToken->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Session revoked.');

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'session.revoked']);
    }

    public function test_auto_alert_toggle_uses_settings_table_and_is_audited(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/telegram/auto-alerts', ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('auto_alerts_enabled', true);

        $this->getJson('/api/admin/telegram/auto-alerts')
            ->assertOk()
            ->assertJsonPath('auto_alerts_enabled', true);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'telegram.auto_alerts_toggled',
        ]);
    }

    public function test_audit_logs_are_searchable_and_paginated(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $target = User::factory()->create(['role' => 'user']);
        $this->actingAs($superAdmin, 'sanctum')
            ->patchJson("/api/super-admin/users/{$target->id}/role", ['role' => 'admin'])
            ->assertOk();

        $this->getJson('/api/super-admin/audit-logs?page=1&search=role_changed')
            ->assertOk()
            ->assertJsonPath('page', 1)
            ->assertJsonPath('last_page', 1)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.action', 'user.role_changed');

        $this->getJson('/api/super-admin/audit-logs?page=0')
            ->assertUnprocessable()
            ->assertJsonStructure(['message'])
            ->assertJsonMissingPath('errors');
    }
}
