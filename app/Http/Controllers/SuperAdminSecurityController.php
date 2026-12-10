<?php

namespace App\Http\Controllers;

use App\Models\SecurityEvent;
use App\Models\Setting;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

class SuperAdminSecurityController extends Controller
{
    public function index(): JsonResponse
    {
        $since = now()->subDay();
        $sessions = SanctumToken::query()
            ->where('tokenable_type', (new User())->getMorphClass())
            ->with('tokenable:id,name,email,role')
            ->latest('created_at')
            ->limit(100)
            ->get()
            ->map(fn (SanctumToken $token): array => [
                'id' => $token->id,
                'user_id' => $token->tokenable_id,
                'user_name' => $token->tokenable?->name,
                'user_email' => $token->tokenable?->email,
                'user_role' => $token->tokenable?->role,
                'name' => $token->name,
                'ip_address' => $token->ip_address,
                'user_agent' => $token->user_agent,
                'device_type' => $token->device_type,
                'browser' => $token->browser,
                'operating_system' => $token->operating_system,
                'last_activity' => $token->last_used_at?->utc()->toIso8601String(),
                'created_at' => $token->created_at?->utc()->toIso8601String(),
            ]);

        $events = SecurityEvent::query()
            ->with('user:id,name,email')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (SecurityEvent $event): array => [
                'id' => $event->id,
                'event_type' => $event->event_type,
                'severity' => $event->severity,
                'user' => $event->user ? [
                    'id' => $event->user->id,
                    'name' => $event->user->name,
                    'email' => $event->user->email,
                ] : null,
                'email' => $event->email,
                'ip_address' => $event->ip_address,
                'device_type' => $event->device_type,
                'browser' => $event->browser,
                'operating_system' => $event->operating_system,
                'description' => $event->description,
                'metadata' => $event->metadata,
                'created_at' => $event->created_at?->utc()->toIso8601String(),
            ]);

        $chatRecipients = User::query()
            ->whereIn('role', ['admin', 'super_admin'])
            ->whereNotNull('telegram_chat_id')
            ->orderBy('name')
            ->get(['id', 'name', 'telegram_chat_id'])
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'chat_id_masked' => $this->maskChatId((string) $user->telegram_chat_id),
            ]);

        return response()->json([
            'stats' => [
                'failed_logins_24h' => SecurityEvent::query()
                    ->where('event_type', 'login.failed')
                    ->where('created_at', '>=', $since)
                    ->count(),
                'new_registrations_7d' => SecurityEvent::query()
                    ->where('event_type', 'registration.created')
                    ->where('created_at', '>=', now()->subDays(7))
                    ->count(),
                'active_sessions' => SanctumToken::query()
                    ->where('tokenable_type', (new User())->getMorphClass())
                    ->count(),
                'security_alerts_24h' => SecurityEvent::query()
                    ->where('severity', '!=', 'info')
                    ->where('created_at', '>=', $since)
                    ->count(),
            ],
            'events' => $events,
            'sessions' => $sessions,
            'settings' => [
                'telegram_alerts_enabled' => $this->telegramAlertsEnabled(),
                'telegram_configured' => (bool) config('services.telegram.bot_token'),
                'recipients' => $chatRecipients,
            ],
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'telegram_alerts_enabled' => ['required', 'boolean'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $enabled = (bool) $validator->validated()['telegram_alerts_enabled'];
        DB::transaction(function () use ($request, $enabled): void {
            Setting::updateOrCreate(
                ['key' => 'security_telegram_alerts'],
                ['value' => $enabled ? '1' : '0'],
            );
            AuditLogger::log(
                'security.telegram_alerts_changed',
                $request,
                $enabled
                    ? 'Enabled Telegram security alerts.'
                    : 'Disabled Telegram security alerts.',
                null,
                ['enabled' => $enabled],
            );
        });

        return response()->json([
            'telegram_alerts_enabled' => $enabled,
            'telegram_configured' => (bool) config('services.telegram.bot_token'),
        ]);
    }

    private function telegramAlertsEnabled(): bool
    {
        $value = Setting::query()->where('key', 'security_telegram_alerts')->value('value');

        return $value === null || filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function maskChatId(string $chatId): string
    {
        return str_repeat('•', max(0, mb_strlen($chatId) - 4)) . mb_substr($chatId, -4);
    }
}
