<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class SuperAdminDashboardController extends Controller
{
    public function overview(): JsonResponse
    {
        $totalUsers = User::count();
        $admins = User::whereIn('role', ['admin', 'super_admin'])->count();
        $telegramLinked = User::whereNotNull('telegram_chat_id')->count();
        $unlinked = max(0, $totalUsers - $telegramLinked);

        $alerts = [];
        if (!config('services.telegram.bot_token')) {
            $alerts[] = [
                'type' => 'critical',
                'title' => 'Telegram is not configured',
                'message' => 'Add TELEGRAM_BOT_TOKEN to enable Telegram notifications.',
            ];
        }
        if ($unlinked > 0) {
            $alerts[] = [
                'type' => 'warning',
                'title' => 'Users have not linked Telegram',
                'message' => "{$unlinked} user(s) have no linked Telegram account.",
            ];
        }

        $recentUsers = User::query()
            ->select(['id', 'name', 'email', 'role', 'telegram_chat_id', 'created_at'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'telegram_chat_id' => $user->telegram_chat_id,
                'created_at' => $user->created_at?->utc()->toIso8601String(),
            ]);

        return response()->json([
            'stats' => [
                'total_users' => $totalUsers,
                'admins' => $admins,
                'telegram_linked' => $telegramLinked,
                'telegram_percent' => $totalUsers > 0
                    ? round(($telegramLinked / $totalUsers) * 100, 1)
                    : 0,
            ],
            'recent_users' => $recentUsers,
            'alerts' => $alerts,
        ]);
    }

    public function settings(): JsonResponse
    {
        return response()->json($this->settingsPayload());
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'workspace_name' => ['required', 'string', 'max:120'],
            'timezone' => ['required', 'string', 'timezone'],
            'telegram_daily_ping' => ['required', 'boolean'],
            'telegram_weekly_summary' => ['required', 'boolean'],
            'enforce_2fa_super_admin' => ['required', 'boolean'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $settings = $validator->validated();
        DB::transaction(function () use ($settings, $request): void {
            foreach ($settings as $key => $value) {
                Setting::updateOrCreate(
                    ['key' => $key],
                    ['value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value],
                );
            }

            AuditLogger::log(
                'settings.updated',
                $request,
                'Updated Super Admin workspace settings.',
                null,
                ['fields' => array_keys($settings)],
            );
        });

        return response()->json($this->settingsPayload());
    }

    private function settingsPayload(): array
    {
        $defaults = [
            'workspace_name' => config('app.name', 'Workspace'),
            'timezone' => config('app.timezone', 'UTC'),
            'telegram_daily_ping' => false,
            'telegram_weekly_summary' => false,
            'enforce_2fa_super_admin' => false,
        ];
        $stored = Setting::query()
            ->whereIn('key', array_keys($defaults))
            ->pluck('value', 'key');

        foreach (['telegram_daily_ping', 'telegram_weekly_summary', 'enforce_2fa_super_admin'] as $key) {
            if ($stored->has($key)) {
                $defaults[$key] = filter_var($stored[$key], FILTER_VALIDATE_BOOLEAN);
            }
        }

        foreach (['workspace_name', 'timezone'] as $key) {
            if ($stored->has($key)) {
                $defaults[$key] = (string) $stored[$key];
            }
        }

        return $defaults;
    }
}
