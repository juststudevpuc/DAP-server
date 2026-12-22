<?php

namespace Tests\Feature;

use App\Models\TeamSummaryNote;
use App\Models\User;
use App\Models\WeeklyActionPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompanySummaryDateRangeTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/admin/company-summary';

    public function test_custom_dates_override_week_filters_and_include_only_matching_daily_metrics(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $firstMember = User::factory()->create();
        $secondMember = User::factory()->create();

        $firstPlan = $this->plan($firstMember, 1, '2026-11-30', '2026-12-06', 12);
        $this->metric($firstPlan, 'Mon', '2026-11-30', 100);
        $this->metric($firstPlan, 'Wed', '2026-12-02', 3);
        $this->metric($firstPlan, 'Sat', '2026-12-05', 2);
        // A malformed daily record must never count outside its own plan.
        $this->metric($firstPlan, 'Mon', '2026-12-07', 90);

        $secondPlan = $this->plan($firstMember, 2, '2026-12-07', '2026-12-13', 8);
        $this->metric($secondPlan, 'Mon', '2026-12-07', 5);
        $this->metric($secondPlan, 'Tue', '2026-12-08', 7);
        $this->metric($secondPlan, 'Wed', '2026-12-09', 100);

        $otherPlan = $this->plan($secondMember, 2, '2026-12-07', '2026-12-13', 4);
        $this->metric($otherPlan, 'Tue', '2026-12-08', 4);

        $outsidePlan = $this->plan($secondMember, 3, '2026-12-14', '2026-12-20', 99);
        $this->metric($outsidePlan, 'Mon', '2026-12-14', 99);

        TeamSummaryNote::create([
            'year' => 2026, 'month' => 12, 'week_number' => 1,
            'what_worked' => 'Notes for the complete week',
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson(self::ENDPOINT.'?year=2026&month=12&week_number=1&start_date=2026-12-02&end_date=2026-12-08')
            ->assertOk()
            ->assertJsonPath('date_range', ['start' => '2026-12-02', 'end' => '2026-12-08'])
            ->assertJsonPath('data.date_range', ['start' => '2026-12-02', 'end' => '2026-12-08'])
            ->assertJsonPath('summary.total_plans', 3)
            ->assertJsonPath('summary.targets.training', 24)
            ->assertJsonPath('summary.actuals.training', 21)
            ->assertJsonPath('summary.actuals.onboarding', 42)
            ->assertJsonPath('summary.actuals.graduated', 5)
            ->assertJsonPath('summary.actuals.delays_cancels', 5)
            ->assertJsonPath('summary.category_totals.Company Information', 21)
            ->assertJsonPath('summary.graduation_breakdown.book', 42)
            ->assertJsonPath('notes.what_worked', null)
            ->assertJsonCount(2, 'members');

        $members = collect($response->json('members'))->keyBy('user_id');
        $this->assertSame(17, $members[$firstMember->id]['actual_training']);
        $this->assertSame(20, $members[$firstMember->id]['target_training']);
        $this->assertSame(4, $members[$secondMember->id]['actual_training']);

        $this->getJson(self::ENDPOINT.'?year=2026&month=12&week_number=1&start_date=2026-11-30&end_date=2026-12-06')
            ->assertOk()
            ->assertJsonPath('summary.actuals.training', 105)
            ->assertJsonPath('notes.what_worked', 'Notes for the complete week');
    }

    public function test_date_only_ranges_cross_years_and_support_single_day_and_empty_results(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $member = User::factory()->create();
        $december = $this->plan($member, 1, '2026-12-28', '2027-01-03', 10);
        $this->metric($december, 'Wed', '2026-12-30', 100);
        $this->metric($december, 'Thu', '2026-12-31', 3);
        $this->metric($december, 'Fri', '2027-01-01', 4);
        $january = $this->plan($member, 2, '2027-01-04', '2027-01-10', 9);
        $this->metric($january, 'Mon', '2027-01-04', 5);
        $this->metric($january, 'Tue', '2027-01-05', 100);

        $this->actingAs($admin, 'sanctum')
            ->getJson(self::ENDPOINT.'?start_date=2026-12-31&end_date=2027-01-04')
            ->assertOk()
            ->assertJsonPath('summary.total_plans', 2)
            ->assertJsonPath('summary.targets.training', 19)
            ->assertJsonPath('summary.actuals.training', 12)
            ->assertJsonPath('members.0.actual_training', 12);

        $this->getJson(self::ENDPOINT.'?start_date=2027-01-01&end_date=2027-01-01')
            ->assertOk()
            ->assertJsonPath('summary.total_plans', 1)
            ->assertJsonPath('summary.actuals.training', 4);

        $this->getJson(self::ENDPOINT.'?start_date=2027-02-01&end_date=2027-02-05')
            ->assertOk()
            ->assertJsonPath('summary.total_plans', 0)
            ->assertJsonPath('summary.targets.training', 0)
            ->assertJsonPath('summary.actuals.training', 0)
            ->assertJsonCount(0, 'members');

        $this->getJson(self::ENDPOINT.'?year=2027&month=1')
            ->assertOk()
            ->assertJsonPath('summary.total_plans', 2)
            ->assertJsonPath('summary.actuals.training', 212);
        $this->getJson(self::ENDPOINT.'?year=2027')
            ->assertOk()
            ->assertJsonPath('summary.total_plans', 1)
            ->assertJsonPath('summary.actuals.training', 105);
    }

    public function test_custom_dates_require_a_valid_complete_range_and_admin_access(): void
    {
        $member = User::factory()->create(['role' => 'user']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->getJson(self::ENDPOINT.'?start_date=2026-12-01&end_date=2026-12-02')
            ->assertUnauthorized();
        $this->actingAs($member, 'sanctum')
            ->getJson(self::ENDPOINT.'?start_date=2026-12-01&end_date=2026-12-02')
            ->assertForbidden();
        $this->actingAs($admin, 'sanctum')
            ->getJson(self::ENDPOINT.'?year=2026&start_date=2026-12-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('end_date');
        $this->getJson(self::ENDPOINT.'?year=2026&end_date=2026-12-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('start_date');
        $this->getJson(self::ENDPOINT.'?start_date=2026-12-10&end_date=2026-12-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('end_date');
        $this->getJson(self::ENDPOINT.'?start_date=2026-02-30&end_date=2026-03-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('start_date');
    }

    private function plan(User $user, int $week, string $start, string $end, int $target): WeeklyActionPlan
    {
        return $user->weeklyActionPlans()->create([
            'week_number' => $week,
            'start_date' => $start,
            'end_date' => $end,
            'target_completed_training' => $target,
        ]);
    }

    private function metric(WeeklyActionPlan $plan, string $day, string $date, int $amount): void
    {
        $plan->dailyMetrics()->create([
            'day_name' => $day,
            'record_date' => $date,
            'train_completed' => $amount,
            'train_cancel_delay' => 1,
            'onboard_success' => $amount * 2,
            'onboard_company_info' => $amount,
            'grad_certificate' => 1,
            'grad_book' => $amount * 2,
        ]);
    }
}
