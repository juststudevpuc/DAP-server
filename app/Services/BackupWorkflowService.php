<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class BackupWorkflowService
{
    private const WORKFLOW = 'actions/workflows/neon-telegram-backup.yml';

    private const CONVERSION_WORKFLOW = 'actions/workflows/neon-telegram-export.yml';

    private const SCHEDULE_VARIABLE = 'actions/variables/BACKUP_SCHEDULE_ENABLED';

    public function dispatch(): string
    {
        $response = $this->request('POST', self::WORKFLOW.'/dispatches', [
            'ref' => (string) config('services.backup_github.ref'),
        ]);

        if ($response === null || ! in_array($response->status(), [200, 204], true)) {
            return 'Backup request could not be confirmed. Check GitHub Actions and the backup bot configuration before retrying.';
        }

        return 'Backup request accepted. GitHub checks the daily limit before connecting to Neon. Check your backup channel for delivery.';
    }

    public function dispatchConversion(string $format, string $fileId, array $metadata): bool
    {
        $response = $this->request('POST', self::CONVERSION_WORKFLOW.'/dispatches', [
            'ref' => (string) config('services.backup_github.ref'),
            'inputs' => [
                'format' => $format,
                'file_id' => $fileId,
                'filename' => $metadata['filename'],
                'sha256' => $metadata['sha256'],
                'size' => (string) $metadata['size'],
            ],
        ]);

        return $response !== null && in_array($response->status(), [200, 204], true);
    }

    public function scheduleEnabled(): ?bool
    {
        $response = $this->request('GET', self::SCHEDULE_VARIABLE);

        if ($response?->ok()) {
            return $response->json('value') === 'true';
        }

        return null;
    }

    public function setScheduleEnabled(bool $enabled): bool
    {
        $response = $this->request('PATCH', self::SCHEDULE_VARIABLE, [
            'name' => 'BACKUP_SCHEDULE_ENABLED',
            'value' => $enabled ? 'true' : 'false',
        ]);

        return $response?->noContent() === true;
    }

    public function history(int $page = 1): ?array
    {
        $response = $this->request('GET', self::WORKFLOW.'/runs', [
            'status' => 'success',
            'per_page' => 5,
            'page' => $page,
        ]);

        if (! $response?->ok() || ! is_array($response->json('workflow_runs'))) {
            return null;
        }

        $runs = $response->json('workflow_runs');
        $backups = [];
        foreach ($runs as $run) {
            $job = $this->successfulBackupJob((int) $run['id']);
            if ($job === false) {
                return null;
            }
            if (is_array($job)) {
                $backups[] = ['id' => (int) $run['id'], 'date' => $job['completed_at'] ?? $run['updated_at']];
            }
        }

        return ['backups' => $backups, 'has_next' => count($runs) === 5];
    }

    public function metadata(int $runId): ?array
    {
        $run = $this->request('GET', "actions/runs/{$runId}");
        $path = $run?->json('path');
        if (! $run?->ok() || ! is_string($path) || explode('@', $path, 2)[0] !== '.github/workflows/neon-telegram-backup.yml') {
            return null;
        }

        $job = $this->successfulBackupJob($runId);
        if (! is_array($job)) {
            return null;
        }

        $response = $this->request('GET', "actions/jobs/{$job['id']}/logs");
        if (! $response?->ok()) {
            return null;
        }

        $log = $response->body();
        if (! preg_match('/\bDelivery status\s*:\s*SUCCESS\b/', $log)
            || ! preg_match('/\bEncrypted SHA-256\s*:\s*([a-fA-F0-9]{64})\b/', $log, $hash)
            || ! preg_match('/\bDocument\s*:\s*(dap_[A-Za-z0-9_-]+\.dump\.enc)\b/', $log, $filename)
            || ! preg_match('/\bDocument size\s*:\s*([1-9][0-9]*)\s+bytes\b/', $log, $size)
            || ! preg_match('/\bMessage ID\s*:\s*([1-9][0-9]*)\b/', $log, $messageId)) {
            return null;
        }

        return [
            'filename' => $filename[1],
            'sha256' => strtolower($hash[1]),
            'size' => (int) $size[1],
            'message_id' => (int) $messageId[1],
        ];
    }

    private function successfulBackupJob(int $runId): array|false|null
    {
        $response = $this->request('GET', "actions/runs/{$runId}/jobs", ['filter' => 'all', 'per_page' => 100]);
        if (! $response?->ok()) {
            return false;
        }

        foreach (array_reverse($response->json('jobs') ?? []) as $job) {
            foreach ($job['steps'] ?? [] as $step) {
                if ($step['name'] === 'Create and deliver encrypted backup' && $step['conclusion'] === 'success') {
                    return ['id' => $job['id'], 'completed_at' => $step['completed_at'] ?? null];
                }
            }
        }

        return null;
    }

    private function request(string $method, string $path, array $data = []): ?Response
    {
        $token = (string) config('services.backup_github.token');
        $repository = (string) config('services.backup_github.repository');

        if ($token === '' || ! preg_match('/^[a-zA-Z0-9_.-]+\/[a-zA-Z0-9_.-]+$/D', $repository)) {
            return null;
        }

        try {
            return Http::baseUrl("https://api.github.com/repos/{$repository}/")
                ->withToken($token)
                ->withHeaders([
                    'Accept' => 'application/vnd.github+json',
                    'X-GitHub-Api-Version' => '2026-03-10',
                ])
                ->connectTimeout(3)
                ->timeout(8)
                ->send($method, $path, $method === 'GET' ? ['query' => $data] : ['json' => $data]);
        } catch (ConnectionException) {
            return null;
        }
    }
}
