<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class AnnouncementController extends Controller
{
    public function index(): JsonResponse
    {
        $announcements = Announcement::query()
            ->latest('id')
            ->get()
            ->map(fn (Announcement $announcement) => $this->resource($announcement));

        return response()->json(['data' => $announcements]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'title' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:4096'],
            'audience' => ['required', 'string', 'in:all,admins,users'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $botToken = config('services.telegram.bot_token');
        if (!$botToken) {
            return response()->json(['message' => 'Telegram Bot Token is not configured.'], 503);
        }

        $input = $validator->validated();
        $announcement = DB::transaction(function () use ($request, $input): Announcement {
            $announcement = Announcement::create([
                'created_by' => $request->user()->id,
                'title' => $input['title'],
                'message' => $input['message'],
                'audience' => $input['audience'],
            ]);
            AuditLogger::log(
                'announcement.created',
                $request,
                "Created announcement: {$announcement->title}.",
                $announcement,
                ['audience' => $announcement->audience],
            );

            return $announcement;
        });

        $users = User::query()->whereNotNull('telegram_chat_id');
        if ($input['audience'] === 'admins') {
            $users->whereIn('role', ['admin', 'super_admin']);
        } elseif ($input['audience'] === 'users') {
            $users->where('role', 'user');
        }

        $deliveredCount = 0;
        $failedCount = 0;
        $text = $input['title'] . "\n\n" . $input['message'];
        foreach ($users->select(['id', 'telegram_chat_id'])->orderBy('id')->cursor() as $user) {
            try {
                $response = Http::timeout(10)->post("https://api.telegram.org/bot{$botToken}/sendMessage", [
                    'chat_id' => $user->telegram_chat_id,
                    'text' => $text,
                ]);
                if ($response->successful() && $response->json('ok') === true) {
                    $deliveredCount++;
                } else {
                    $failedCount++;
                    Log::warning('Telegram announcement delivery failed.', [
                        'announcement_id' => $announcement->id,
                        'user_id' => $user->id,
                        'http_status' => $response->status(),
                    ]);
                }
            } catch (ConnectionException) {
                $failedCount++;
                Log::warning('Telegram announcement delivery could not connect.', [
                    'announcement_id' => $announcement->id,
                    'user_id' => $user->id,
                ]);
            }
        }

        DB::transaction(function () use ($request, $announcement, $deliveredCount, $failedCount): void {
            $announcement->update(['delivered_count' => $deliveredCount]);
            AuditLogger::log(
                'announcement.delivery_completed',
                $request,
                "Finished Telegram delivery for announcement {$announcement->title}.",
                $announcement,
                ['delivered_count' => $deliveredCount, 'failed_count' => $failedCount],
            );
        });

        return response()->json([
            'data' => $this->resource($announcement->refresh()),
            'delivered_count' => $deliveredCount,
            'failed_count' => $failedCount,
        ], 201);
    }

    private function resource(Announcement $announcement): array
    {
        return [
            'id' => $announcement->id,
            'title' => $announcement->title,
            'message' => $announcement->message,
            'audience' => $announcement->audience,
            'delivered_count' => $announcement->delivered_count,
            'created_at' => $announcement->created_at?->utc()->toIso8601String(),
        ];
    }
}
