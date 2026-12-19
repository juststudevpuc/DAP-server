<?php

namespace App\Http\Middleware;

use App\Services\AuditLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSecurityDashboardWriteAccess
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $allowedRoles = ['admin', 'super_admin', 'security_admin'];

        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (!in_array($user->role ?? null, $allowedRoles, true)) {
            $targetIp = $this->resolveTargetIp($request);

            AuditLogger::log(
                'security.write_denied',
                $request,
                "Denied {$request->method()} {$request->path()} for non-admin user attempting security write action.",
                null,
                [
                    'user_id' => $user->getAuthIdentifier(),
                    'role' => $user->role ?? null,
                    'method' => $request->method(),
                    'path' => '/' . ltrim($request->path(), '/'),
                    'target_ip' => $targetIp,
                    'status' => 403,
                ],
            );

            return response()->json([
                'message' => 'Admin access required',
            ], 403);
        }

        return $next($request);
    }

    private function resolveTargetIp(Request $request): ?string
    {
        $routeIp = $request->route('ip');
        if (is_string($routeIp) && trim($routeIp) !== '') {
            return trim($routeIp);
        }

        $bodyIp = $request->input('ip_address', $request->input('ip'));
        if (is_string($bodyIp) && trim($bodyIp) !== '') {
            return trim($bodyIp);
        }

        return null;
    }
}
