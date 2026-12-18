<?php

namespace App\Http\Middleware;

use App\Services\Security\SecurityTelemetryService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class RecordSecurityTelemetry
{
    public function __construct(private readonly SecurityTelemetryService $telemetry) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->telemetry->record($request, response()->json([
                'message' => 'Server Error',
            ], 500));

            throw $exception;
        }

        $this->telemetry->record($request, $response);

        return $response;
    }
}
