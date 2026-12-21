<?php

use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Controllers\AiAnalyzeController;
use App\Http\Controllers\AdminSettingController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DailyMetricController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\DocRequirementController;
use App\Http\Controllers\FlowchartController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\SecurityDashboardController;
use App\Http\Controllers\SuperAdminDashboardController;
use App\Http\Controllers\SuperAdminHealthController;
use App\Http\Controllers\SuperAdminSecurityController;
use App\Http\Controllers\SuperAdminSessionController;
use App\Http\Controllers\TelegramController;
use App\Http\Controllers\WeeklyActionPlanController;
use App\Http\Middleware\CheckBlockedIp;
use App\Http\Middleware\RecordSecurityTelemetry;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Zero-DB health check for Render & uptime monitors (keeps Neon free tier asleep when idle)
Route::get('/health', function () {
    return response()->json(['status' => 'ok']);
})->withoutMiddleware([RecordSecurityTelemetry::class, CheckBlockedIp::class]);

Route::get('/public/stats', function () {
    return response()->json([
        'success' => true,
        'total_users' => User::count(),
    ]);
});

// 1. Public Routes (No authentication required)
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

// ðŸš¨ TELEGRAM WEBHOOK: Must be public because Telegram's servers don't log in.
Route::post('/telegram/{secret}/webhook', [TelegramController::class, 'handleWebhook']);

