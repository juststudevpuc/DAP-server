<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class AdminSettingController extends Controller
{
    public function getAutoAlertsStatus()
    {
        $setting = Setting::query()->where('key', 'telegram_auto_alerts')->first();

        return response()->json([
            'success' => true,
            'auto_alerts_enabled' => filter_var($setting?->value ?? false, FILTER_VALIDATE_BOOLEAN),
        ]);
    }

    public function toggleAutoAlerts(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'enabled' => ['required', 'boolean'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $enabled = (bool) $validator->validated()['enabled'];
        DB::transaction(function () use ($request, $enabled): void {
            Setting::updateOrCreate(
                ['key' => 'telegram_auto_alerts'],
                ['value' => $enabled ? '1' : '0'],
            );
            AuditLogger::log(
                'telegram.auto_alerts_toggled',
                $request,
                $enabled ? 'Enabled automatic Telegram alerts.' : 'Disabled automatic Telegram alerts.',
                null,
                ['enabled' => $enabled],
            );
        });

        return response()->json([
            'success' => true,
            'auto_alerts_enabled' => $enabled,
        ]);
    }

    public function getSystemSettingsData()
    {
        $users = User::select('id', 'name', 'email', 'telegram_chat_id', 'telegram_notifications_enabled')->get();

        return response()->json([
            'success' => true,
            'users' => $users,
        ]);
    }

   public function toggleUserTelegram(Request $request, $id)
{
    if (!$request->user()->isSuperAdmin() && !$request->user()->isAdmin()) {
        return response()->json([
            'success' => false,
            'message' => 'Unauthorized.'
        ], 403);
    }

    $validated = $request->validate([
        'telegram_notifications_enabled' => 'required|boolean',
    ]);

    $user = User::findOrFail($id);
    $requestedValue = (bool) $validated['telegram_notifications_enabled'];
    $user->telegram_notifications_enabled = $requestedValue;
    DB::transaction(function () use ($request, $user): void {
        $user->saveOrFail();
        AuditLogger::log(
            'user.telegram_notifications_changed',
            $request,
            "Updated Telegram notification preference for {$user->name}.",
            $user,
            ['telegram_notifications_enabled' => (bool) $user->telegram_notifications_enabled],
        );
    });
    $user->refresh();

    $persistedValue = (bool) $user->telegram_notifications_enabled;
    if ($persistedValue !== $requestedValue) {
        return response()->json([
            'success' => false,
            'message' => 'Telegram alert setting was not persisted.',
            'telegram_notifications_enabled' => $persistedValue,
        ], 500);
    }

    return response()->json([
        'success' => true,
        'message' => "Telegram alerts updated for {$user->name}.",
        'telegram_notifications_enabled' => $persistedValue,
        'updated_user' => $user
    ]);
}

    public function sendInstantTestReminder(Request $request, $id)
    {
        $user = User::findOrFail($id);
        AuditLogger::log(
            'telegram.test_reminder_requested',
            $request,
            "Requested a Telegram test reminder for {$user->name}.",
            $user,
        );

        if (!$user->telegram_chat_id) {
            return response()->json([
                'success' => false,
                'message' => "{$user->name} has not linked their Telegram account yet."
            ], 400);
        }

        $botToken = config('services.telegram.bot_token');

        if (!$botToken) {
            return response()->json([
                'success' => false,
                'message' => 'Telegram Bot Token is missing in environment variables.'
            ], 500);
        }

        $message = "⚠️ អេប្រុសស្អាត {$user->name},\n\n ជួយបញ្ចប់ Daily Action Plan របស់អ្នកសម្រាប់ថ្ងៃនេះ។\n\n Hort mes!";

        $response = Http::post("https://api.telegram.org/bot{$botToken}/sendMessage", [
            'chat_id' => $user->telegram_chat_id,
            'text' => $message,
        ]);

        if ($response->successful()) {
            return response()->json([
                'success' => true,
                'message' => "Reminder successfully sent to {$user->name}!"
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Failed to communicate with Telegram API.'
        ], 500);
    }
}
