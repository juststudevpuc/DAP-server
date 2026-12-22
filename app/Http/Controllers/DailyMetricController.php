<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateDailyMetricRequest;
use App\Models\DailyMetric;
use App\Services\WeeklyMetricAnalysisService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class DailyMetricController extends Controller
{
    public function update(
        UpdateDailyMetricRequest $request,
        DailyMetric $dailyMetric,
        WeeklyMetricAnalysisService $analysisService
    ): JsonResponse {
        DB::transaction(function () use ($request, $dailyMetric, $analysisService): void {
            $weeklyPlan = $dailyMetric->weeklyPlan()->lockForUpdate()->firstOrFail();

            $dailyMetric->refresh()->update($request->validated());
            $weeklyPlan->update($analysisService->footerSummary($weeklyPlan));
        });

        return response()->json([
            'message' => 'Daily metrics updated and weekly summary recalculated successfully.',
            'data' => $dailyMetric
        ]);
    }
}
