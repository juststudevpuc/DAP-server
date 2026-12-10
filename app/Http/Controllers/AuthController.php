<?php

namespace App\Http\Controllers;

use App\Models\SecurityEvent;
use App\Models\User;
use App\Services\ClientDevice;
use App\Services\AuditLogger;
use App\Services\SecurityAlertDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function register(Request $request, SecurityAlertDispatcher $alerts)
    {
        $email = $request->input('email');
        if (is_string($email)) {
            $request->merge(['email' => mb_strtolower(trim($email))]);
        }
        $validatedData = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8|confirmed',
        ]);

        [$user, $plainTextToken, $event] = DB::transaction(function () use ($validatedData, $request): array {
            $user = User::create([
                'name' => $validatedData['name'],
                'email' => mb_strtolower($validatedData['email']),
                'password' => Hash::make($validatedData['password']),
            ]);
            $device = ClientDevice::fromRequest($request);
            $token = $user->createToken('react-app');
            $token->accessToken->forceFill($device)->saveOrFail();
            $event = SecurityEvent::create([
                'user_id' => $user->id,
                'event_type' => 'registration.created',
                'severity' => 'info',
                'email' => $user->email,
                ...$device,
                'description' => 'A new workspace account was registered.',
            ]);
            AuditLogger::log(
                'user.registered',
                $request,
                "Registered new user {$user->name}.",
                $user,
                ['email' => $user->email],
            );

            return [$user, $token->plainTextToken, $event];
        });
        $alerts->send($event);

        return response()->json([
            'user' => $user,
            'token' => $plainTextToken,
            'message' => 'Registration successful'
        ], 201);
    }

    public function login(Request $request, SecurityAlertDispatcher $alerts)
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        $email = mb_strtolower(trim($validated['email']));
        $rateLimitKey = 'login:account:' . hash_hmac('sha256', $email, (string) config('app.key'));
        $ipRateLimitKey = 'login:ip:' . hash_hmac(
            'sha256',
            $request->ip() ?? 'unknown',
            (string) config('app.key'),
        );
        if (RateLimiter::tooManyAttempts($rateLimitKey, 5)
            || RateLimiter::tooManyAttempts($ipRateLimitKey, 10)) {
            $retryAfter = max(
                RateLimiter::availableIn($rateLimitKey),
                RateLimiter::availableIn($ipRateLimitKey),
            );
            return response()->json([
                'message' => 'Too many login attempts. Please try again later.',
                'retry_after' => $retryAfter,
            ], 429)->header('Retry-After', (string) $retryAfter);
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        $loginEmail = $user?->email ?? $email;
        if (!$user || !Auth::attempt(['email' => $loginEmail, 'password' => $validated['password']])) {
            RateLimiter::hit($rateLimitKey, 60);
            RateLimiter::hit($ipRateLimitKey, 60);
            $accountAttempts = RateLimiter::attempts($rateLimitKey);
            $ipAttempts = RateLimiter::attempts($ipRateLimitKey);
            $repeatedFailures = $accountAttempts >= 5 || $ipAttempts >= 5;
            $device = ClientDevice::fromRequest($request);
            SecurityEvent::create([
                'event_type' => 'login.failed',
                'severity' => $repeatedFailures ? 'warning' : 'info',
                'email' => $email,
                ...$device,
                'description' => 'A login attempt failed.',
                'metadata' => [
                    'account_attempts_in_window' => $accountAttempts,
                    'ip_attempts_in_window' => $ipAttempts,
                ],
            ]);

            $alertScope = $accountAttempts >= 5 ? $rateLimitKey : $ipRateLimitKey;
            if ($repeatedFailures && Cache::add($alertScope . ':alerted', true, 60)) {
                $alert = SecurityEvent::create([
                    'event_type' => 'login.repeated_failures',
                    'severity' => 'high',
                    'email' => $email,
                    ...$device,
                    'description' => 'Five or more failed login attempts were detected for this account or IP within one minute.',
                    'metadata' => [
                        'account_attempts_in_window' => $accountAttempts,
                        'ip_attempts_in_window' => $ipAttempts,
                    ],
                ]);
                $alerts->send($alert);
            }

            return response()->json(['message' => 'Invalid login credentials'], 401);
        }

        RateLimiter::clear($rateLimitKey);
        Cache::forget($rateLimitKey . ':alerted');

        $device = ClientDevice::fromRequest($request);
        $userMorph = $user->getMorphClass();
        $previousSessions = PersonalAccessToken::query()
            ->where('tokenable_type', $userMorph)
            ->where('tokenable_id', $user->getKey());
        $hasPreviousSessions = (clone $previousSessions)->exists();
        $newDevice = $hasPreviousSessions && $device['user_agent'] !== null
            && !(clone $previousSessions)->where('user_agent', $device['user_agent'])->exists();
        $newIp = $hasPreviousSessions && $device['ip_address'] !== null
            && !(clone $previousSessions)->where('ip_address', $device['ip_address'])->exists();

        $token = $user->createToken('react-app');
        $token->accessToken->forceFill($device)->saveOrFail();
        if ($newDevice || $newIp) {
            $event = SecurityEvent::create([
                'user_id' => $user->id,
                'event_type' => 'login.suspicious',
                'severity' => 'warning',
                'email' => $user->email,
                ...$device,
                'description' => 'A successful login used a new device or an unfamiliar IP address.',
                'metadata' => [
                    'new_device' => $newDevice,
                    'new_ip' => $newIp,
                ],
            ]);
            $alerts->send($event);
        }

        return response()->json([
            'user' => $user,
            'token' => $token->plainTextToken,
            'message' => 'Login successful'
        ]);
    }

    public function logout(Request $request)
    {
        // Revoke the token that was used to authenticate the current request
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Successfully logged out'
        ]);
    }
}
