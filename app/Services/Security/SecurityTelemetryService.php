<?php

namespace App\Services\Security;

use App\Models\SecurityEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class SecurityTelemetryService
{
    public function __construct(
        private readonly SecurityTrafficCounter $traffic,
        private readonly SecurityTelemetrySanitizer $sanitizer,
    ) {}

    public function record(Request $request, Response $response): void
    {
        try {
            $this->traffic->record($request, $response);
        } catch (Throwable $exception) {
            Log::warning('Unable to increment security traffic counter.', [
                'exception' => $exception::class,
            ]);
        }

        $status = $response->getStatusCode();
        if (!$this->shouldLogStatus($status)) {
            return;
        }

        try {
            $this->recordEvent($request, $response, $status);
        } catch (Throwable $exception) {
            // Telemetry must never break the request or mask the original error.
            Log::warning('Unable to persist security telemetry event.', [
                'status' => $status,
                'exception' => $exception::class,
            ]);
        }
    }

    private function shouldLogStatus(int $status): bool
    {
        return in_array($status, [401, 403, 404, 429], true) || $status >= 500;
    }

    private function recordEvent(Request $request, Response $response, int $status): void
    {
        $classification = $this->classify($request, $status);
        $ip = $request->ip();
        $path = $this->sanitizer->path($request->path());
        $method = strtoupper(mb_substr($request->method(), 0, 10));

        // Flood deduplication: identical requests from the same source in the
        // same window are collapsed. Sampling caps noisy scanner traffic.
        if (!$this->passesFloodControl($classification['event_type'], $ip, $method, $path, $status)) {
            return;
        }

        $metadata = $classification['metadata'] ?? [];
        if ($status === 429 && $response->headers->has('Retry-After')) {
            $metadata['retry_after'] = (int) $response->headers->get('Retry-After');
        }

        SecurityEvent::create([
            'event_type' => $classification['event_type'],
            'severity' => $classification['severity'],
            'source_ip' => $ip,
            'ip_address' => $ip,
            'country_code' => $this->sanitizer->countryCode(
                $request->header('CF-IPCountry') ?? $request->header('X-Country-Code'),
            ),
            'target_path' => $path,
            'method' => $method,
            'status_code' => $status,
            'action_taken' => $classification['action_taken'],
            'occurred_at' => now(),
            'user_agent' => $this->sanitizer->userAgent($request->userAgent()),
            'description' => $classification['description'],
            'metadata' => $this->sanitizer->metadata($metadata),
        ]);
    }

    /**
     * @return array{event_type:string,severity:string,action_taken:string,description:string,metadata:array}
     */
    private function classify(Request $request, int $status): array
    {
        $path = strtolower('/' . ltrim($this->sanitizer->path($request->path()), '/'));
        $isWebhook = str_contains($path, '/webhook');
        $isLogin = str_contains($path, '/login') || str_contains($path, '/auth');
        $isSensitiveProbe = $this->isSensitiveProbePath($path);

        if ($status >= 500) {
            return [
                'event_type' => 'server_5xx',
                'severity' => $status >= 503 ? 'critical' : 'high',
                'action_taken' => 'alerted',
                'description' => "Server error response (HTTP {$status}).",
                'metadata' => ['status_code' => $status],
            ];
        }

        if ($status === 429) {
            return [
                'event_type' => 'rate_limit_429',
                'severity' => $isLogin || $isSensitiveProbe ? 'high' : 'medium',
                'action_taken' => 'rate_limited',
                'description' => 'Rate limit exceeded for request source.',
                'metadata' => ['status_code' => $status],
            ];
        }

        if ($status === 401) {
            if ($isWebhook) {
                return [
                    'event_type' => 'webhook_reject',
                    'severity' => 'high',
                    'action_taken' => 'blocked',
                    'description' => 'Webhook request was rejected.',
                    'metadata' => ['status_code' => $status],
                ];
            }

            if ($isLogin) {
                return [
                    'event_type' => 'failed_login',
                    'severity' => 'medium',
                    'action_taken' => 'logged',
                    'description' => 'Failed authentication attempt.',
                    'metadata' => ['status_code' => $status],
                ];
            }

            return [
                'event_type' => 'token_anomaly',
                'severity' => 'medium',
                'action_taken' => 'logged',
                'description' => 'Unauthorized request with a missing or invalid token.',
                'metadata' => ['status_code' => $status],
            ];
        }

        if ($status === 403) {
            if ($isWebhook) {
                return [
                    'event_type' => 'webhook_reject',
                    'severity' => 'high',
                    'action_taken' => 'blocked',
                    'description' => 'Webhook request was rejected.',
                    'metadata' => ['status_code' => $status],
                ];
            }

            if ($isSensitiveProbe) {
                return [
                    'event_type' => 'waf_probe',
                    'severity' => 'high',
                    'action_taken' => 'blocked',
                    'description' => 'Sensitive endpoint probe was blocked.',
                    'metadata' => ['status_code' => $status],
                ];
            }

            return [
                'event_type' => 'forbidden_403',
                'severity' => str_contains($path, '/admin') ? 'high' : 'medium',
                'action_taken' => 'blocked',
                'description' => 'Forbidden request blocked by authorization policy.',
                'metadata' => ['status_code' => $status],
            ];
        }

        // 404 scanner probe
        if ($isWebhook) {
            return [
                'event_type' => 'webhook_reject',
                'severity' => 'high',
                'action_taken' => 'blocked',
                'description' => 'Webhook request was rejected.',
                'metadata' => ['status_code' => $status],
            ];
        }

        return [
            'event_type' => 'waf_probe',
            'severity' => $isSensitiveProbe ? 'high' : 'low',
            'action_taken' => 'logged',
            'description' => $isSensitiveProbe
                ? 'Scanner probe against a sensitive path.'
                : 'Request to an unknown endpoint.',
            'metadata' => ['status_code' => $status],
        ];
    }

    private function isSensitiveProbePath(string $path): bool
    {
        return preg_match(
            '#(\.env|\.git|wp-admin|wp-login|phpmyadmin|pma|vendor/|composer\.json|config/|backup|dump|etc/passwd|actuator|server-status|xmlrpc|eval-stdin)#i',
            $path,
        ) === 1;
    }

    private function passesFloodControl(
        string $eventType,
        ?string $ip,
        string $method,
        string $path,
        int $status,
    ): bool {
        $fingerprint = hash('sha256', implode('|', [
            $eventType,
            $ip ?? 'unknown',
            $method,
            $path,
            (string) $status,
        ]));

        $dedupeSeconds = match ($eventType) {
            'server_5xx' => 30,
            'rate_limit_429' => 15,
            'failed_login' => 10,
            default => 60,
        };

        if (!Cache::add("security:telemetry:dedupe:{$fingerprint}", 1, $dedupeSeconds)) {
            return false;
        }

        if ($eventType === 'waf_probe') {
            $minute = intdiv(now()->getTimestamp(), 60);
            $capKey = 'security:telemetry:probe-cap:' . hash('sha256', ($ip ?? 'unknown') . ':' . $minute);
            Cache::add($capKey, 0, 60);
            $count = Cache::increment($capKey);

            if ($count > 30) {
                return false;
            }
        }

        return true;
    }
}
