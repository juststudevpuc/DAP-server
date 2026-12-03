<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DailyMetricDayPersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_updating_monday_keeps_its_day_and_fetches_metrics_in_date_order(): void
    {
        $user = User::factory()->create();
        $plan = $user->weeklyActionPlans()->create([
            'week_number' => 5,
            'start_date' => '2026-11-30',
            'end_date' => '2026-12-06',
        ]);

        $tuesday = $plan->dailyMetrics()->create([
            'day_name' => 'Tue',
            'record_date' => '2026-12-01',
        ]);
        $monday = $plan->dailyMetrics()->create([
            'day_name' => 'Mon',
            'record_date' => '2026-11-30',
        ]);

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/daily-metrics/{$monday->id}", [
                'train_completed' => 3,
                'day_name' => 'Sat',
                'record_date' => '2026-12-05',
            ])
            ->assertOk()
            ->assertJsonPath('data.day_name', 'Mon')
            ->assertJsonPath('data.record_date', '2026-11-30');

        $this->getJson("/api/weekly-plans/{$plan->id}")
            ->assertOk()
            ->assertJsonPath('data.daily_metrics.0.day_name', 'Mon')
            ->assertJsonPath('data.daily_metrics.0.record_date', '2026-11-30')
            ->assertJsonPath('data.daily_metrics.0.train_completed', 3)
            ->assertJsonPath('data.daily_metrics.1.day_name', 'Tue')
            ->assertJsonPath('data.daily_metrics.1.record_date', '2026-12-01');

        $this->assertDatabaseHas('daily_metrics', [
            'id' => $monday->id,
            'day_name' => 'Mon',
            'record_date' => '2026-11-30',
            'train_completed' => 3,
        ]);
        $this->assertDatabaseHas('daily_metrics', [
            'id' => $tuesday->id,
            'day_name' => 'Tue',
            'record_date' => '2026-12-01',
        ]);
    }
}
