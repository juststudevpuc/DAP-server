<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminUserListingTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_user_list_includes_telegram_chat_id(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $linkedUser = User::factory()->create([
            'telegram_chat_id' => '987654321',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/users')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $linkedUser->id,
                'telegram_chat_id' => '987654321',
            ]);
    }
}
