<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSecurityDashboardReadAccess
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $allowedRoles = ['user', 'admin', 'super_admin', 'security_admin'];

        if (!$user || !in_array($user->role ?? null, $allowedRoles, true)) {
            return response()->json([
                'message' => 'Unauthorized. Security dashboard access required.',
            ], 403);
        }

        return $next($request);
    }
}
