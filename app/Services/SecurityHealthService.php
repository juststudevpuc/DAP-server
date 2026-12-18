<?php

namespace App\Services;

use App\Models\BlockedIp;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Services\Security\SecurityEventPresenter;
use App\Services\Security\SecurityTrafficCounter;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class SecurityHealthService
{
    public const RANGES = [
        '15m' => 900,
        '1h' => 3600,
        '24h' => 86400,
        '7d' => 604800,
    ];

    public const THRESHOLDS = [
        'activeAlerts' => ['healthyMax' => 3, 'elevatedMax' => 9],
        'failedLogins1h' => ['healthyMax' => 50, 'elevatedMax' => 150],
        'rateLimited1h' => ['healthyMax' => 300, 'elevatedMax' => 800],
        'errorRate5xx' => ['healthyMax' => 1, 'elevatedMax' => 3],
    ];

    private const BUCKETS = [
        '15m' => ['points' => 15, 'step' => 60],
        '1h' => ['points' => 12, 'step' => 300],
        '24h' => ['points' => 24, 'step' => 3600],
        '7d' => ['points' => 7, 'step' => 86400],
    ];

    public function __construct(
        private readonly SecurityTrafficCounter $traffic,
        private readonly SecurityEventPresenter $presenter,
    ) {}

    public function normalizeRange(?string $range): string
    {
        return is_string($range) && array_key_exists($range, self::RANGES) ? $range : '1h';
    }

    /**
     * @return array{range:string,start:CarbonImmutable,end:CarbonImmutable,seconds:int,previous_start:CarbonImmutable,previous_end:CarbonImmutable}
     */
    public function window(string $range, ?CarbonInterface $now = null): array
    {
        $range = $this->normalizeRange($range);
        $seconds = self::RANGES[$range];
        $end = $now
            ? CarbonImmutable::instance($now)->utc()
            : CarbonImmutable::now()->utc();
        $start = $end->subSeconds($seconds);

        return [
            'range' => $range,
            'start' => $start,
            'end' => $end,
            'seconds' => $seconds,
            'previous_start' => $start->subSeconds($seconds),
            'previous_end' => $start,
        ];
    }

    public function overview(string $range = '1h'): array
    {
        $window = $this->window($range);
        $seconds = $window['seconds'];

        $current = $this->buildStats($window['start'], $window['end'], true);
        $previous = $this->buildStats($window['previous_start'], $window['previous_end'], false, false);

        $health = $this->computeHealth($current, $previous, $seconds);
        $previousHealth = $this->computeHealth($previous, null, $seconds);
        $health['previous_score'] = $previousHealth['score'];
        $health['delta'] = $health['score'] - $previousHealth['score'];

        $failedHourly = (int) round($current['failed_logins'] * 3600 / max($seconds, 1));
        $previousFailedHourly = (int) round($previous['failed_logins'] * 3600 / max($seconds, 1));
        $rateHourly = (int) round($current['rate_limited_429'] * 3600 / max($seconds, 1));
        $previousRateHourly = (int) round($previous['rate_limited_429'] * 3600 / max($seconds, 1));

        $errorRate = $this->rate((int) $current['server_5xx'], (int) $current['total_requests']);
        $previousErrorRate = $this->rate((int) $previous['server_5xx'], (int) $previous['total_requests']);
        $uptime = round(max(0, 100 - $errorRate), 2);
        $previousUptime = round(max(0, 100 - $previousErrorRate), 2);

        $efficacy = $this->firewallEfficacy($current);
        $previousEfficacy = $this->firewallEfficacy($previous);

        $activeAlerts = (int) $current['high_events'] + (int) $current['critical_events'];
        $previousActiveAlerts = (int) $previous['high_events'] + (int) $previous['critical_events'];

        $activeBlocks = 0;
        try {
            $activeBlocks = BlockedIp::query()->currentlyActive()->count();
        } catch (\Throwable) {
            $activeBlocks = 0;
        }

        $state = $health['score'] >= 85
            ? 'healthy'
            : ($health['score'] >= 60 ? 'elevated' : 'critical');
        $systemValue = match ($state) {
            'healthy' => 'Operational',
            'elevated' => 'Elevated',
            default => 'Degraded',
        };

        $blockedProbesHourly = (int) round($current['blocked_probes'] * 3600 / max($seconds, 1));
        $firewallState = ($rateHourly > 800 || $blockedProbesHourly > 800 || $failedHourly > 300)
            ? 'critical'
            : (($rateHourly > 300 || $blockedProbesHourly > 300 || $failedHourly > 150 || $efficacy < 80)
                ? 'elevated'
                : 'healthy');
        $firewallValue = match ($firewallState) {
            'healthy' => 'Active',
            'elevated' => 'Elevated',
            default => 'Under Attack',
        };

        $metrics = [
            'systemStatus' => [
                'value' => $systemValue,
                'state' => $state,
                'uptimePct' => $uptime,
            ],
            'firewallStatus' => [
                'value' => $firewallValue,
                'state' => $firewallState,
                'efficacyPct' => $efficacy,
            ],
            'activeAlerts' => $activeAlerts,
            'failedLogins1h' => $failedHourly,
            'rateLimited1h' => $rateHourly,
            'errorRate5xx' => round($errorRate, 2),
        ];

        $baselines = [
            'systemUptimePct' => $previousUptime,
            'firewallEfficacyPct' => $previousEfficacy,
            'activeAlerts' => $previousActiveAlerts,
            'failedLogins1h' => $previousFailedHourly,
            'rateLimited1h' => $previousRateHourly,
            'errorRate5xx' => round($previousErrorRate, 2),
        ];

        $deltas = [
            'systemUptimePct' => $this->delta($uptime, $previousUptime, 'higher'),
            'firewallEfficacyPct' => $this->delta($efficacy, $previousEfficacy, 'higher'),
            'activeAlerts' => $this->delta($activeAlerts, $previousActiveAlerts, 'lower'),
            'failedLogins1h' => $this->delta($failedHourly, $previousFailedHourly, 'lower'),
            'rateLimited1h' => $this->delta($rateHourly, $previousRateHourly, 'lower'),
            'errorRate5xx' => $this->delta(round($errorRate, 2), round($previousErrorRate, 2), 'lower'),
            'healthScore' => $this->delta($health['score'], $previousHealth['score'], 'higher'),
        ];

        $webhookSummary = $this->webhookAlertSummary($window['start'], $window['end']);
        $wafAlerts = (int) $current['rate_limited_429'] + (int) $current['blocked_probes'];
        $alertBreakdown = [
            'waf' => $wafAlerts,
            'webhook' => (int) $current['webhook_rejects'],
            'total' => $wafAlerts + (int) $current['webhook_rejects'],
        ];

        return [
            'range' => $window['range'],
            'window' => [
                'start' => $window['start']->toIso8601String(),
                'end' => $window['end']->toIso8601String(),
                'seconds' => $seconds,
            ],
            'health_score' => $health['score'],
            'status_label' => $health['label'],
            'health' => $health,
            'active_alerts' => $activeAlerts,
            'activeAlerts' => $activeAlerts,
            'blocked_ips' => $activeBlocks,
            'firewall' => [
                'status' => $firewallValue,
                'state' => $firewallState,
                'active_blocks' => $activeBlocks,
                'blocked_probes' => (int) $current['blocked_probes'],
                'rate_limited' => (int) $current['rate_limited_429'],
                'efficacy_pct' => $efficacy,
            ],
            'metrics' => $metrics,
            'baselines' => $baselines,
            'deltas' => $deltas,
            'thresholds' => self::THRESHOLDS,
            'alertBreakdown' => $alertBreakdown,
            'webhookAlertSummary' => $webhookSummary,
            'raw' => [
                'total_requests' => (int) $current['total_requests'],
                'failed_logins' => (int) $current['failed_logins'],
                'rate_limited_429' => (int) $current['rate_limited_429'],
                'blocked_probes' => (int) $current['blocked_probes'],
                'server_5xx' => (int) $current['server_5xx'],
                'active_sessions' => (int) $current['active_sessions'],
            ],
            'generatedAt' => CarbonImmutable::now()->utc()->toIso8601String(),
        ];
    }

    public function timeseries(string $range = '1h'): array
    {
        $range = $this->normalizeRange($range);
        $config = self::BUCKETS[$range];
        $step = $config['step'];
        $pointsCount = $config['points'];

        $nowTimestamp = now()->getTimestamp();
        $currentBucketStart = intdiv($nowTimestamp, $step) * $step;
        $firstBucketStart = $currentBucketStart - (($pointsCount - 1) * $step);

        $points = [];
        $totalNormal = 0;
        $totalBlocked = 0;

        for ($index = 0; $index < $pointsCount; $index++) {
            $bucketStart = $firstBucketStart + ($index * $step);
            $bucketEnd = $bucketStart + $step;

            $bucketStartDate = CarbonImmutable::createFromTimestampUTC($bucketStart);
            $bucketEndDate = CarbonImmutable::createFromTimestampUTC($bucketEnd);

            $row = $this->applyOccurredBetween(
                SecurityEvent::query(),
                $bucketStartDate,
                $bucketEndDate,
                false,
            )->selectRaw("
                COUNT(*) as event_total,
                SUM(CASE WHEN status_code = 401 OR event_type IN ('failed_login','token_anomaly','login.failed','login.repeated_failures') THEN 1 ELSE 0 END) as unauthorized,
                SUM(CASE WHEN status_code IN (403, 404) OR event_type IN ('waf_probe','forbidden_403') THEN 1 ELSE 0 END) as forbidden,
                SUM(CASE WHEN status_code = 429 OR event_type = 'rate_limit_429' THEN 1 ELSE 0 END) as rate_limited,
                SUM(CASE WHEN status_code >= 500 OR event_type = 'server_5xx' THEN 1 ELSE 0 END) as server_5xx
            ")->first();

            $unauthorized = (int) ($row->unauthorized ?? 0);
            $forbidden = (int) ($row->forbidden ?? 0);
            $rateLimited = (int) ($row->rate_limited ?? 0);
            $server5xx = (int) ($row->server_5xx ?? 0);
            $eventTotal = (int) ($row->event_total ?? 0);

            $blocked = $unauthorized + $forbidden + $rateLimited;
            $trafficTotal = $this->traffic->bucketTotal($bucketStart, $step);
            $totalRequests = max($trafficTotal, $eventTotal);
            $normal = max(0, $totalRequests - $blocked - $server5xx);

            $totalNormal += $normal;
            $totalBlocked += $blocked;

            $points[] = [
                'timestamp' => $bucketStartDate->toIso8601String(),
                'label' => $range === '7d'
                    ? $bucketStartDate->format('D')
                    : $bucketStartDate->format('H:i'),
                'normal' => $normal,
                'blocked' => $blocked,
                'unauthorized' => $unauthorized,
                'forbidden' => $forbidden,
                'rateLimited' => $rateLimited,
                'total' => $totalRequests,
                'server5xx' => $server5xx,
            ];
        }

        return [
            'timeframe' => $range,
            'range' => $range,
            'points' => $points,
            'totals' => [
                'normal' => $totalNormal,
                'blocked' => $totalBlocked,
            ],
        ];
    }

    public function offenders(string $range = '7d', int $limit = 10): array
    {
        $range = $this->normalizeRange($range);
        $limit = max(1, min(100, $limit));
        $window = $this->window($range);

        $baseQuery = fn (): Builder => $this->applyOccurredBetween(
            SecurityEvent::query(),
            $window['start'],
            $window['end'],
            true,
        )->where(function (Builder $builder): void {
            $builder->whereNotNull('source_ip')
                ->orWhereNotNull('ip_address');
        });

        $rows = $baseQuery()
            ->selectRaw("
                COALESCE(source_ip, ip_address) as offender_ip,
                COUNT(*) as hits,
                MIN(COALESCE(occurred_at, created_at)) as first_seen,
                MAX(COALESCE(occurred_at, created_at)) as last_seen,
                SUM(CASE WHEN severity = 'critical' THEN 1 ELSE 0 END) as critical_count,
                SUM(CASE WHEN severity = 'high' THEN 1 ELSE 0 END) as high_count,
                SUM(CASE WHEN status_code IN (401, 403, 404, 429)
                    OR event_type IN ('failed_login','rate_limit_429','waf_probe','forbidden_403','token_anomaly','login.failed')
                    OR action_taken IN ('blocked','rate_limited') THEN 1 ELSE 0 END) as blocked_count,
                SUM(CASE WHEN event_type = 'rate_limit_429' OR status_code = 429 THEN 1 ELSE 0 END) as rate_limited_count
            ")
            ->groupByRaw('COALESCE(source_ip, ip_address)')
            ->orderByDesc('hits')
            ->limit($limit)
            ->get();

        $totalQuery = $baseQuery()
            ->selectRaw('COUNT(DISTINCT COALESCE(source_ip, ip_address)) as aggregate')
            ->first();
        $total = (int) ($totalQuery?->aggregate ?? 0);

        $offenders = $rows
            ->map(fn ($row): array => $this->formatOffenderRow($row, $baseQuery))
            ->values()
            ->all();

        return [
            'offenders' => $offenders,
            'range' => $range,
            'total' => $total,
        ];
    }

    public function inspectOffender(string $ip, int $eventLimit = 5): ?array
    {
        $query = SecurityEvent::query()
            ->whereRaw('COALESCE(source_ip, ip_address) = ?', [$ip]);
        $aggregate = (clone $query)
            ->selectRaw("
                COALESCE(source_ip, ip_address) as offender_ip,
                COUNT(*) as hits,
                MIN(COALESCE(occurred_at, created_at)) as first_seen,
                MAX(COALESCE(occurred_at, created_at)) as last_seen,
                SUM(CASE WHEN severity = 'critical' THEN 1 ELSE 0 END) as critical_count,
                SUM(CASE WHEN severity = 'high' THEN 1 ELSE 0 END) as high_count,
                SUM(CASE WHEN status_code IN (401, 403, 404, 429)
                    OR event_type IN ('failed_login','rate_limit_429','waf_probe','forbidden_403','token_anomaly','login.failed')
                    OR action_taken IN ('blocked','rate_limited') THEN 1 ELSE 0 END) as blocked_count,
                SUM(CASE WHEN event_type = 'rate_limit_429' OR status_code = 429 THEN 1 ELSE 0 END) as rate_limited_count
            ")
            ->groupByRaw('COALESCE(source_ip, ip_address)')
            ->first();

        $block = BlockedIp::query()
            ->where('ip_address', $ip)
            ->currentlyActive()
            ->orderByDesc('id')
            ->first();

        if ($aggregate === null && $block === null) {
            return null;
        }

        if ($aggregate === null) {
            $aggregate = (object) [
                'offender_ip' => $ip,
                'hits' => 0,
                'first_seen' => $block?->created_at?->utc()->toIso8601String(),
                'last_seen' => $block?->created_at?->utc()->toIso8601String(),
                'critical_count' => 0,
                'high_count' => 0,
                'blocked_count' => 0,
                'rate_limited_count' => 0,
            ];
        }

        $offender = $this->formatOffenderRow(
            $aggregate,
            fn (): Builder => SecurityEvent::query()->whereRaw('COALESCE(source_ip, ip_address) = ?', [$ip]),
        );

        $offender['recentEvents'] = (clone $query)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(max(1, min(25, $eventLimit)))
            ->get()
            ->map(fn (SecurityEvent $event): array => $this->presenter->present($event))
            ->values()
            ->all();

        return $offender;
    }

    public function webhookAlertSummary(CarbonInterface $start, CarbonInterface $end): array
    {
        $query = $this->applyOccurredBetween(
            SecurityEvent::query()->where('event_type', 'webhook_reject'),
            $start,
            $end,
            true,
        );

        $total = (int) (clone $query)->count();
        $critical = (int) (clone $query)->where('severity', 'critical')->count();
        $elevated = (int) (clone $query)->whereIn('severity', ['high', 'medium'])->count();
        $lastReceived = (clone $query)->max('occurred_at');
        $lastReceived = $lastReceived ?: (clone $query)->max('created_at');

        $channels = [];
        if (config('services.telegram.bot_token')) {
            $channels[] = 'telegram';
        }
        $channels[] = 'webhook';

        return [
            'total' => $total,
            'critical' => $critical,
            'elevated' => $elevated,
            'channels' => $channels,
            'lastReceivedAt' => $lastReceived
                ? CarbonImmutable::parse($lastReceived)->utc()->toIso8601String()
                : null,
        ];
    }

    public function webhookAlertSummaries(int $limit = 10): array
    {
        return SecurityEvent::query()
            ->where('event_type', 'webhook_reject')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(max(1, min(100, $limit)))
            ->get()
            ->map(fn (SecurityEvent $event): array => [
                'id' => $event->id,
                'receivedAt' => ($event->occurred_at ?? $event->created_at)?->utc()->toIso8601String(),
                'severity' => in_array($event->severity, ['critical', 'high'], true) ? 'critical' : 'elevated',
                'title' => $this->presenter->attackType($event->event_type, $event->description),
                'source' => 'webhook',
                'ip' => $event->source_ip ?? $event->ip_address,
            ])
            ->values()
            ->all();
    }

    public function scoreSnapshot(array $counts, int $windowMinutes): array
    {
        $windowSeconds = max(60, $windowMinutes * 60);
        $stats = [
            'total_requests' => (int) ($counts['total_requests'] ?? 0),
            'failed_logins' => (int) ($counts['failed_logins'] ?? 0),
            'rate_limited_429' => (int) ($counts['rate_limited_429'] ?? 0),
            'blocked_probes' => (int) ($counts['blocked_probes'] ?? 0),
            'server_5xx' => (int) ($counts['server_5xx'] ?? 0),
            'token_anomalies' => 0,
            'webhook_rejects' => 0,
            'critical_events' => 0,
            'high_events' => 0,
            'blocked_actions' => (int) ($counts['rate_limited_429'] ?? 0),
            'active_sessions' => (int) ($counts['active_sessions'] ?? 0),
            'db_latency_ms' => 0,
            'db_connections' => 0,
        ];

        $health = $this->computeHealth($stats, null, $windowSeconds);

        return [
            'health_score' => $health['score'],
            'status_label' => $health['label'],
        ];
    }

    /**
     * @param  array<string, mixed>  $stats
     * @param  array<string, mixed>|null  $baseline
     * @return array<string, mixed>
     */
    public function computeHealth(array $stats, ?array $baseline, int $windowSeconds): array
    {
        $seconds = max(60, $windowSeconds);
        $totalRequests = max(0, (int) ($stats['total_requests'] ?? 0));
        $server5xx = max(0, (int) ($stats['server_5xx'] ?? 0));
        $errorRate = $this->rate($server5xx, $totalRequests);

        $failedHourly = ((int) ($stats['failed_logins'] ?? 0)) * 3600 / $seconds;
        $rateHourly = ((int) ($stats['rate_limited_429'] ?? 0)) * 3600 / $seconds;
        $probeHourly = ((int) ($stats['blocked_probes'] ?? 0)) * 3600 / $seconds;
        $attackHourly = $rateHourly + $probeHourly;

        $failedBaselineHourly = $baseline !== null && (int) ($baseline['failed_logins'] ?? 0) > 0
            ? ((int) $baseline['failed_logins']) * 3600 / $seconds
            : 54.0;
        $attackBaselineHourly = $baseline !== null
            && ((int) ($baseline['rate_limited_429'] ?? 0) + (int) ($baseline['blocked_probes'] ?? 0)) > 0
            ? (((int) $baseline['rate_limited_429'] + (int) $baseline['blocked_probes']) * 3600 / $seconds)
            : 245.0;

        // 1. 5xx error rate penalty (0-30)
        if ($errorRate <= 0.5) {
            $errorPenalty = $errorRate > 0 ? 1.0 : 0.0;
        } elseif ($errorRate <= 1) {
            $errorPenalty = 2.0;
        } elseif ($errorRate <= 3) {
            $errorPenalty = 5 + 10 * (($errorRate - 1) / 2);
        } elseif ($errorRate <= 5) {
            $errorPenalty = 15 + 10 * (($errorRate - 3) / 2);
        } else {
            $errorPenalty = 25 + min(5, (($errorRate - 5) / 5) * 5);
        }

        // 2. Failed-login velocity vs. baseline (0-25)
        if ($failedHourly <= 0) {
            $failedPenalty = 0.0;
        } elseif ($failedHourly <= 50) {
            $failedPenalty = min(5, ($failedHourly / 50) * 5);
        } elseif ($failedHourly <= 150) {
            $failedPenalty = 10 + 10 * (($failedHourly - 50) / 100);
        } else {
            $failedPenalty = 20 + min(5, (($failedHourly - 150) / 150) * 5);
        }
        if ($failedHourly > $failedBaselineHourly * 2 && $failedBaselineHourly > 0) {
            $failedPenalty = min(25, $failedPenalty + min(5, 5 * (($failedHourly / ($failedBaselineHourly * 2)) - 1)));
        }

        // 3. 429/WAF attack blocks pressure (0-25)
        if ($attackHourly <= 0) {
            $attackPenalty = 0.0;
        } elseif ($attackHourly <= 300) {
            $attackPenalty = min(8, ($attackHourly / 300) * 8);
        } elseif ($attackHourly <= 800) {
            $attackPenalty = 8 + 10 * (($attackHourly - 300) / 500);
        } else {
            $attackPenalty = 18 + min(7, (($attackHourly - 800) / 800) * 7);
        }
        $attackEvents = (int) ($stats['rate_limited_429'] ?? 0)
            + (int) ($stats['blocked_probes'] ?? 0)
            + (int) ($stats['failed_logins'] ?? 0)
            + (int) ($stats['token_anomalies'] ?? 0)
            + (int) ($stats['webhook_rejects'] ?? 0);
        $attackShare = $totalRequests > 0 ? ($attackEvents / $totalRequests) * 100 : 0;
        if ($attackShare > 5) {
            $attackPenalty = min(25, $attackPenalty + min(7, (($attackShare - 5) / 10) * 7));
        }
        if ($attackBaselineHourly > 0 && $attackHourly > $attackBaselineHourly * 2) {
            $attackPenalty = min(25, $attackPenalty + min(5, 5 * (($attackHourly / ($attackBaselineHourly * 2)) - 1)));
        }

        // 4. Session and database pressure (0-20)
        $activeSessions = max(0, (int) ($stats['active_sessions'] ?? 0));
        $sessionBaseline = $baseline !== null && (int) ($baseline['active_sessions'] ?? 0) > 0
            ? (int) $baseline['active_sessions']
            : 25;
        $sessionPenalty = $activeSessions > $sessionBaseline
            ? min(10, (($activeSessions - $sessionBaseline) / max($sessionBaseline, 1)) * 10)
            : 0.0;

        $dbLatency = max(0.0, (float) ($stats['db_latency_ms'] ?? 0));
        $latencyPenalty = $dbLatency > 50
            ? min(6, (($dbLatency - 50) / 150) * 6)
            : 0.0;

        $dbConnections = max(0, (int) ($stats['db_connections'] ?? 0));
        $connectionPenalty = $dbConnections > 20
            ? min(4, (($dbConnections - 20) / 50) * 4)
            : 0.0;

        $pressurePenalty = min(20, $sessionPenalty + $latencyPenalty + $connectionPenalty);

        $totalPenalty = min(100, $errorPenalty + $failedPenalty + $attackPenalty + $pressurePenalty);
        $score = (int) round(max(0, min(100, 100 - $totalPenalty)));

        if ($score >= 85) {
            $label = 'Healthy';
        } elseif ($score >= 60) {
            $label = 'Elevated';
        } else {
            $attackPenaltyTotal = $failedPenalty + $attackPenalty;
            $degradedPenaltyTotal = $errorPenalty + $pressurePenalty;
            $label = ($attackPenaltyTotal >= $degradedPenaltyTotal && $attackPenaltyTotal >= 12)
                || ($errorRate < 3 && $attackHourly > 800)
                ? 'Under Attack'
                : 'Degraded';
        }

        $statusKey = match ($label) {
            'Healthy' => 'healthy',
            'Elevated' => 'elevated',
            'Under Attack' => 'under_attack',
            default => 'degraded',
        };
        $frontendStatus = match ($label) {
            'Healthy' => 'healthy',
            'Elevated' => 'elevated',
            default => 'critical',
        };

        return [
            'health_score' => $score,
            'score' => $score,
            'label' => $label,
            'status_label' => $label,
            'status' => $statusKey,
            'frontend_status' => $frontendStatus,
            'components' => [
                '5xx_rate_pct' => round($errorRate, 2),
                'failed_login_velocity_per_hour' => round($failedHourly, 2),
                'failed_login_baseline_per_hour' => round($failedBaselineHourly, 2),
                'attack_velocity_per_hour' => round($attackHourly, 2),
                'active_sessions' => $activeSessions,
                'db_latency_ms' => round($dbLatency, 2),
                'penalties' => [
                    '5xx_rate' => round($errorPenalty, 2),
                    'failed_login_velocity' => round($failedPenalty, 2),
                    'attack_pressure' => round($attackPenalty, 2),
                    'session_db_pressure' => round($pressurePenalty, 2),
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildStats(
        CarbonInterface $start,
        CarbonInterface $end,
        bool $includePressure,
        bool $includeEnd = true,
    ): array {
        $row = $this->applyOccurredBetween(SecurityEvent::query(), $start, $end, $includeEnd)
            ->selectRaw("
                COUNT(*) as total_events,
                SUM(CASE WHEN event_type IN ('failed_login','login.failed','login.repeated_failures') THEN 1 ELSE 0 END) as failed_logins,
                SUM(CASE WHEN event_type = 'rate_limit_429' OR status_code = 429 THEN 1 ELSE 0 END) as rate_limited_429,
                SUM(CASE WHEN event_type IN ('waf_probe','forbidden_403') THEN 1 ELSE 0 END) as blocked_probes,
                SUM(CASE WHEN event_type = 'server_5xx' OR status_code >= 500 THEN 1 ELSE 0 END) as server_5xx,
                SUM(CASE WHEN event_type = 'token_anomaly' THEN 1 ELSE 0 END) as token_anomalies,
                SUM(CASE WHEN event_type = 'webhook_reject' THEN 1 ELSE 0 END) as webhook_rejects,
                SUM(CASE WHEN severity = 'critical' THEN 1 ELSE 0 END) as critical_events,
                SUM(CASE WHEN severity = 'high' THEN 1 ELSE 0 END) as high_events,
                SUM(CASE WHEN action_taken IN ('blocked','rate_limited') THEN 1 ELSE 0 END) as blocked_actions
            ")
            ->first();

        $failed = (int) ($row->failed_logins ?? 0);
        $rateLimited = (int) ($row->rate_limited_429 ?? 0);
        $blockedProbes = (int) ($row->blocked_probes ?? 0);
        $server5xx = (int) ($row->server_5xx ?? 0);
        $tokenAnomalies = (int) ($row->token_anomalies ?? 0);
        $webhookRejects = (int) ($row->webhook_rejects ?? 0);
        $eventTotal = (int) ($row->total_events ?? 0);

        $trafficTotal = 0;
        try {
            $trafficTotal = $this->traffic->totalBetween($start, $end);
        } catch (\Throwable) {
            $trafficTotal = 0;
        }

        $totalRequests = max($trafficTotal, $eventTotal, $failed + $rateLimited + $blockedProbes + $server5xx);
        $activeSessions = 0;
        if ($includePressure) {
            try {
                $activeSessions = PersonalAccessToken::query()
                    ->where('tokenable_type', (new User())->getMorphClass())
                    ->where(function ($query): void {
                        $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
                    })
                    ->count();
            } catch (\Throwable) {
                $activeSessions = 0;
            }
        }

        $dbLatencyMs = 0.0;
        $dbConnections = 0;
        if ($includePressure) {
            $dbLatencyMs = $this->databaseLatencyMs();
            $dbConnections = $this->databaseConnections();
        }

        return [
            'total_events' => $eventTotal,
            'failed_logins' => $failed,
            'rate_limited_429' => $rateLimited,
            'blocked_probes' => $blockedProbes,
            'server_5xx' => $server5xx,
            'token_anomalies' => $tokenAnomalies,
            'webhook_rejects' => $webhookRejects,
            'critical_events' => (int) ($row->critical_events ?? 0),
            'high_events' => (int) ($row->high_events ?? 0),
            'blocked_actions' => (int) ($row->blocked_actions ?? 0),
            'total_requests' => $totalRequests,
            'active_sessions' => $activeSessions,
            'db_latency_ms' => $dbLatencyMs,
            'db_connections' => $dbConnections,
        ];
    }

    private function formatOffenderRow(object $row, callable $eventQuery): array
    {
        $ip = (string) $row->offender_ip;
        $hits = (int) $row->hits;
        $blockedCount = (int) $row->blocked_count;
        $rateLimitedCount = (int) $row->rate_limited_count;
        $criticalCount = (int) $row->critical_count;
        $highCount = (int) $row->high_count;

        $latestEvent = $eventQuery()
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first();

        $topEndpointRow = $eventQuery()
            ->whereNotNull('target_path')
            ->where('target_path', '<>', '')
            ->select('target_path')
            ->selectRaw('COUNT(*) as aggregate')
            ->groupBy('target_path')
            ->orderByRaw('COUNT(*) DESC')
            ->first();
        $topEndpoint = $topEndpointRow?->target_path;

        $attackTypes = $eventQuery()
            ->whereNotNull('event_type')
            ->select('event_type')
            ->distinct()
            ->pluck('event_type')
            ->map(fn (?string $type): string => $this->presenter->attackType($type))
            ->unique()
            ->values()
            ->all();

        $block = BlockedIp::query()
            ->where('ip_address', $ip)
            ->currentlyActive()
            ->orderByDesc('id')
            ->first();

        if ($block !== null) {
            $status = 'blocked';
        } elseif ($rateLimitedCount > 0 && $rateLimitedCount >= max(1, (int) ceil($hits * 0.5))) {
            $status = 'rate-limited';
        } elseif ($hits >= 3 || $criticalCount > 0 || $highCount > 0) {
            $status = 'watchlist';
        } else {
            $status = 'monitoring';
        }

        $countryCode = $latestEvent?->country_code;
        $metadata = is_array($latestEvent?->metadata) ? $latestEvent->metadata : [];
        $reputationScore = (int) min(100, round(
            (($blockedCount / max($hits, 1)) * 50)
            + (min(30, $hits * 2))
            + (min(20, ($criticalCount * 10) + ($highCount * 4)))
        ));

        $firstSeen = $row->first_seen
            ? CarbonImmutable::parse($row->first_seen)->utc()->toIso8601String()
            : null;
        $lastSeen = $row->last_seen
            ? CarbonImmutable::parse($row->last_seen)->utc()->toIso8601String()
            : null;

        $notes = "{$hits} security event(s) observed from {$ip} targeting " . ($topEndpoint ?: 'unknown endpoints') . '.';
        if ($block !== null) {
            $notes .= $block->expires_at
                ? ' Temporarily blocked until ' . $block->expires_at->utc()->toIso8601String() . '.'
                : ' Permanently blocked.';
        }

        return [
            'ip' => $ip,
            'hits' => $hits,
            'status' => $status,
            'country' => $this->presenter->countryName($countryCode) ?? $countryCode,
            'countryCode' => $countryCode,
            'asn' => isset($metadata['asn']) && is_string($metadata['asn']) ? $metadata['asn'] : null,
            'firstSeen' => $firstSeen,
            'lastSeen' => $lastSeen,
            'blockedCount' => $blockedCount,
            'topEndpoint' => $topEndpoint ?: null,
            'attackTypes' => $attackTypes,
            'userAgent' => $latestEvent?->user_agent,
            'reputationScore' => $reputationScore,
            'notes' => $notes,
            'blocked' => $block !== null,
            'is_blocked' => $block !== null,
            'blockedUntil' => $block?->expires_at?->utc()->toIso8601String(),
            'blockReason' => $block?->reason,
        ];
    }

    private function applyOccurredBetween(
        Builder $query,
        CarbonInterface $start,
        CarbonInterface $end,
        bool $includeEnd,
    ): Builder {
        return $query->where(function (Builder $builder) use ($start, $end, $includeEnd): void {
            $builder->where(function (Builder $inner) use ($start, $end, $includeEnd): void {
                $inner->whereNotNull('occurred_at')
                    ->where('occurred_at', '>=', $start);
                $includeEnd
                    ? $inner->where('occurred_at', '<=', $end)
                    : $inner->where('occurred_at', '<', $end);
            })->orWhere(function (Builder $inner) use ($start, $end, $includeEnd): void {
                $inner->whereNull('occurred_at')
                    ->where('created_at', '>=', $start);
                $includeEnd
                    ? $inner->where('created_at', '<=', $end)
                    : $inner->where('created_at', '<', $end);
            });
        });
    }

    private function rate(int $numerator, int $denominator): float
    {
        if ($denominator <= 0 || $numerator <= 0) {
            return 0.0;
        }

        return min(100.0, ($numerator / $denominator) * 100);
    }

    private function firewallEfficacy(array $stats): float
    {
        $attackBlocks = (int) ($stats['rate_limited_429'] ?? 0)
            + (int) ($stats['blocked_probes'] ?? 0);

        if ($attackBlocks <= 0) {
            return 100.0;
        }

        $defended = (int) ($stats['blocked_actions'] ?? 0)
            + (int) ($stats['rate_limited_429'] ?? 0);

        return round(min(100.0, ($defended / $attackBlocks) * 100), 1);
    }

    private function delta(float|int $current, float|int $previous, string $betterWhen): array
    {
        $delta = round((float) $current - (float) $previous, 2);
        $direction = $delta > 0 ? 'up' : ($delta < 0 ? 'down' : 'flat');
        $tone = $direction === 'flat'
            ? 'neutral'
            : (($direction === 'up') === ($betterWhen === 'higher') ? 'good' : 'bad');

        return [
            'value' => $current,
            'baseline' => $previous,
            'delta' => $delta,
            'delta_percent' => (float) $previous !== 0.0
                ? round(($delta / abs((float) $previous)) * 100, 2)
                : null,
            'direction' => $direction,
            'tone' => $tone,
        ];
    }

    private function databaseLatencyMs(): float
    {
        try {
            $start = microtime(true);
            DB::select('select 1');

            return round((microtime(true) - $start) * 1000, 2);
        } catch (\Throwable) {
            return 999.0;
        }
    }

    private function databaseConnections(): int
    {
        try {
            if (DB::connection()->getDriverName() !== 'pgsql') {
                return 0;
            }

            $row = DB::selectOne('select count(*) as aggregate from pg_stat_activity where datname = current_database()');

            return (int) ($row->aggregate ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }
}