// 2. Protected Routes (Require a valid Bearer token)
Route::middleware('auth:sanctum')->group(function () {

    // Auth Routes
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', function (Request $request) {
        return $request->user();
    });

    Route::post('/flowcharts/generate', [FlowchartController::class, 'generate']);

    // AI Analyze
    Route::get('/projects', [AiAnalyzeController::class, 'projects']);
    Route::get('/history', [AiAnalyzeController::class, 'history']);
    Route::get('/session/{id}', [AiAnalyzeController::class, 'session'])->whereNumber('id');
    Route::post('/analyze', [AiAnalyzeController::class, 'analyze']);
    Route::post('/followUp', [AiAnalyzeController::class, 'followUp']);

    Route::post('/doc-requirements/ai-generate', [DocRequirementController::class, 'aiGenerate']);
    Route::post('/doc-requirements/send-telegram', [DocRequirementController::class, 'sendTelegram']);
    Route::post('/doc-requirements/{id}/send-telegram', [DocRequirementController::class, 'sendTelegram']);
    Route::get('/doc-requirements', [DocRequirementController::class, 'index']);
    Route::post('/doc-requirements', [DocRequirementController::class, 'store']);
    Route::get('/doc-requirements/{id}', [DocRequirementController::class, 'show']);
    Route::put('/doc-requirements/{id}', [DocRequirementController::class, 'update']);
    Route::delete('/doc-requirements/{id}', [DocRequirementController::class, 'destroy']);

    Route::post('/weekly-plans/{weeklyPlan}/complete', [WeeklyActionPlanController::class, 'completeWeek']);
    Route::delete('/weekly-plans/{weeklyPlan}', [WeeklyActionPlanController::class, 'destroy']);

    // Telegram Link & Image Routes
    Route::get('/telegram/link', [TelegramController::class, 'generateLink']);
    Route::post('/telegram/send-image', [TelegramController::class, 'sendImageToUser']);
    Route::post('/telegram/send-daily-images', [TelegramController::class, 'sendDailyImagesToTelegram']);
    Route::post('/telegram/send-weekly-images', [TelegramController::class, 'sendWeeklyImagesToTelegram']);

    // Telegram ID clearing is restricted to Super Admins.
    Route::patch('/admin/users/{id}/clear-telegram', [UserManagementController::class, 'clearTelegram'])
        ->middleware('isSuperAdmin');

    // ðŸš¨ Place this BEFORE the apiResource!
    Route::get('/weekly-plans/current', [WeeklyActionPlanController::class, 'current']);

    // App Data Routes
    Route::get('/weekly-plans/{weeklyPlan}/analysis', [WeeklyActionPlanController::class, 'analysis']);
    Route::post('/weekly-plans/{weeklyPlan}/recommendations', [WeeklyActionPlanController::class, 'recommendations']);
    Route::apiResource('weekly-plans', WeeklyActionPlanController::class);
    Route::patch('daily-metrics/{dailyMetric}', [DailyMetricController::class, 'update']);

    // Admin & Super Admin Shared Group
    Route::middleware('isAdmin')->prefix('admin')->group(function () {
        Route::get('/users', [UserManagementController::class, 'index']);
        Route::put('/users/{user}/reset-password', [UserManagementController::class, 'adminResetPassword']);
        Route::get('/company-summary', [WeeklyActionPlanController::class, 'companySummary']);
        Route::get('/company-summary/analysis', [WeeklyActionPlanController::class, 'teamWeeklyAnalysis']);
        Route::post('/company-summary/recommendations', [WeeklyActionPlanController::class, 'teamRecommendations']);
        Route::get('/member-plan', [WeeklyActionPlanController::class, 'getMemberPlan']);
        Route::get('/team-reports', [WeeklyActionPlanController::class, 'teamReportsSummary']);

        // Auto Telegram Alerts & System Settings Routes (Protected by isAdmin)
        Route::get('/telegram/auto-alerts', [AdminSettingController::class, 'getAutoAlertsStatus']);
        Route::post('/telegram/auto-alerts', [AdminSettingController::class, 'toggleAutoAlerts']);
        Route::get('/system-settings', [AdminSettingController::class, 'getSystemSettingsData']);
        Route::post('/users/{id}/telegram-toggle', [AdminSettingController::class, 'toggleUserTelegram']);
        Route::post('/users/{id}/settings', [AdminSettingController::class, 'toggleUserTelegram']); // Dedicated modal save route
        Route::post('/users/{id}/telegram-test', [AdminSettingController::class, 'sendInstantTestReminder']);
    });

    // Kept outside prefix('admin') so existing frontend URL (/api/company-summary/notes) does not break
    Route::post('/company-summary/notes', [WeeklyActionPlanController::class, 'saveSummaryNotes'])
        ->middleware('isAdmin');

    // Super Admin Exclusive Group
    Route::middleware('isSuperAdmin')->prefix('super-admin')->group(function () {
        Route::get('/overview', [SuperAdminDashboardController::class, 'overview']);
        Route::get('/settings', [SuperAdminDashboardController::class, 'settings']);
        Route::put('/settings', [SuperAdminDashboardController::class, 'updateSettings']);
        Route::get('/departments', [DepartmentController::class, 'index']);
        Route::post('/departments', [DepartmentController::class, 'store']);
        Route::put('/departments/{department}', [DepartmentController::class, 'update']);
        Route::delete('/departments/{department}', [DepartmentController::class, 'destroy']);
        Route::get('/audit-logs', [AuditLogController::class, 'index']);
        Route::get('/announcements', [AnnouncementController::class, 'index']);
        Route::post('/announcements', [AnnouncementController::class, 'store']);
        Route::get('/health', [SuperAdminHealthController::class, 'show']);
        Route::get('/integrations', [IntegrationController::class, 'index']);
        Route::post('/integrations/{name}/test', [IntegrationController::class, 'test']);
        Route::get('/sessions', [SuperAdminSessionController::class, 'index']);
        Route::delete('/sessions/{id}', [SuperAdminSessionController::class, 'destroy']);
        Route::get('/security', [SuperAdminSecurityController::class, 'index']);
        Route::put('/security/settings', [SuperAdminSecurityController::class, 'updateSettings']);
        Route::patch('/users/{user}/role', [UserManagementController::class, 'updateRole']);
        Route::delete('/users/{user}', [UserManagementController::class, 'destroy']);
    });

    // Security Dashboard
    // Read/inspect: user, admin, super_admin, security_admin.
    // Write (block/unblock): admin, super_admin, security_admin only.
    Route::prefix('security')->group(function () {
        Route::middleware('security.read')->group(function () {
            Route::get('/overview', [SecurityDashboardController::class, 'overview']);
            Route::get('/timeseries', [SecurityDashboardController::class, 'timeseries']);
            Route::get('/events', [SecurityDashboardController::class, 'events']);
            Route::get('/offenders', [SecurityDashboardController::class, 'offenders']);
            Route::get('/offenders/{ip}', [SecurityDashboardController::class, 'inspectOffender']);

            // Compatibility aliases for the existing Security Dashboard client service.
            Route::get('/timeline', [SecurityDashboardController::class, 'timeseries']);
            Route::get('/threats', [SecurityDashboardController::class, 'events']);
            Route::get('/audit-log', [SecurityDashboardController::class, 'auditLog']);
            Route::get('/webhooks/alerts', [SecurityDashboardController::class, 'webhookAlerts']);
        });

        Route::middleware('security.write')->group(function () {
            Route::post('/ip-blocks', [SecurityDashboardController::class, 'storeIpBlock']);
            Route::delete('/ip-blocks/{ip}', [SecurityDashboardController::class, 'destroyIpBlock']);

            // Compatibility aliases for the existing Security Dashboard client service.
            Route::post('/offenders/block', [SecurityDashboardController::class, 'storeIpBlock']);
            Route::delete('/offenders/{ip}/block', [SecurityDashboardController::class, 'destroyIpBlock']);
        });
    });

});

