<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WeeklyMetricAnalysisTest extends TestCase
{
    use RefreshDatabase;

    public function test_analysis_uses_only_the_selected_plan_and_dates(): void
    {
        $user = User::factory()->create();
        $plan = $user->weeklyActionPlans()->create([
            'week_number' => 1,
            'start_date' => '2026-11-30',
            'end_date' => '2026-12-06',
            'target_completed_training' => 12,
            'target_completed_onboarding' => 0,
            'target_graduated' => 5,
            'last_week_training_qty' => 99,
            'what_worked' => 'Old reflection should not be used',
        ]);

        $plan->dailyMetrics()->create([
            'day_name' => 'Tue',
            'record_date' => '2026-12-01',
            'train_expected' => 6,
            'train_completed' => 2,
            'train_cancel_delay' => 1,
            'onboard_success' => 4,
            'onboard_company_info' => 3,
            'onboard_system_analysis' => 2,
            'grad_certificate' => 1,
            'grad_hr_policy' => 2,
            'grad_book' => 4,
            'comment' => 'Tuesday client follow-up',
        ]);
        $plan->dailyMetrics()->create([
            'day_name' => 'Mon',
            'record_date' => '2026-11-30',
            'train_expected' => 2,
            'onboard_success' => 3,
            'onboard_configure_hr' => 1,
            'onboard_provide_lesson' => 2,
            'comment' => 'Monday introduction',
        ]);
        $plan->dailyMetrics()->create([
            'day_name' => 'Wed',
            'record_date' => '2026-12-02',
        ]);

        // Even a metric with this plan's foreign key must be within its actual dates.
        foreach (['2026-11-23', '2026-12-07'] as $outOfRangeDate) {
            $plan->dailyMetrics()->create([
                'day_name' => 'Mon',
                'record_date' => $outOfRangeDate,
                'train_completed' => 50,
                'comment' => 'Out-of-range comment',
            ]);
        }

        $anotherWeek = $user->weeklyActionPlans()->create([
            'week_number' => 1,
            'start_date' => '2026-12-28',
            'end_date' => '2027-01-03',
        ]);
        $anotherWeek->dailyMetrics()->create([
            'day_name' => 'Mon',
            'record_date' => '2026-12-28',
            'train_completed' => 70,
            'comment' => 'Different week comment',
        ]);

        $anotherUser = User::factory()->create();
        $anotherUserPlan = $anotherUser->weeklyActionPlans()->create([
            'week_number' => 1,
            'start_date' => '2026-11-30',
            'end_date' => '2026-12-06',
        ]);
        $anotherUserPlan->dailyMetrics()->create([
            'day_name' => 'Mon',
            'record_date' => '2026-11-30',
            'train_completed' => 80,
            'comment' => 'Other employee comment',
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/weekly-plans/{$plan->id}/analysis?week_number=5&start_date=2026-12-28")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('analysis.period.weekly_plan_id', $plan->id)
            ->assertJsonPath('analysis.period.week_number', 1)
            ->assertJsonPath('analysis.period.start_date', '2026-11-30')
            ->assertJsonPath('analysis.period.end_date', '2026-12-06')
            ->assertJsonPath('analysis.metrics.training.target', 12)
            ->assertJsonPath('analysis.metrics.training.target_source', 'weekly_plan')
            ->assertJsonPath('analysis.metrics.training.actual', 2)
            ->assertJsonPath('analysis.metrics.training.completion_pct', 16.67)
            ->assertJsonPath('analysis.metrics.training.remaining_to_target', 10)
            ->assertJsonPath('analysis.metrics.training.daily_expected', 8)
            ->assertJsonPath('analysis.metrics.training.daily_expected_completion_pct', 25)
            ->assertJsonPath('analysis.metrics.training.delays_cancels', 1)
            ->assertJsonPath('analysis.metrics.onboarding.target', 9)
            ->assertJsonPath('analysis.metrics.onboarding.target_source', 'default_weekly_target')
            ->assertJsonPath('analysis.metrics.onboarding.actual', 7)
            ->assertJsonPath('analysis.metrics.onboarding.completion_pct', 77.78)
            ->assertJsonPath('analysis.metrics.onboarding.company_info', 3)
            ->assertJsonPath('analysis.metrics.onboarding.system_analysis', 2)
            ->assertJsonPath('analysis.metrics.onboarding.configure_hr', 1)
            ->assertJsonPath('analysis.metrics.onboarding.provide_lesson', 2)
            ->assertJsonPath('analysis.metrics.graduated.actual', 1)
            ->assertJsonPath('analysis.metrics.graduated.completion_pct', 20)
            ->assertJsonPath('analysis.metrics.graduated.hr_policy', 2)
            ->assertJsonPath('analysis.metrics.graduated.books', 4)
            ->assertJsonPath('analysis.data_quality.metric_rows', 3)
            ->assertJsonPath('analysis.data_quality.days_with_recorded_data', 2)
            ->assertJsonPath('analysis.data_quality.has_recorded_data', true)
            ->assertJsonPath('analysis.data_quality.duplicate_record_dates', [])
            ->assertJsonCount(3, 'analysis.daily_metrics')
            ->assertJsonPath('analysis.daily_metrics.0.comment', 'Monday introduction')
            ->assertJsonPath('analysis.daily_metrics.1.comment', 'Tuesday client follow-up')
            ->assertJsonPath('analysis.daily_metrics.2.has_recorded_data', false)
            ->assertDontSee('Old reflection should not be used')
            ->assertDontSee('Out-of-range comment')
            ->assertDontSee('Different week comment')
            ->assertDontSee('Other employee comment');
    }

    public function test_analysis_identifies_zero_or_unreported_activity_without_dividing_by_zero(): void
    {
        $user = User::factory()->create();
        $plan = $user->weeklyActionPlans()->create([
            'week_number' => 1,
            'start_date' => '2026-12-07',
            'end_date' => '2026-12-13',
        ]);
        $plan->dailyMetrics()->create([
            'day_name' => 'Mon',
            'record_date' => '2026-12-07',
            'comment' => '  ',
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/weekly-plans/{$plan->id}/analysis")
            ->assertOk()
            ->assertJsonPath('analysis.data_quality.has_recorded_data', false)
            ->assertJsonPath('analysis.data_quality.days_with_recorded_data', 0)
            ->assertJsonPath('analysis.metrics.training.target', 10)
            ->assertJsonPath('analysis.metrics.training.daily_expected_completion_pct', null)
            ->assertJsonPath('analysis.daily_metrics.0.comment', null)
            ->assertJsonPath('analysis.daily_metrics.0.has_recorded_data', false);
    }

    public function test_only_the_plan_owner_can_read_analysis_or_update_its_daily_metrics(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $plan = $owner->weeklyActionPlans()->create([
            'week_number' => 2,
            'start_date' => '2026-12-07',
            'end_date' => '2026-12-13',
        ]);
        $metric = $plan->dailyMetrics()->create([
            'day_name' => 'Mon',
            'record_date' => '2026-12-07',
            'train_completed' => 2,
        ]);

        $this->getJson("/api/weekly-plans/{$plan->id}/analysis")->assertUnauthorized();

        $this->actingAs($otherUser, 'sanctum')
            ->getJson("/api/weekly-plans/{$plan->id}/analysis")
            ->assertForbidden();

        $this->patchJson("/api/daily-metrics/{$metric->id}", ['train_completed' => 90])
            ->assertForbidden();

        $this->assertDatabaseHas('daily_metrics', ['id' => $metric->id, 'train_completed' => 2]);
    }

    public function test_daily_updates_reuse_scoped_totals_and_preserve_existing_footer_targets(): void
    {
        $user = User::factory()->create();
        $plan = $user->weeklyActionPlans()->create([
            'week_number' => 2,
            'start_date' => '2026-12-07',
            'end_date' => '2026-12-13',
            'target_completed_training' => 20,
        ]);
        $metric = $plan->dailyMetrics()->create([
            'day_name' => 'Mon',
            'record_date' => '2026-12-07',
        ]);
        $plan->dailyMetrics()->create([
            'day_name' => 'Mon',
            'record_date' => '2026-12-14',
            'train_completed' => 50,
        ]);

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/daily-metrics/{$metric->id}", ['train_completed' => 5])
            ->assertOk()
            ->assertJsonPath('data.train_completed', 5);

        $this->getJson("/api/weekly-plans/{$plan->id}/analysis")
            ->assertOk()
            ->assertJsonPath('analysis.metrics.training.actual', 5)
            ->assertJsonPath('analysis.metrics.training.completion_pct', 25);

        $this->assertDatabaseHas('weekly_action_plans', [
            'id' => $plan->id,
            'last_week_training_qty' => 5,
            'last_week_training_pct' => 50,
        ]);
    }

    public function test_analysis_rejects_a_plan_covering_more_than_one_week(): void
    {
        $user = User::factory()->create();
        $plan = $user->weeklyActionPlans()->create([
            'week_number' => 2,
            'start_date' => '2026-12-07',
            'end_date' => '2026-12-20',
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/weekly-plans/{$plan->id}/analysis")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('weekly_plan');
    }
}
