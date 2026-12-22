<?php

namespace App\Services\Security;

use App\Models\BlockedIp;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SecurityBlockService
{
    public static function cacheKey(string $ip): string
    {
        return 'security:blocked_ip:v1:' . hash('sha256', strtolower(trim($ip)));
    }

    public function findActive(string $ip): ?BlockedIp
    {
        $cached = $this->readCache($ip);

        if (is_array($cached)) {
            if (empty($cached['blocked'])) {
                return null;
            }

            if (!empty($cached['expires_at']) && Carbon::parse($cached['expires_at'])->isPast()) {
                $this->invalidate($ip);
            } else {
                return new BlockedIp([
                    'ip_address' => $ip,
                    'reason' => $cached['reason'] ?? null,
                    'expires_at' => $cached['expires_at'] ?? null,
                    'is_active' => true,
                ]);
            }
        }

        try {
            $block = BlockedIp::query()
                ->where('ip_address', $ip)
                ->currentlyActive()
                ->orderByDesc('id')
                ->first();

            if ($block) {
                $this->cacheBlock($block);

                return $block;
            }

            $this->cacheUnblocked($ip);
        } catch (\Throwable $exception) {
            // Avoid turning a transient database outage into a global block
            // or a fatal error on the IP middleware path.
            Log::warning('Unable to check blocked IP status.', [
                'ip' => $ip,
                'exception' => $exception::class,
            ]);
        }

        return null;
    }

    public function cacheBlock(BlockedIp $block): void
    {
        $ttl = 300;
        if ($block->expires_at !== null) {
            $ttl = max(1, min(300, (int) now()->diffInSeconds($block->expires_at, false)));
        }

        try {
            Cache::put(self::cacheKey($block->ip_address), [
                'blocked' => true,
                'reason' => $block->reason,
                'expires_at' => $block->expires_at?->utc()->toIso8601String(),
            ], $ttl);
        } catch (\Throwable) {
            // Cache is an optimization; the database remains authoritative.
        }
    }

    public function cacheUnblocked(string $ip): void
    {
        try {
            Cache::put(self::cacheKey($ip), ['blocked' => false], 30);
        } catch (\Throwable) {
            // Ignore cache failures.
        }
    }

    public function invalidate(string $ip): void
    {
        try {
            Cache::forget(self::cacheKey($ip));
        } catch (\Throwable) {
            // Ignore cache failures.
        }
    }

    private function readCache(string $ip): mixed
    {
        try {
            return Cache::get(self::cacheKey($ip));
        } catch (\Throwable) {
            return null;
        }
    }
}
