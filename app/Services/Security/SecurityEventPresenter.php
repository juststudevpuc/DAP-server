<?php

namespace App\Services\Security;

use App\Models\SecurityEvent;

class SecurityEventPresenter
{
    public function present(SecurityEvent $event): array
    {
        return [
            'id' => $event->id,
            'timestamp' => ($event->occurred_at ?? $event->created_at)?->utc()->toIso8601String(),
            'ip' => $event->source_ip ?? $event->ip_address,
            'country' => $event->country_code,
            'countryCode' => $event->country_code,
            'method' => $event->method,
            'endpoint' => $event->target_path ?: '/',
            'target_path' => $event->target_path,
            'attackType' => $this->attackType($event->event_type, $event->description),
            'event_type' => $event->event_type,
            'severity' => strtolower((string) $event->severity),
            'action' => $this->actionLabel($event->action_taken, $event->status_code),
            'action_taken' => $event->action_taken,
            'statusCode' => $event->status_code,
            'status_code' => $event->status_code,
            'description' => $event->description,
            'userAgent' => $event->user_agent,
            'metadata' => $event->metadata,
        ];
    }

    public function attackType(?string $eventType, ?string $fallback = null): string
    {
        return match ((string) $eventType) {
            'failed_login', 'login.failed' => 'Failed login',
            'login.repeated_failures' => 'Repeated failed logins',
            'rate_limit_429' => 'Rate limit exceeded',
            'waf_probe' => 'Scanner probe',
            'forbidden_403' => 'Forbidden access attempt',
            'server_5xx' => 'Server error',
            'token_anomaly' => 'Token anomaly',
            'webhook_reject' => 'Webhook rejected',
            'login.suspicious' => 'Suspicious login',
            'registration.created' => 'New registration',
            default => $fallback ?: ucfirst(str_replace(['.', '_'], ' ', (string) $eventType)),
        };
    }

    public function actionLabel(?string $action, ?int $statusCode = null): string
    {
        return match ((string) $action) {
            'blocked' => 'Blocked',
            'rate_limited' => 'Rate-limited',
            'alerted' => 'Alerted',
            'logged' => 'Logged',
            default => match (true) {
                $statusCode === 429 => 'Rate-limited',
                $statusCode === 403, $statusCode === 404 => 'Blocked',
                $statusCode !== null && $statusCode >= 500 => 'Alerted',
                default => 'Logged',
            },
        };
    }

    public function countryName(?string $countryCode): ?string
    {
        if ($countryCode === null || $countryCode === '') {
            return null;
        }

        $countries = [
            'AU' => 'Australia',
            'BR' => 'Brazil',
            'CA' => 'Canada',
            'CN' => 'China',
            'DE' => 'Germany',
            'FR' => 'France',
            'GB' => 'United Kingdom',
            'ID' => 'Indonesia',
            'IN' => 'India',
            'JP' => 'Japan',
            'KH' => 'Cambodia',
            'KR' => 'South Korea',
            'MY' => 'Malaysia',
            'NL' => 'Netherlands',
            'RO' => 'Romania',
            'RU' => 'Russia',
            'SG' => 'Singapore',
            'TH' => 'Thailand',
            'US' => 'United States',
            'VN' => 'Vietnam',
        ];

        $code = strtoupper($countryCode);

        return $countries[$code] ?? $code;
    }
}
