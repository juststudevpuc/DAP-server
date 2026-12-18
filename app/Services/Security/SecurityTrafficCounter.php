<?php

namespace App\Services\Security;

use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class SecurityTrafficCounter
{
    private const TTL_SECONDS = 691200; // 8 days (covers the 7d dashboard range)

    public function record(Request $request, Response $response): void
    {
        $timestamp = now()->getTimestamp();

        foreach ([['minute', 60], ['hour', 3600], ['day', 86400]] as [$scope, $size]) {
            $bucket = intdiv($timestamp, $size) * $size;
            $key = $this->key($scope, $bucket);

            Cache::add($key, 0, self::TTL_SECONDS);
            Cache::increment($key);
        }
    }

    public function totalBetween(CarbonInterface $start, CarbonInterface $end): int
    {
        $startTs = $start->getTimestamp();
        $endTs = $end->getTimestamp();

        if ($endTs <= $startTs) {
            return 0;
        }

        $duration = $endTs - $startTs;

        if ($duration <= 7200) {
            return $this->sumBuckets('minute', 60, $startTs, $endTs);
        }

        if ($duration <= 172800) {
            return $this->sumBuckets('hour', 3600, $startTs, $endTs);
        }

        return $this->sumBuckets('day', 86400, $startTs, $endTs);
    }

    public function bucketTotal(int $bucketStart, int $stepSeconds): int
    {
        if ($stepSeconds >= 86400) {
            return $this->get($this->key('day', intdiv($bucketStart, 86400) * 86400));
        }

        if ($stepSeconds >= 3600) {
            return $this->get($this->key('hour', intdiv($bucketStart, 3600) * 3600));
        }

        $total = 0;
        for ($ts = intdiv($bucketStart, 60) * 60; $ts < $bucketStart + $stepSeconds; $ts += 60) {
            $total += $this->get($this->key('minute', $ts));
        }

        return $total;
    }

    private function sumBuckets(string $scope, int $size, int $startTs, int $endTs): int
    {
        $firstBucket = intdiv($startTs, $size) * $size;
        $lastBucket = intdiv(max($startTs, $endTs - 1), $size) * $size;
        $total = 0;

        for ($ts = $firstBucket; $ts <= $lastBucket; $ts += $size) {
            $total += $this->get($this->key($scope, $ts));
        }

        return $total;
    }

    private function get(string $key): int
    {
        try {
            return max(0, (int) Cache::get($key, 0));
        } catch (\Throwable) {
            return 0;
        }
    }

    private function key(string $scope, int $bucket): string
    {
        return "security:traffic:v1:{$scope}:{$bucket}";
    }
}
