<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class BackupWorkflowService
{
    private const WORKFLOW = 'actions/workflows/neon-telegram-backup.yml';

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
                ->send($method, $path, $method === 'GET' ? [] : ['json' => $data]);
        } catch (ConnectionException) {
            return null;
        }
    }
}
