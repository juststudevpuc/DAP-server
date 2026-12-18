<?php

namespace App\Console\Commands;

use App\Models\SecurityEvent;
use App\Models\SecurityMetricSnapshot;
use App\Models\User;
use App\Services\SecurityHealthService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class PruneSecurityEvents extends Command
{
    protected $signature = 'security:prune-events
        {--days=90 : Number of days of raw security events to retain}
        {--window=60 : Aggregation window in minutes}
        {--chunk=1000 : Number of security events read per chunk}';

    protected $description = 'Aggregate old security events into metric snapshots and prune raw events';

    public function handle(SecurityHealthService $health): int
    {
        $days = max(1, (int) $this->option('days'));
        $windowMinutes = max(1, (int) $this->option('window'));
        $chunkSize = max(100, (int) $this->option('chunk'));
        $windowSeconds = $windowMinutes * 60;
        $cutoff = CarbonImmutable::now()->utc()->subDays($days)->startOfHour();

        $oldQuery = $this->oldEventsQuery($cutoff);
        $oldCount = (int) (clone $oldQuery)->count();

        if ($oldCount === 0) {
            $this->info('No security events older than the retention window were found.');

            return self::SUCCESS;
        }

        $buckets = [];

        $oldQuery
            ->select([
                'id',
                'event_type',
                'severity',
                'status_code',
                'occurred_at',
                'created_at',
            ])
            ->orderBy('id')
            ->chunkById($chunkSize, function ($events) use (&$buckets, $windowSeconds): void {
                foreach ($events as $event) {
                    $timestamp = $event->occurred_at ?? $event->created_at;
                    if ($timestamp === null) {
                        continue;
                    }

                    $ts = CarbonImmutable::parse($timestamp)->utc()->getTimestamp();
                    $bucketStart = intdiv($ts, $windowSeconds) * $windowSeconds;

                    if (!isset($buckets[$bucketStart])) {
                        $buckets[$bucketStart] = [
                            'total_requests' => 0,
                            'failed_logins' => 0,
                            'rate_limited_429' => 0,
                            'blocked_probes' => 0,
                            'server_5xx' => 0,
                        ];
                    }

                    $buckets[$bucketStart]['total_requests']++;

                    $type = (string) $event->event_type;
                    $status = $event->status_code === null ? null : (int) $event->status_code;

                    if (in_array($type, ['failed_login', 'login.failed', 'login.repeated_failures'], true)) {
                        $buckets[$bucketStart]['failed_logins']++;
                    }
                    if ($type === 'rate_limit_429' || $status === 429) {
                        $buckets[$bucketStart]['rate_limited_429']++;
                    }
                    if (in_array($type, ['waf_probe', 'forbidden_403'], true)) {
                        $buckets[$bucketStart]['blocked_probes']++;
                    }
                    if ($type === 'server_5xx' || ($status !== null && $status >= 500)) {
                        $buckets[$bucketStart]['server_5xx']++;
                    }
                }
            });

        ksort($buckets);

        foreach ($buckets as $bucketStart => $counts) {
            $windowStart = CarbonImmutable::createFromTimestampUTC($bucketStart);
            $windowEnd = $windowStart->addSeconds($windowSeconds);
            $activeSessions = $this->sessionsDuring($windowStart, $windowEnd);

            $counts['active_sessions'] = $activeSessions;
            $score = $health->scoreSnapshot($counts, $windowMinutes);

            SecurityMetricSnapshot::query()->updateOrCreate(
                [
                    'window_start' => $windowStart,
                    'window_minutes' => $windowMinutes,
                ],
                [
                    'total_requests' => $counts['total_requests'],
                    'failed_logins' => $counts['failed_logins'],
                    'rate_limited_429' => $counts['rate_limited_429'],
                    'blocked_probes' => $counts['blocked_probes'],
                    'server_5xx' => $counts['server_5xx'],
                    'active_sessions' => $activeSessions,
                    'health_score' => $score['health_score'],
                    'status_label' => $score['status_label'],
                ],
            );
        }

        // Mark expired active blocks inactive during the same maintenance run.
        try {
            \App\Models\BlockedIp::query()
                ->where('is_active', true)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', now())
                ->update(['is_active' => false]);
        } catch (\Throwable) {
            // Block cleanup is best-effort and must not interrupt pruning.
        }

        $deleted = 0;
        $oldQuery
            ->select('id')
            ->orderBy('id')
            ->chunkById($chunkSize, function ($events) use (&$deleted): void {
                $ids = $events->pluck('id')->all();
                if ($ids === []) {
                    return;
                }
                $deleted += SecurityEvent::query()->whereIn('id', $ids)->delete();
            });

        $this->info("Aggregated {$oldCount} old security event(s) into " . count($buckets) . " snapshot(s) and pruned {$deleted} event(s).");

        return self::SUCCESS;
    }

    private function oldEventsQuery(CarbonImmutable $cutoff)
    {
        return SecurityEvent::query()->where(function ($builder) use ($cutoff): void {
            $builder->where(function ($inner) use ($cutoff): void {
                $inner->whereNotNull('occurred_at')->where('occurred_at', '<', $cutoff);
            })->orWhere(function ($inner) use ($cutoff): void {
                $inner->whereNull('occurred_at')->where('created_at', '<', $cutoff);
            });
        });
    }

    private function sessionsDuring(CarbonImmutable $start, CarbonImmutable $end): int
    {
        try {
            return PersonalAccessToken::query()
                ->where('tokenable_type', (new User())->getMorphClass())
                ->where('created_at', '<=', $end)
                ->where(function ($builder) use ($start): void {
                    $builder->where('last_used_at', '>=', $start)
                        ->orWhere(function ($inner) use ($start): void {
                            $inner->whereNull('last_used_at')->where('created_at', '>=', $start);
                        });
                })
                ->count();
        } catch (\Throwable) {
            return 0;
        }
    }
}
