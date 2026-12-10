<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\ConnectionException;

class IntegrationController extends Controller
{
    public function index(): JsonResponse
    {
        $telegramConfigured = (bool) config('services.telegram.bot_token');
        $geminiConfigured = (bool) config('services.gemini.api_key');

        return response()->json([
            'data' => [
                [
                    'name' => 'telegram',
                    'configured' => $telegramConfigured,
                    'status' => $telegramConfigured ? 'configured' : 'not_configured',
                ],
                [
                    'name' => 'gemini',
                    'configured' => $geminiConfigured,
                    'status' => $geminiConfigured ? 'configured' : 'not_configured',
                ],
            ],
        ]);
    }

    public function test(string $name): JsonResponse
    {
        if (!in_array($name, ['telegram', 'gemini'], true)) {
            return response()->json(['message' => 'Unsupported integration.'], 422);
        }

        $checkedAt = now('UTC')->toIso8601String();
        if ($name === 'gemini') {
            $configured = (bool) config('services.gemini.api_key');

            return response()->json([
                'name' => 'gemini',
                'status' => $configured ? 'configured' : 'not_configured',
                'message' => $configured
                    ? 'Gemini API key is configured.'
                    : 'Gemini API key is missing.',
                'checked_at' => $checkedAt,
            ]);
        }

        $botToken = config('services.telegram.bot_token');
        if (!$botToken) {
            return response()->json([
                'name' => 'telegram',
                'status' => 'not_configured',
                'message' => 'Telegram Bot Token is missing.',
                'checked_at' => $checkedAt,
            ]);
        }

        try {
            $response = Http::timeout(8)->get("https://api.telegram.org/bot{$botToken}/getMe");
        } catch (ConnectionException $exception) {
            Log::warning('Telegram integration test could not connect.');

            return response()->json([
                'name' => 'telegram',
                'status' => 'unreachable',
                'message' => 'Could not connect to the Telegram API.',
                'checked_at' => $checkedAt,
            ]);
        }

        $bot = $response->json('result');
        $reachable = $response->successful() && $response->json('ok') === true;

        return response()->json([
            'name' => 'telegram',
            'status' => $reachable ? 'connected' : 'error',
            'message' => $reachable ? 'Telegram bot API is reachable.' : 'Telegram rejected the bot token.',
            'bot' => $reachable ? [
                'id' => $bot['id'] ?? null,
                'username' => $bot['username'] ?? null,
            ] : null,
            'checked_at' => $checkedAt,
        ]);
    }
}
