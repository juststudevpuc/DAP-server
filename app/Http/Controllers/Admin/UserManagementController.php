<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash; // 👈 Don't forget to import Hash

class UserManagementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $currentUser = $request->user();

        $query = User::select('id', 'name', 'email', 'role', 'created_at', 'telegram_chat_id');

        if ($currentUser->role === 'admin') {
            $query->where('role', '!=', 'super_admin');
        }

        $users = $query->orderBy('name')->get();

        return response()->json([
            'success' => true,
            'data' => $users
        ]);
    }

    public function updateRole(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'role' => 'required|string|in:user,admin,super_admin',
        ]);

        if ((string) $request->user()->id === (string) $id) {
            return response()->json(['message' => 'You cannot change your own role.'], 422);
        }

        $outcome = DB::transaction(function () use ($request, $id, $validated): array {
            $superAdmins = User::query()->where('role', 'super_admin')->lockForUpdate()->get(['id']);
            $user = User::query()->lockForUpdate()->findOrFail($id);
            $newRole = $validated['role'];

            if ($user->role === 'super_admin' && $newRole !== 'super_admin' && $superAdmins->count() <= 1) {
                return ['error' => 'Cannot demote the last super admin.'];
            }

            $oldRole = $user->role;
            $user->role = $newRole;
            $user->saveOrFail();
            AuditLogger::log(
                'user.role_changed',
                $request,
                "Changed {$user->name}'s role from {$oldRole} to {$newRole}.",
                $user,
                ['old_role' => $oldRole, 'new_role' => $newRole],
            );

            return ['user' => $user->refresh()];
        });

        if (isset($outcome['error'])) {
            return response()->json(['message' => $outcome['error']], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Role updated successfully.',
            'user'    => $outcome['user']
        ]);
    }

    public function destroy(Request $request, User $user)
    {
        if ($request->user()->id === $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot delete your own super admin account.'
            ], 403);
        }

        $result = DB::transaction(function () use ($request, $user): bool {
            $superAdmins = User::query()->where('role', 'super_admin')->lockForUpdate()->get(['id']);
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($lockedUser->role === 'super_admin' && $superAdmins->count() <= 1) {
                return false;
            }

            AuditLogger::log(
                'user.deleted',
                $request,
                "Deleted user {$lockedUser->name}.",
                $lockedUser,
                [
                    'email' => $lockedUser->email,
                    'role' => $lockedUser->role,
                    'revoked_sessions' => $lockedUser->tokens()->count(),
                ],
            );
            $lockedUser->tokens()->delete();
            $lockedUser->delete();

            return true;
        });

        if (!$result) {
            return response()->json(['message' => 'Cannot delete the last super admin.'], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'User deleted successfully.'
        ]);
    }

    // --- NEW METHOD: Admin Password Reset ---
    public function adminResetPassword(Request $request, User $user): JsonResponse
    {
        // Optional security guard: Ensure requester is super_admin or admin
        if (!in_array($request->user()->role, ['super_admin', 'admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized action.'
            ], 403);
        }

        $validated = $request->validate([
            'password' => 'required|string|min:8|confirmed',
        ]);

        DB::transaction(function () use ($request, $user, $validated): void {
            $user->update([
                'password' => Hash::make($validated['password']),
            ]);
            $revokedSessions = $user->tokens()->delete();
            AuditLogger::log(
                'user.password_reset',
                $request,
                "Reset password for {$user->name}.",
                $user,
                ['revoked_sessions' => $revokedSessions],
            );
        });

        return response()->json([
            'success' => true,
            'message' => "Password successfully reset for {$user->name}.",
        ]);
    }
    public function toggleUserTelegram(Request $request, $id)
    {
        $validated = $request->validate([
            'telegram_notifications_enabled' => 'required|boolean',
        ]);

        $user = User::findOrFail($id);
        $user->telegram_notifications_enabled = $validated['telegram_notifications_enabled'];
        DB::transaction(function () use ($request, $user): void {
            $user->saveOrFail();
            AuditLogger::log(
                'user.telegram_notifications_changed',
                $request,
                "Updated Telegram notification preference for {$user->name}.",
                $user,
                ['telegram_notifications_enabled' => (bool) $user->telegram_notifications_enabled],
            );
        });

        return response()->json([
            'success' => true,
            'message' => "Telegram notifications updated for {$user->name}.",
            'user' => $user
        ]);
    }

    public function clearTelegram(Request $request, $id): JsonResponse
    {
        $user = User::find($id);

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'User not found.',
            ], 404);
        }

        DB::transaction(function () use ($request, $user): void {
            $user->telegram_chat_id = null;
            $user->telegram_verify_token = null;
            $user->saveOrFail();
            AuditLogger::log(
                'user.telegram_cleared',
                $request,
                "Cleared Telegram account for {$user->name}.",
                $user,
            );
        });
        $user->refresh();

        return response()->json([
            'success' => true,
            'message' => "Telegram account cleared for {$user->name}.",
            'user' => $user,
        ]);
    }
}
