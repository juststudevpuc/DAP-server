<?php

namespace Tests\Feature;

use App\Models\TeamSummaryNote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompanySummaryNotesTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_save_and_update_company_summary_notes(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $payload = [
            'year' => 2026,
            'month' => 12,
            'week_number' => 1,
            'what_worked' => 'Clear handoffs',
            'what_didnt_work' => 'Late updates',
            'what_to_improve' => 'Share progress earlier',
            'what_is_next' => 'Review the process',
        ];

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/company-summary/notes', $payload)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('note.what_worked', 'Clear handoffs');

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/company-summary/notes', [
                'year' => 2026,
                'month' => 12,
                'week_number' => 1,
                'what_worked' => 'Updated handoffs',
            ])
            ->assertOk()
            ->assertJsonPath('note.what_worked', 'Updated handoffs');

        $this->assertSame(1, TeamSummaryNote::count());
        $this->assertDatabaseHas('team_summary_notes', [
            'year' => 2026,
            'month' => 12,
            'week_number' => 1,
            'what_worked' => 'Updated handoffs',
            'what_didnt_work' => 'Late updates',
        ]);

        $notes = [
            'what_worked' => 'Updated handoffs',
            'what_didnt_work' => 'Late updates',
            'what_to_improve' => 'Share progress earlier',
            'what_is_next' => 'Review the process',
        ];
        $summary = [
            'total_plans' => 0,
            'targets' => [
                'training' => 0,
                'onboarding' => 0,
                'graduated' => 0,
            ],
            'actuals' => [
                'training' => 0,
                'onboarding' => 0,
                'graduated' => 0,
                'delays_cancels' => 0,
            ],
            'category_totals' => [
                'Company Information' => 0,
                'System Analysis' => 0,
                'Configure HR Policy' => 0,
                'Provide Lesson (Path)' => 0,
            ],
            'graduation_breakdown' => [
                'certificate' => 0,
                'hr_policy' => 0,
                'book' => 0,
            ],
        ];

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/company-summary?year=2026&month=12&week_number=1&start_date=2026-11-30&end_date=2026-12-06')
            ->assertOk()
            ->assertExactJson([
                'success' => true,
                'notes' => $notes,
                'summary' => $summary,
                'members' => [],
                'data' => [
                    'notes' => $notes,
                    'summary' => $summary,
                    'members' => [],
                ],
            ]);
    }
}
