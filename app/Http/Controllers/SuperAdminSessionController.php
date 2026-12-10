<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class SuperAdminSessionController extends Controller
{
    public function index(): JsonResponse
    {
        $tokens = PersonalAccessToken::query()
            ->where('tokenable_type', (new User())->getMorphClass())
            ->with('tokenable:id,name,email')
            ->orderByDesc('created_at')
            ->get([
                'id',
                'tokenable_type',
                'tokenable_id',
                'name',
                'abilities',
                'last_used_at',
                'expires_at',
                'created_at',
            ]);

        return response()->json([
            'data' => $tokens->map(fn (PersonalAccessToken $token) => [
                'id' => $token->id,
                'user_id' => $token->tokenable_id,
                'user_name' => $token->tokenable?->name,
                'user_email' => $token->tokenable?->email,
                'name' => $token->name,
                'abilities' => $token->abilities,
                'ip_address' => $token->ip_address,
                'user_agent' => $token->user_agent,
                'device_type' => $token->device_type,
                'browser' => $token->browser,
                'operating_system' => $token->operating_system,
                'last_used_at' => $token->last_used_at?->utc()->toIso8601String(),
                'expires_at' => $token->expires_at?->utc()->toIso8601String(),
                'created_at' => $token->created_at?->utc()->toIso8601String(),
            ]),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $token = PersonalAccessToken::query()
            ->where('tokenable_type', (new User())->getMorphClass())
            ->find($id);

        if (!$token) {
            return response()->json(['message' => 'Session not found.'], 404);
        }

        DB::transaction(function () use ($request, $token): void {
            AuditLogger::log(
                'session.revoked',
                $request,
                "Revoked Sanctum session {$token->name}.",
                $token,
                ['tokenable_id' => $token->tokenable_id],
            );
            $token->delete();
        });

        return response()->json(['message' => 'Session revoked.']);
    }
}
