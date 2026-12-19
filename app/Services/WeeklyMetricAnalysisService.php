<?php

namespace App\Services;

use App\Models\DailyMetric;
use App\Models\WeeklyActionPlan;
use Illuminate\Validation\ValidationException;

class WeeklyMetricAnalysisService
{
    private const DEFAULT_TARGETS = [
        'training' => 10,
        'onboarding' => 9,
        'graduated' => 9,
    ];

    private const METRIC_FIELDS = [
        'train_expected',
        'train_completed',
        'train_cancel_delay',
        'onboard_company_info',
        'onboard_system_analysis',
        'onboard_configure_hr',
        'onboard_provide_lesson',
        'onboard_success',
        'grad_certificate',
        'grad_hr_policy',
        'grad_book',
    ];

    public function analyze(WeeklyActionPlan $weeklyPlan): array
    {
        $startDate = $weeklyPlan->start_date->toDateString();
        $endDate = $weeklyPlan->end_date->toDateString();

        if ($endDate < $startDate || $endDate > $weeklyPlan->start_date->copy()->addDays(6)->toDateString()) {
            throw ValidationException::withMessages([
                'weekly_plan' => 'The selected plan must cover a single week of up to seven days.',
            ]);
        }

        // The plan relationship and its stored dates are the entire analysis scope.
        $metrics = $weeklyPlan->dailyMetrics()
            ->whereBetween('record_date', [$startDate, $endDate])
            ->get();

        $dailyMetrics = $metrics->map(function (DailyMetric $metric): array {
            $counts = array_map('intval', $metric->only(self::METRIC_FIELDS));
            $comment = trim((string) $metric->comment);

            return [
                'record_date' => $metric->record_date->toDateString(),
                'day_name' => $metric->record_date->format('D'),
                ...$counts,
                'comment' => $comment !== '' ? $comment : null,
                'has_recorded_data' => array_filter($counts) !== [] || $comment !== '',
            ];
        });

        $expectedTraining = (int) $metrics->sum('train_expected');
        $actualTraining = (int) $metrics->sum('train_completed');
        $actualOnboarding = (int) $metrics->sum('onboard_success');
        $actualGraduated = (int) $metrics->sum('grad_certificate');
        $reportedDates = $dailyMetrics->where('has_recorded_data', true)->pluck('record_date')->unique();

        return [
            'period' => [
                'weekly_plan_id' => $weeklyPlan->id,
                'week_number' => (int) $weeklyPlan->week_number,
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'metrics' => [
                'training' => [
                    ...$this->performance('training', (int) $weeklyPlan->target_completed_training, $actualTraining),
                    'daily_expected' => $expectedTraining,
                    'daily_expected_completion_pct' => $this->percentage($actualTraining, $expectedTraining),
                    'delays_cancels' => (int) $metrics->sum('train_cancel_delay'),
                ],
                'onboarding' => [
                    ...$this->performance('onboarding', (int) $weeklyPlan->target_completed_onboarding, $actualOnboarding),
                    'company_info' => (int) $metrics->sum('onboard_company_info'),
                    'system_analysis' => (int) $metrics->sum('onboard_system_analysis'),
                    'configure_hr' => (int) $metrics->sum('onboard_configure_hr'),
                    'provide_lesson' => (int) $metrics->sum('onboard_provide_lesson'),
                ],
                'graduated' => [
                    ...$this->performance('graduated', (int) $weeklyPlan->target_graduated, $actualGraduated),
                    'certificates' => $actualGraduated,
                    'hr_policy' => (int) $metrics->sum('grad_hr_policy'),
                    'books' => (int) $metrics->sum('grad_book'),
                ],
            ],
            'data_quality' => [
                'metric_rows' => $dailyMetrics->count(),
                'days_with_recorded_data' => $reportedDates->count(),
                'has_recorded_data' => $reportedDates->isNotEmpty(),
                'duplicate_record_dates' => $dailyMetrics->pluck('record_date')->duplicates()->unique()->values()->all(),
            ],
            'daily_metrics' => $dailyMetrics->values()->all(),
        ];
    }

    public function footerSummary(WeeklyActionPlan $weeklyPlan): array
    {
        $metrics = $this->analyze($weeklyPlan)['metrics'];
        $summary = [];

        // The existing individual report displays fixed weekly targets of 10, 9 and 9.
        foreach (self::DEFAULT_TARGETS as $category => $target) {
            $actual = $metrics[$category]['actual'];
            $summary["last_week_{$category}_qty"] = $actual;
            $summary["last_week_{$category}_pct"] = $this->percentage($actual, $target);
        }

        return $summary;
    }

    private function performance(string $category, int $configuredTarget, int $actual): array
    {
        $target = $configuredTarget > 0 ? $configuredTarget : self::DEFAULT_TARGETS[$category];

        return [
            'target' => $target,
            'target_source' => $configuredTarget > 0 ? 'weekly_plan' : 'default_weekly_target',
            'actual' => $actual,
            'completion_pct' => $this->percentage($actual, $target),
            'remaining_to_target' => max(0, $target - $actual),
        ];
    }

    private function percentage(int $actual, int $target): ?float
    {
        return $target > 0 ? round($actual / $target * 100, 2) : null;
    }
}
