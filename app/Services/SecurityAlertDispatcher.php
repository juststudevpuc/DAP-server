<?php

namespace App\Services;

use App\Models\SecurityEvent;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SecurityAlertDispatcher
{
    public function send(SecurityEvent $event): void
    {
        $enabled = Setting::query()->where('key', 'security_telegram_alerts')->value('value');
        if ($enabled !== null && !filter_var($enabled, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $botToken = config('services.telegram.bot_token');
        if (!$botToken) {
            Log::warning('Security Telegram alert skipped because the bot token is not configured.', [
                'event_id' => $event->id,
            ]);
            return;
        }

        $chatIds = User::query()
            ->whereIn('role', ['admin', 'super_admin'])
            ->whereNotNull('telegram_chat_id')
            ->pluck('telegram_chat_id')
            ->unique()
            ->filter();

        foreach ($chatIds as $chatId) {
            try {
                $response = Http::timeout(5)->post(
                    "https://api.telegram.org/bot{$botToken}/sendMessage",
                    [
                        'chat_id' => $chatId,
                        'text' => $this->message($event),
                    ],
                );

                if (!$response->successful() || !$response->json('ok')) {
                    Log::warning('Telegram rejected a security alert.', [
                        'event_id' => $event->id,
                        'status' => $response->status(),
                    ]);
                }
            } catch (ConnectionException $exception) {
                Log::warning('Telegram security alert delivery failed.', [
                    'event_id' => $event->id,
                    'exception' => $exception::class,
                ]);
            }
        }
    }

    private function message(SecurityEvent $event): string
    {
        $lines = [
            'SOLVE Security Alert: ' . str_replace(['.', '_'], ' ', $event->event_type),
            'Severity: ' . strtoupper($event->severity),
        ];

        if ($event->email) {
            $lines[] = 'Account: ' . $event->email;
        }
        if ($event->ip_address) {
            $lines[] = 'IP: ' . $event->ip_address;
        }
        if ($event->browser || $event->operating_system) {
            $lines[] = 'Device: ' . implode(' · ', array_filter([
                $event->device_type,
                $event->browser,
                $event->operating_system,
            ]));
        }
        $lines[] = 'Details: ' . $event->description;
        $lines[] = 'Time: ' . $event->created_at?->utc()->toIso8601String();

        return mb_substr(implode("\n", $lines), 0, 3500);
    }
}
