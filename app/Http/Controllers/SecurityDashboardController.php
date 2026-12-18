<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\BlockedIp;
use App\Models\SecurityEvent;
use App\Services\AuditLogger;
use App\Services\Security\SecurityBlockService;
use App\Services\Security\SecurityEventPresenter;
use App\Services\SecurityHealthService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

class SecurityDashboardController extends Controller
{
    private const RANGE_RULE = '15m,1h,24h,7d';

    public function __construct(
        private readonly SecurityHealthService $health,
        private readonly SecurityBlockService $blocks,
        private readonly SecurityEventPresenter $presenter,
    ) {}

    public function overview(Request $request): JsonResponse|Response
    {
        $validator = Validator::make($request->query(), [
            'range' => ['sometimes', 'nullable', 'string', 'in:' . self::RANGE_RULE],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $range = $this->health->normalizeRange($validator->validated()['range'] ?? '1h');
        $payload = $this->health->overview($range);

        $etagPayload = $payload;
        unset($etagPayload['generatedAt']);

        return $this->jsonWithEtag($request, $payload, $etagPayload);
    }

    public function timeseries(Request $request): JsonResponse|Response
    {
        $validator = Validator::make($request->query(), [
            'range' => ['sometimes', 'nullable', 'string', 'in:' . self::RANGE_RULE],
            'timeframe' => ['sometimes', 'nullable', 'string', 'in:' . self::RANGE_RULE],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $validated = $validator->validated();
        $range = $this->health->normalizeRange($validated['range'] ?? $validated['timeframe'] ?? '1h');
        $payload = $this->health->timeseries($range);

        return $this->jsonWithEtag($request, $payload);
    }

    public function events(Request $request): JsonResponse|Response
    {
        $allowedSeverities = 'low,medium,high,critical,info,warning';
        $allowedEventTypes = implode(',', [
            'failed_login',
            'rate_limit_429',
            'waf_probe',
            'forbidden_403',
            'server_5xx',
            'token_anomaly',
            'webhook_reject',
            'login.failed',
            'login.repeated_failures',
            'login.suspicious',
            'registration.created',
        ]);

        $validator = Validator::make($request->query(), [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'severity' => ['sometimes', 'nullable', 'string', 'in:' . $allowedSeverities],
            'event_type' => ['sometimes', 'nullable', 'string', 'in:' . $allowedEventTypes],
            'ip' => ['sometimes', 'nullable', 'string', 'max:45'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'range' => ['sometimes', 'nullable', 'string', 'in:' . self::RANGE_RULE],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $filters = $validator->validated();
        $perPage = (int) ($filters['per_page'] ?? $filters['limit'] ?? 25);
        $page = (int) ($filters['page'] ?? 1);

        $query = SecurityEvent::query();

        if (!empty($filters['severity'])) {
            $query->where('severity', strtolower((string) $filters['severity']));
        }

        if (!empty($filters['event_type'])) {
            $query->where('event_type', (string) $filters['event_type']);
        }

        if (!empty($filters['ip'])) {
            $ip = (string) $filters['ip'];
            $query->where(function ($builder) use ($ip): void {
                $builder->where('source_ip', $ip)->orWhere('ip_address', $ip);
            });
        }

        $from = !empty($filters['from']) ? CarbonImmutable::parse($filters['from'])->utc() : null;
        $to = !empty($filters['to']) ? CarbonImmutable::parse($filters['to'])->utc() : null;

        if (empty($filters['from']) && empty($filters['to']) && !empty($filters['range'])) {
            $window = $this->health->window((string) $filters['range']);
            $from = $window['start'];
            $to = $window['end'];
        }

        if ($from !== null) {
            $query->where(function ($builder) use ($from): void {
                $builder->where('occurred_at', '>=', $from)
                    ->orWhere(function ($inner) use ($from): void {
                        $inner->whereNull('occurred_at')->where('created_at', '>=', $from);
                    });
            });
        }

        if ($to !== null) {
            $query->where(function ($builder) use ($to): void {
                $builder->where('occurred_at', '<=', $to)
                    ->orWhere(function ($inner) use ($to): void {
                        $inner->whereNull('occurred_at')->where('created_at', '<=', $to);
                    });
            });
        }

        $paginator = $query
            ->orderByRaw('COALESCE(occurred_at, created_at) DESC')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $items = collect($paginator->items())
            ->map(fn (SecurityEvent $event): array => $this->presenter->present($event))
            ->values()
            ->all();

        $meta = [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];

        $payload = [
            'data' => $items,
            'events' => $items,
            'threats' => $items,
            'meta' => $meta,
            'pagination' => $meta,
            'page' => $meta['current_page'],
            'per_page' => $meta['per_page'],
            'last_page' => $meta['last_page'],
            'total' => $meta['total'],
            'filters' => array_filter([
                'severity' => $filters['severity'] ?? null,
                'event_type' => $filters['event_type'] ?? null,
                'ip' => $filters['ip'] ?? null,
                'from' => $from?->toIso8601String(),
                'to' => $to?->toIso8601String(),
            ], fn ($value): bool => $value !== null && $value !== ''),
        ];

        return $this->jsonWithEtag($request, $payload);
    }

    public function offenders(Request $request): JsonResponse|Response
    {
        $validator = Validator::make($request->query(), [
            'range' => ['sometimes', 'nullable', 'string', 'in:' . self::RANGE_RULE],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $validated = $validator->validated();
        $payload = $this->health->offenders(
            $this->health->normalizeRange($validated['range'] ?? '7d'),
            (int) ($validated['limit'] ?? 10),
        );

        $etagPayload = $payload;
        unset($etagPayload['generatedAt']);

        return $this->jsonWithEtag($request, $payload, $etagPayload);
    }

    public function inspectOffender(Request $request, string $ip): JsonResponse|Response
    {
        $validator = Validator::make(['ip' => $ip], [
            'ip' => ['required', 'ip'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $offender = $this->health->inspectOffender($ip);
        if ($offender === null) {
            return response()->json([
                'message' => 'No security events were found for this IP address.',
            ], 404);
        }

        return $this->jsonWithEtag($request, $offender);
    }

    public function storeIpBlock(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ip' => ['required', 'ip'],
            'duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:525600'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],
            'permanent' => ['sometimes', 'boolean'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $validated = $validator->validated();
        $ip = (string) $validated['ip'];
        $permanent = (bool) ($validated['permanent'] ?? false);

        $durationMinutes = array_key_exists('duration_minutes', $validated) && $validated['duration_minutes'] !== null
            ? (int) $validated['duration_minutes']
            : null;

        $expiresAt = null;
        if (!$permanent && !empty($validated['expires_at'])) {
            $expiresAt = CarbonImmutable::parse($validated['expires_at'])->utc();
        } elseif (!$permanent && $durationMinutes !== null) {
            $expiresAt = CarbonImmutable::now()->utc()->addMinutes($durationMinutes);
        }

        $reason = isset($validated['reason']) && trim((string) $validated['reason']) !== ''
            ? trim((string) $validated['reason'])
            : 'Blocked via Security Dashboard';

        $block = DB::transaction(function () use ($request, $ip, $reason, $expiresAt): BlockedIp {
            BlockedIp::query()
                ->where('ip_address', $ip)
                ->where('is_active', true)
                ->update(['is_active' => false]);

            $block = BlockedIp::create([
                'ip_address' => $ip,
                'reason' => $reason,
                'expires_at' => $expiresAt,
                'blocked_by_user_id' => $request->user()?->getAuthIdentifier(),
                'is_active' => true,
            ]);

            AuditLogger::log(
                'security.ip_blocked',
                $request,
                $expiresAt
                    ? "Temporarily blocked IP {$ip} until {$expiresAt->toIso8601String()}."
                    : "Permanently blocked IP {$ip}.",
                $block,
                [
                    'ip' => $ip,
                    'reason' => $reason,
                    'expires_at' => $expiresAt?->toIso8601String(),
                ],
            );

            return $block;
        });

        $this->blocks->invalidate($ip);
        $this->blocks->cacheBlock($block);

        $until = $block->expires_at?->utc()->toIso8601String();
        $effectiveMinutes = $durationMinutes;
        if ($effectiveMinutes === null && $block->expires_at !== null) {
            $effectiveMinutes = max(1, (int) now()->diffInMinutes($block->expires_at));
        }

        return response()->json([
            'id' => $block->id,
            'ip' => $ip,
            'blocked' => true,
            'is_active' => true,
            'permanent' => $block->expires_at === null,
            'duration_minutes' => $effectiveMinutes,
            'durationMinutes' => $effectiveMinutes,
            'expires_at' => $until,
            'until' => $until,
            'reason' => $block->reason,
            'message' => $block->expires_at !== null
                ? "{$ip} temporarily blocked for {$effectiveMinutes} minutes."
                : "{$ip} permanently blocked.",
        ], 201);
    }

    public function destroyIpBlock(Request $request, string $ip): JsonResponse
    {
        $validator = Validator::make(['ip' => $ip], [
            'ip' => ['required', 'ip'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $deactivated = 0;
        DB::transaction(function () use ($request, $ip, &$deactivated): void {
            $deactivated = BlockedIp::query()
                ->where('ip_address', $ip)
                ->where('is_active', true)
                ->update(['is_active' => false]);

            if ($deactivated > 0) {
                AuditLogger::log(
                    'security.ip_unblocked',
                    $request,
                    "Unblocked IP {$ip}.",
                    null,
                    ['ip' => $ip, 'deactivated' => $deactivated],
                );
            }
        });

        $this->blocks->invalidate($ip);
        $this->blocks->cacheUnblocked($ip);

        return response()->json([
            'ip' => $ip,
            'blocked' => false,
            'unblocked' => $deactivated > 0,
            'deactivated' => $deactivated,
            'message' => $deactivated > 0
                ? "{$ip} has been unblocked."
                : "{$ip} was not actively blocked.",
        ]);
    }

    public function auditLog(Request $request): JsonResponse|Response
    {
        $validator = Validator::make($request->query(), [
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $limit = (int) ($validator->validated()['limit'] ?? 25);
        $logs = AuditLog::query()
            ->with('actor:id,name,email,role')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (AuditLog $log): array => [
                'id' => $log->id,
                'timestamp' => $log->created_at?->utc()->toIso8601String(),
                'actor' => $log->actor ? [
                    'name' => $log->actor->name,
                    'role' => $log->actor->role,
                    'email' => $log->actor->email,
                ] : [
                    'name' => 'System',
                    'role' => 'system',
                    'email' => null,
                ],
                'category' => $this->auditCategory((string) $log->action),
                'action' => $this->auditActionLabel((string) $log->action),
                'details' => $log->description,
                'ip' => $log->ip_address,
            ])
            ->values()
            ->all();

        $payload = [
            'logs' => $logs,
            'data' => $logs,
            'total' => count($logs),
        ];

        return $this->jsonWithEtag($request, $payload);
    }

    public function webhookAlerts(Request $request): JsonResponse|Response
    {
        $validator = Validator::make($request->query(), [
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $limit = (int) ($validator->validated()['limit'] ?? 10);
        $summaries = $this->health->webhookAlertSummaries($limit);

        return $this->jsonWithEtag($request, [
            'summaries' => $summaries,
            'data' => $summaries,
            'total' => count($summaries),
        ]);
    }

    private function jsonWithEtag(Request $request, array $payload, ?array $etagPayload = null): JsonResponse|Response
    {
        $source = json_encode($etagPayload ?? $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $etag = '"' . hash('sha256', (string) $source) . '"';

        $headers = [
            'ETag' => $etag,
            'Cache-Control' => 'private, max-age=0, must-revalidate',
            'Vary' => 'Authorization, Accept',
        ];

        $ifNoneMatch = trim((string) $request->header('If-None-Match', ''));
        if ($ifNoneMatch !== '') {
            $candidates = array_map(
                fn (string $candidate): string => trim($candidate),
                explode(',', $ifNoneMatch),
            );
            foreach ($candidates as $candidate) {
                $normalized = preg_replace('/^W\//', '', $candidate);
                if ($candidate === '*' || trim((string) $normalized, '"') === trim($etag, '"')) {
                    return response()->noContent(304)->withHeaders($headers);
                }
            }
        }

        return response()->json($payload)->withHeaders($headers);
    }

    private function auditCategory(string $action): string
    {
        if (str_starts_with($action, 'security.telegram') || str_contains($action, 'webhook')) {
            return 'webhook';
        }
        if (str_starts_with($action, 'settings.') || str_starts_with($action, 'security.ip')) {
            return 'settings';
        }
        if (str_starts_with($action, 'user.') || str_starts_with($action, 'staff.')) {
            return 'staff';
        }

        return 'config';
    }

    private function auditActionLabel(string $action): string
    {
        return match ($action) {
            'user.role_changed' => 'Role changed',
            'user.deleted' => 'User deleted',
            'user.registered' => 'User registered',
            'user.password_reset' => 'Password reset',
            'user.telegram_cleared' => 'Telegram cleared',
            'settings.updated' => 'Settings updated',
            'security.telegram_alerts_changed' => 'Telegram alerts changed',
            'security.ip_blocked' => 'IP blocked',
            'security.ip_unblocked' => 'IP unblocked',
            default => ucfirst(str_replace(['.', '_'], ' ', $action)),
        };
    }
}
