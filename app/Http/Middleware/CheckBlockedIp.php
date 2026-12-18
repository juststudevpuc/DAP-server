<?php

namespace App\Http\Middleware;

use App\Services\Security\SecurityBlockService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckBlockedIp
{
    public function __construct(private readonly SecurityBlockService $blocks) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $ip = $request->ip();
        if ($ip === null || $ip === '') {
            return $next($request);
        }

        $block = $this->blocks->findActive($ip);
        if ($block !== null) {
            $payload = [
                'message' => 'Access denied. Your IP address has been blocked.',
            ];
            if ($block->expires_at !== null) {
                $payload['expires_at'] = $block->expires_at->utc()->toIso8601String();
            }

            return response()->json($payload, 403);
        }

        return $next($request);
    }
}
