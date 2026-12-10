<?php

namespace App\Http\Controllers;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class SuperAdminHealthController extends Controller
{
    public function show(): JsonResponse
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return response()->json(['message' => 'Database health metrics require PostgreSQL.'], 503);
        }

        $startedAt = hrtime(true);
        DB::select('SELECT 1');
        $latencyMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);

        try {
            $used = (int) DB::scalar(
                'SELECT COUNT(*) FROM pg_stat_activity WHERE datname = current_database()'
            );
            $max = (int) DB::scalar('SHOW max_connections');
        } catch (QueryException $exception) {
            report($exception);

            return response()->json(['message' => 'Unable to read database connection metrics.'], 503);
        }

        $totalBytes = disk_total_space(storage_path());
        $freeBytes = disk_free_space(storage_path());
        if ($totalBytes === false || $freeBytes === false) {
            return response()->json(['message' => 'Unable to read storage capacity metrics.'], 503);
        }

        $bytesPerGb = 1_000_000_000;

        return response()->json([
            'db_latency_ms' => $latencyMs,
            'db_pool' => [
                'used' => $used,
                'max' => $max,
            ],
            'php_memory_mb' => round(memory_get_usage(true) / 1_048_576, 2),
            'storage' => [
                'used_gb' => round(($totalBytes - $freeBytes) / $bytesPerGb, 2),
                'total_gb' => round($totalBytes / $bytesPerGb, 2),
            ],
        ]);
    }
}
