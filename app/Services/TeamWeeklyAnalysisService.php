<?php

namespace App\Services;

use App\Models\DailyMetric;
use App\Models\WeeklyActionPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class TeamWeeklyAnalysisService
{
    private const TARGET_FIELDS = [
        'training' => 'target_completed_training',
        'onboarding' => 'target_completed_onboarding',
        'graduated' => 'target_graduated',
    ];

    // These are the existing fallback targets displayed in the company summary.
    private const DEFAULT_COMPANY_TARGETS = [
        'training' => 90,
        'onboarding' => 81,
        'graduated' => 81,
    ];

    public function __construct(
        private WeeklyPlanService $planService,
        private WeeklyMetricAnalysisService $metricAnalysis,
    ) {}

    public function analyze(int $year, int $month, int $weekNumber): array
    {
        $startDate = $this->planService->resolveExpectedStartDate($year, $month, $weekNumber);
        if (! in_array($startDate, $this->planService->resolveMonthStartDates($year, $month), true)) {
            throw ValidationException::withMessages([
                'week_number' => 'The selected week belongs to the following month.',
            ]);
        }

        $endDate = CarbonImmutable::parse($startDate)->addDays(6)->toDateString();
        $nextDay = CarbonImmutable::parse($startDate)->addDay()->toDateString();
        $nextWeek = CarbonImmutable::parse($endDate)->addDay()->toDateString();

        // A row must belong to a plan whose stored start date is the selected Monday,
        // and its own record date must fall within the selected week.
        $plans = WeeklyActionPlan::query()
            ->select(['id', 'user_id', 'start_date', 'end_date', ...array_values(self::TARGET_FIELDS)])
            ->where('start_date', '>=', $startDate)
            ->where('start_date', '<', $nextDay)
            ->with(['dailyMetrics' => fn ($query) => $query->where('record_date', '>=', $startDate)
                ->where('record_date', '<', $nextWeek)])
            ->orderBy('user_id')
            ->orderBy('id')
            ->get();

        $members = $plans->groupBy('user_id')
            ->map(fn (Collection $memberPlans, $memberId): array => $this->analyzeMember((int) $memberId, $memberPlans))
            ->values();

        $metrics = $this->scopedMetrics($plans);
        $dailyRecords = $members->flatMap(fn (array $member): array => $member['daily_metrics']);
        $membersWithData = $members->where('data_quality.has_recorded_data', true)->count();

        $duplicateRecordDates = $members
            ->filter(fn (array $member): bool => $member['data_quality']['duplicate_record_dates'] !== [])
            ->map(fn (array $member): array => [
                'member_id' => $member['member_id'],
                'dates' => $member['data_quality']['duplicate_record_dates'],
            ])
            ->values()->all();

        return [
            'period' => [
                'year' => $year,
                'month' => $month,
                'week_number' => $weekNumber,
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'metrics' => $this->metricAnalysis->summarizeMetrics($metrics, $this->companyTargets($plans)),
            'data_quality' => [
                'weekly_plans' => $plans->count(),
                'members_with_plans' => $members->count(),
                'members_with_recorded_data' => $membersWithData,
                'members_without_recorded_data' => $members->count() - $membersWithData,
                ...$this->dataQuality($dailyRecords),
                'duplicate_member_ids' => $members
                    ->filter(fn (array $member): bool => count($member['weekly_plan_ids']) > 1)
                    ->pluck('member_id')->values()->all(),
                'duplicate_record_dates' => $duplicateRecordDates,
                'invalid_plan_ids' => $plans
                    ->filter(fn (WeeklyActionPlan $plan): bool => $plan->end_date->toDateString() < $startDate
                        || $plan->end_date->toDateString() > $endDate)
                    ->pluck('id')->values()->all(),
            ],
            'members' => $members->all(),
        ];
    }

    private function analyzeMember(int $memberId, Collection $plans): array
    {
        $metrics = $this->scopedMetrics($plans);
        $dailyRecords = $metrics->map(fn (DailyMetric $metric): array => [
            'weekly_plan_id' => (int) $metric->weekly_plan_id,
            ...$this->metricAnalysis->describeDailyMetric($metric),
        ]);

        $targets = [];
        foreach (self::TARGET_FIELDS as $category => $field) {
            $targets[$category] = $this->metricAnalysis->resolveIndividualTarget($category, (int) $plans->sum($field));
        }

        return [
            'member_id' => $memberId,
            'weekly_plan_ids' => $plans->pluck('id')->values()->all(),
            'metrics' => $this->metricAnalysis->summarizeMetrics($metrics, $targets),
            'data_quality' => [
                ...$this->dataQuality($dailyRecords),
                'duplicate_record_dates' => $dailyRecords->pluck('record_date')->duplicates()->unique()->values()->all(),
            ],
            'daily_metrics' => $dailyRecords->values()->all(),
        ];
    }

    private function scopedMetrics(Collection $plans): Collection
    {
        // The eager-loaded rows are already bounded by the selected week's dates.
        // Also respect a plan's stored end date, including shortened working weeks.
        return $plans->flatMap(fn (WeeklyActionPlan $plan) => $plan->dailyMetrics
            ->filter(fn (DailyMetric $metric): bool => $metric->record_date->toDateString() <= $plan->end_date->toDateString()))
            ->sortBy([['record_date', 'asc'], ['id', 'asc']])->values();
    }

    private function companyTargets(Collection $plans): array
    {
        $targets = [];
        foreach (self::TARGET_FIELDS as $category => $field) {
            $configuredTarget = (int) $plans->sum($field);
            $targets[$category] = [
                'target' => $configuredTarget > 0 ? $configuredTarget : self::DEFAULT_COMPANY_TARGETS[$category],
                'target_source' => $configuredTarget > 0 ? 'weekly_plans' : 'default_company_target',
                'configured_target' => $configuredTarget,
            ];
        }

        return $targets;
    }

    private function dataQuality(Collection $dailyRecords): array
    {
        $reportedDates = $dailyRecords->where('has_recorded_data', true)->pluck('record_date')->unique();

        return [
            'metric_rows' => $dailyRecords->count(),
            'days_with_recorded_data' => $reportedDates->count(),
            'comment_count' => $dailyRecords->whereNotNull('comment')->count(),
            'has_recorded_data' => $reportedDates->isNotEmpty(),
        ];
    }
}
