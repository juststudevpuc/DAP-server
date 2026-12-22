<?php

namespace Tests\Feature;

use App\Models\TeamSummaryNote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TeamWeeklyAnalysisTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/admin/company-summary/analysis';

    public function test_team_analysis_includes_every_selected_week_member_and_comment_only_once_per_record(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $firstMember = User::factory()->create();
        $secondMember = User::factory()->create();
        $unreportedMember = User::factory()->create();

        $firstPlan = $firstMember->weeklyActionPlans()->create([
            'week_number' => 1,
            'start_date' => '2026-11-30',
            'end_date' => '2026-12-06',
            'target_completed_training' => 12,
            'what_worked' => 'Existing personal reflection',
            'last_week_training_qty' => 99,
        ]);
        $firstPlan->dailyMetrics()->create([
            'day_name' => 'Mon',
            'record_date' => '2026-11-30',
            'train_expected' => 4,
            'train_completed' => 2,
            'train_cancel_delay' => 1,
            'onboard_company_info' => 2,
            'onboard_system_analysis' => 1,
            'onboard_configure_hr' => 1,
            'onboard_provide_lesson' => 3,
            'onboard_success' => 1,
            'grad_certificate' => 1,
            'grad_hr_policy' => 2,
            'grad_book' => 1,
            'comment' => 'Monday training follow-up',
        ]);
        $firstPlan->dailyMetrics()->create([
            'day_name' => 'Tue',
            'record_date' => '2026-12-01',
            'train_expected' => 2,
            'train_completed' => 1,
            'onboard_company_info' => 1,
            'onboard_success' => 2,
            'grad_book' => 2,
            'comment' => 'Tuesday onboarding feedback',
        ]);

        $secondPlan = $secondMember->weeklyActionPlans()->create([
            'week_number' => 1,
            'start_date' => '2026-11-30',
            'end_date' => '2026-12-06',
            'target_completed_training' => 8,
            'target_graduated' => 5,
        ]);
        $secondPlan->dailyMetrics()->create([
            'day_name' => 'Mon',
            'record_date' => '2026-11-30',
            'train_expected' => 4,
            'train_completed' => 4,
            'onboard_company_info' => 3,
            'onboard_system_analysis' => 2,
            'onboard_configure_hr' => 2,
            'onboard_provide_lesson' => 1,
            'onboard_success' => 2,
            'grad_certificate' => 2,
            'grad_hr_policy' => 1,
            'grad_book' => 1,
            'comment' => 'Second member completed follow-up',
        ]);
        $secondPlan->dailyMetrics()->create([
            'day_name' => 'Wed',
            'record_date' => '2026-12-02',
        ]);
        $secondPlan->dailyMetrics()->create([
            'day_name' => 'Sat',
            'record_date' => '2026-12-05',
            'comment' => 'Saturday issue reported without any counts',
        ]);

        $unreportedPlan = $unreportedMember->weeklyActionPlans()->create([
            'week_number' => 1,
            'start_date' => '2026-11-30',
            'end_date' => '2026-12-06',
        ]);
        $unreportedPlan->dailyMetrics()->create([
            'day_name' => 'Mon',
            'record_date' => '2026-11-30',
            'comment' => '  ',
        ]);

        foreach (['2026-11-23', '2026-12-07'] as $outsideDate) {
            $firstPlan->dailyMetrics()->create([
                'day_name' => 'Mon',
                'record_date' => $outsideDate,
                'train_completed' => 70,
                'comment' => 'Outside selected date range',
            ]);
        }

        // Using the same week number or even a record date within the interval is insufficient.
        foreach (['2026-12-07', '2026-12-28', '2025-12-01'] as $otherStart) {
            $otherPlan = $firstMember->weeklyActionPlans()->create([
                'week_number' => 1,
                'start_date' => $otherStart,
                'end_date' => \Carbon\Carbon::parse($otherStart)->addDays(6)->toDateString(),
                'target_completed_training' => 500,
            ]);
            $otherPlan->dailyMetrics()->create([
                'day_name' => 'Tue',
                'record_date' => '2026-12-01',
                'train_completed' => 50,
                'comment' => 'Different weekly plan comment',
            ]);
        }

        TeamSummaryNote::create([
            'year' => 2026,
            'month' => 12,
            'week_number' => 1,
            'what_worked' => 'Existing team reflection',
        ]);
        Http::fake();

        $this->actingAs($admin, 'sanctum')
            ->getJson(self::ENDPOINT.'?year=2026&month=12&week_number=1&start_date=2026-12-28&end_date=2027-01-31&user_id='.$firstMember->id)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('analysis.period', [
                'year' => 2026,
                'month' => 12,
                'week_number' => 1,
                'start_date' => '2026-11-30',
                'end_date' => '2026-12-06',
            ])
            ->assertJsonPath('analysis.metrics.training.target', 20)
            ->assertJsonPath('analysis.metrics.training.configured_target', 20)
            ->assertJsonPath('analysis.metrics.training.actual', 7)
            ->assertJsonPath('analysis.metrics.training.completion_pct', 35)
            ->assertJsonPath('analysis.metrics.training.daily_expected', 10)
            ->assertJsonPath('analysis.metrics.training.daily_expected_completion_pct', 70)
            ->assertJsonPath('analysis.metrics.training.delays_cancels', 1)
            ->assertJsonPath('analysis.metrics.onboarding.target', 81)
            ->assertJsonPath('analysis.metrics.onboarding.target_source', 'default_company_target')
            ->assertJsonPath('analysis.metrics.onboarding.actual', 5)
            ->assertJsonPath('analysis.metrics.onboarding.completion_pct', 6.17)
            ->assertJsonPath('analysis.metrics.onboarding.company_info', 6)
            ->assertJsonPath('analysis.metrics.onboarding.system_analysis', 3)
            ->assertJsonPath('analysis.metrics.onboarding.configure_hr', 3)
            ->assertJsonPath('analysis.metrics.onboarding.provide_lesson', 4)
            ->assertJsonPath('analysis.metrics.graduated.target', 5)
            ->assertJsonPath('analysis.metrics.graduated.actual', 3)
            ->assertJsonPath('analysis.metrics.graduated.completion_pct', 60)
            ->assertJsonPath('analysis.metrics.graduated.hr_policy', 3)
            ->assertJsonPath('analysis.metrics.graduated.books', 4)
            ->assertJsonPath('analysis.data_quality.weekly_plans', 3)
            ->assertJsonPath('analysis.data_quality.members_with_plans', 3)
            ->assertJsonPath('analysis.data_quality.members_with_recorded_data', 2)
            ->assertJsonPath('analysis.data_quality.members_without_recorded_data', 1)
            ->assertJsonPath('analysis.data_quality.metric_rows', 6)
            ->assertJsonPath('analysis.data_quality.days_with_recorded_data', 3)
            ->assertJsonPath('analysis.data_quality.comment_count', 4)
            ->assertJsonPath('analysis.data_quality.has_recorded_data', true)
            ->assertJsonPath('analysis.data_quality.duplicate_member_ids', [])
            ->assertJsonPath('analysis.data_quality.duplicate_record_dates', [])
            ->assertJsonCount(3, 'analysis.members')
            ->assertJsonPath('analysis.members.0.member_id', $firstMember->id)
            ->assertJsonPath('analysis.members.0.daily_metrics.0.comment', 'Monday training follow-up')
            ->assertJsonPath('analysis.members.0.daily_metrics.1.comment', 'Tuesday onboarding feedback')
            ->assertJsonPath('analysis.members.1.member_id', $secondMember->id)
            ->assertJsonPath('analysis.members.1.daily_metrics.0.comment', 'Second member completed follow-up')
            ->assertJsonPath('analysis.members.1.daily_metrics.1.has_recorded_data', false)
            ->assertJsonPath('analysis.members.1.daily_metrics.2.comment', 'Saturday issue reported without any counts')
            ->assertJsonPath('analysis.members.1.daily_metrics.2.has_recorded_data', true)
            ->assertJsonPath('analysis.members.2.data_quality.has_recorded_data', false)
            ->assertDontSee('Outside selected date range')
            ->assertDontSee('Different weekly plan comment')
            ->assertDontSee('Existing personal reflection')
            ->assertDontSee('Existing team reflection')
            ->assertDontSee($firstMember->email);

        Http::assertNothingSent();
        $this->assertDatabaseHas('team_summary_notes', ['what_worked' => 'Existing team reflection']);
        $this->assertSame('Existing personal reflection', $firstPlan->fresh()->what_worked);
    }

    public function test_team_analysis_requires_a_specific_valid_week_and_admin_permission(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $member = User::factory()->create(['role' => 'user']);
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $validUrl = self::ENDPOINT.'?year=2026&month=12&week_number=1';

        $this->getJson($validUrl)->assertUnauthorized();
        $this->actingAs($member, 'sanctum')->getJson($validUrl)->assertForbidden();

        $this->actingAs($admin, 'sanctum')
            ->getJson(self::ENDPOINT.'?year=2026&month=12')
            ->assertUnprocessable()->assertJsonValidationErrors('week_number');
        $this->getJson(self::ENDPOINT.'?year=2026&month=all&week_number=all')
            ->assertUnprocessable()->assertJsonValidationErrors(['month', 'week_number']);
        $this->getJson(self::ENDPOINT.'?year=2026&month=12&week_number=5')
            ->assertUnprocessable()->assertJsonValidationErrors('week_number');

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson(self::ENDPOINT.'?year=2026&month=11&week_number=1')
            ->assertOk()
            ->assertJsonPath('analysis.period.start_date', '2026-11-02')
            ->assertJsonPath('analysis.period.end_date', '2026-11-08');
    }

    public function test_empty_week_returns_no_recorded_activity_and_safe_percentages(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        TeamSummaryNote::create(['year' => 2026, 'month' => 12, 'week_number' => 2, 'what_worked' => 'Saved notes alone']);

        $this->actingAs($admin, 'sanctum')
            ->getJson(self::ENDPOINT.'?year=2026&month=12&week_number=2')
            ->assertOk()
            ->assertJsonPath('analysis.period.start_date', '2026-12-07')
            ->assertJsonPath('analysis.period.end_date', '2026-12-13')
            ->assertJsonPath('analysis.metrics.training.target', 90)
            ->assertJsonPath('analysis.metrics.training.actual', 0)
            ->assertJsonPath('analysis.metrics.training.daily_expected_completion_pct', null)
            ->assertJsonPath('analysis.data_quality.has_recorded_data', false)
            ->assertJsonPath('analysis.data_quality.members_with_plans', 0)
            ->assertJsonPath('analysis.data_quality.comment_count', 0)
            ->assertJsonPath('analysis.members', [])
            ->assertDontSee('Saved notes alone');
    }

    public function test_duplicate_and_malformed_plans_are_flagged_and_never_extend_the_week(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $member = User::factory()->create();
        $shortWeekMember = User::factory()->create();

        $first = $member->weeklyActionPlans()->create([
            'week_number' => 2, 'start_date' => '2026-12-07', 'end_date' => '2026-12-13',
        ]);
        $duplicate = $member->weeklyActionPlans()->create([
            'week_number' => 2, 'start_date' => '2026-12-07', 'end_date' => '2026-12-20',
        ]);
        foreach ([$first, $duplicate] as $plan) {
            $plan->dailyMetrics()->create([
                'day_name' => 'Mon', 'record_date' => '2026-12-07', 'train_completed' => 2,
                'comment' => 'Duplicate member date evidence',
            ]);
        }
        $duplicate->dailyMetrics()->create([
            'day_name' => 'Mon', 'record_date' => '2026-12-14', 'train_completed' => 90,
            'comment' => 'Next week private data',
        ]);

        $shortPlan = $shortWeekMember->weeklyActionPlans()->create([
            'week_number' => 2, 'start_date' => '2026-12-07', 'end_date' => '2026-12-09',
        ]);
        $shortPlan->dailyMetrics()->create([
            'day_name' => 'Mon', 'record_date' => '2026-12-07', 'train_completed' => 1,
        ]);
        $shortPlan->dailyMetrics()->create([
            'day_name' => 'Thu', 'record_date' => '2026-12-10', 'train_completed' => 100,
            'comment' => 'Outside shortened plan dates',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson(self::ENDPOINT.'?year=2026&month=12&week_number=2')
            ->assertOk()
            ->assertJsonPath('analysis.metrics.training.actual', 5)
            ->assertJsonPath('analysis.data_quality.metric_rows', 3)
            ->assertJsonPath('analysis.data_quality.members_with_plans', 2)
            ->assertJsonPath('analysis.data_quality.duplicate_member_ids', [$member->id])
            ->assertJsonPath('analysis.data_quality.duplicate_record_dates', [
                ['member_id' => $member->id, 'dates' => ['2026-12-07']],
            ])
            ->assertJsonPath('analysis.data_quality.invalid_plan_ids', [$duplicate->id])
            ->assertJsonPath('analysis.members.0.weekly_plan_ids', [$first->id, $duplicate->id])
            ->assertJsonPath('analysis.members.1.data_quality.duplicate_record_dates', [])
            ->assertDontSee('Next week private data')
            ->assertDontSee('Outside shortened plan dates');
    }
}
