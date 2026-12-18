<?php

namespace App\Services\AiAnalyze;

use App\Exceptions\AiAnalyzeException;
use App\Models\AiMessage;
use App\Models\AiSession;
use App\Models\Project;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\GeminiApiKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AiAnalyzeService
{
    public const OUT_OF_SCOPE_MESSAGE = 'This request falls outside the verified CheckinMe knowledge base. Please ask about CheckinMe features, workflows, or requirements, or share the missing detail.';

    public const OUT_OF_SCOPE_BODY = [
        'status' => 'out_of_scope',
        'message' => self::OUT_OF_SCOPE_MESSAGE,
    ];

    public function __construct(
        private ProjectAccessService $access,
        private PolicyRetriever $retriever,
        private AttachmentProcessor $attachments,
        private AiAnalyzeLlmClient $llm,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{body: array<string, mixed>, status: int}
     */
    public function analyze(User $user, array $data, Request $request): array
    {
        $project = $this->resolveProject($user, $data['project_id'] ?? null);
        $apiKey = $this->requireUserApiKey($request);

        $attachmentData = $this->attachments->process($request);
        $requirement = trim((string) $data['requirement']);
        $mode = (string) ($data['mode'] ?? config('services.ai_analyze.default_mode', AiAnalyzeOutputValidator::MODE_DISCUSS));

        $retrieval = $this->retriever->retrieve($project, $requirement);

        if ($this->modeRequiresKnowledge($mode) && ! $retrieval->hasPolicySupport()) {
            $this->persistGatedResponse(
                user: $user,
                project: $project,
                mode: $mode,
                requirement: $requirement,
                attachments: $attachmentData['files'],
                retrieval: $retrieval,
                request: $request,
                action: 'ai_analyze.analyze',
                session: null,
            );

            return ['body' => self::OUT_OF_SCOPE_BODY, 'status' => 200];
        }

        $knowledgeIds = $retrieval->policyIds();
        $systemPrompt = $this->systemPrompt($user, $project, $retrieval);

        $parts = array_merge(
            [['text' => $this->buildUserPayload($requirement, $attachmentData['text'])]],
            $attachmentData['inline_parts'],
        );

        $report = $this->llm->generate(
            $apiKey,
            $systemPrompt,
            [['role' => 'user', 'parts' => $parts]],
            $mode,
            $knowledgeIds,
        );

        $answer = $this->answerFromReport($report);
        $status = ($report['status'] ?? 'ok') === 'out_of_scope' ? 'out_of_scope' : 'ok';

        $session = DB::transaction(function () use (
            $user,
            $project,
            $mode,
            $requirement,
            $attachmentData,
            $retrieval,
            $knowledgeIds,
            $report,
            $answer,
            $status,
            $request,
        ): AiSession {
            $session = AiSession::create([
                'user_id' => $user->getKey(),
                'project_id' => $project?->getKey(),
                'mode' => $mode,
                'status' => $status,
                'title' => $this->titleFor($requirement),
                'retrieval_confidence' => $retrieval->confidence,
                'policy_ids' => $knowledgeIds,
            ]);

            AiMessage::create([
                'ai_session_id' => $session->getKey(),
                'role' => 'user',
                'content' => $requirement,
                'attachments' => $attachmentData['files'] !== [] ? $attachmentData['files'] : null,
                'metadata' => [
                    'mode' => $mode,
                    'attachment_count' => count($attachmentData['files']),
                ],
            ]);

            AiMessage::create([
                'ai_session_id' => $session->getKey(),
                'role' => 'assistant',
                'content' => $answer,
                'report' => $report,
                'metadata' => [
                    'mode' => $mode,
                    'status' => $status,
                    'knowledge_ids' => $knowledgeIds,
                ],
            ]);

            AuditLogger::log(
                'ai_analyze.analyze',
                $request,
                "Solve AI {$mode} request completed ({$status}).",
                $session,
                [
                    'project_id' => $project?->getKey(),
                    'session_id' => $session->getKey(),
                    'mode' => $mode,
                    'outcome' => $status,
                    'llm_called' => true,
                    'retrieval_confidence' => $retrieval->confidence,
                    'threshold' => $retrieval->threshold,
                    'knowledge_ids' => $knowledgeIds,
                    'attachments_count' => count($attachmentData['files']),
                ],
            );

            return $session;
        });

        return [
            'body' => [
                'session_id' => $session->getKey(),
                'answer' => $answer,
                'report' => $report,
            ],
            'status' => 200,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{body: array<string, mixed>, status: int}
     */
    public function followUp(User $user, array $data, Request $request): array
    {
        $session = AiSession::query()
            ->where('user_id', $user->getKey())
            ->with(['project', 'messages'])
            ->findOrFail((int) $data['session_id']);

        $project = $session->project;
        if ($project instanceof Project) {
            $this->access->ensureAccess($user, $project);
        }

        $apiKey = $this->requireUserApiKey($request);

        $attachmentData = $this->attachments->process($request);
        $requirement = trim((string) $data['requirement']);
        $mode = (string) ($data['mode'] ?? $session->mode);
        $history = $session->messages;

        $priorRequirements = $history
            ->where('role', 'user')
            ->pluck('content')
            ->filter(static fn ($content): bool => is_string($content) && trim($content) !== '')
            ->all();
        $retrievalQuery = implode("\n", array_merge($priorRequirements, [$requirement]));

        $retrieval = $this->retriever->retrieve($project, $retrievalQuery);

        if ($this->modeRequiresKnowledge($mode) && ! $retrieval->hasPolicySupport()) {
            $this->persistGatedResponse(
                user: $user,
                project: $project,
                mode: $mode,
                requirement: $requirement,
                attachments: $attachmentData['files'],
                retrieval: $retrieval,
                request: $request,
                action: 'ai_analyze.follow_up',
                session: $session,
            );

            return ['body' => self::OUT_OF_SCOPE_BODY, 'status' => 200];
        }

        $knowledgeIds = $retrieval->policyIds();
        $systemPrompt = $this->systemPrompt($user, $project, $retrieval);

        $contents = [];
        foreach ($history as $message) {
            if ($message->role === 'user') {
                $this->appendContent($contents, 'user', [['text' => (string) $message->content]]);
            } elseif ($message->role === 'assistant') {
                $reportOrContent = $message->report ?? ['text' => (string) $message->content];
                $encoded = json_encode(
                    $reportOrContent,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                );

                $this->appendContent($contents, 'model', [['text' => $encoded ?: (string) $message->content]]);
            }
        }

        $parts = array_merge(
            [['text' => $this->buildUserPayload($requirement, $attachmentData['text'])]],
            $attachmentData['inline_parts'],
        );
        $this->appendContent($contents, 'user', $parts);

        $report = $this->llm->generate($apiKey, $systemPrompt, $contents, $mode, $knowledgeIds);
        $answer = $this->answerFromReport($report);
        $status = ($report['status'] ?? 'ok') === 'out_of_scope' ? 'out_of_scope' : 'ok';

        DB::transaction(function () use (
            $session,
            $project,
            $mode,
            $requirement,
            $attachmentData,
            $retrieval,
            $knowledgeIds,
            $report,
            $answer,
            $status,
            $request,
        ): void {
            AiMessage::create([
                'ai_session_id' => $session->getKey(),
                'role' => 'user',
                'content' => $requirement,
                'attachments' => $attachmentData['files'] !== [] ? $attachmentData['files'] : null,
                'metadata' => [
                    'mode' => $mode,
                    'attachment_count' => count($attachmentData['files']),
                ],
            ]);

            AiMessage::create([
                'ai_session_id' => $session->getKey(),
                'role' => 'assistant',
                'content' => $answer,
                'report' => $report,
                'metadata' => [
                    'mode' => $mode,
                    'status' => $status,
                    'knowledge_ids' => $knowledgeIds,
                ],
            ]);

            $session->forceFill([
                'mode' => $mode,
                'status' => $status,
                'retrieval_confidence' => $retrieval->confidence,
                'policy_ids' => array_values(array_unique(array_merge(
                    (array) ($session->policy_ids ?? []),
                    $knowledgeIds
                ))),
            ])->save();

            AuditLogger::log(
                'ai_analyze.follow_up',
                $request,
                "Solve AI {$mode} follow-up completed ({$status}).",
                $session,
                [
                    'project_id' => $project?->getKey(),
                    'session_id' => $session->getKey(),
                    'mode' => $mode,
                    'outcome' => $status,
                    'llm_called' => true,
                    'retrieval_confidence' => $retrieval->confidence,
                    'threshold' => $retrieval->threshold,
                    'knowledge_ids' => $knowledgeIds,
                    'attachments_count' => count($attachmentData['files']),
                ],
            );
        });

        return [
            'body' => [
                'session_id' => $session->getKey(),
                'answer' => $answer,
                'report' => $report,
            ],
            'status' => 200,
        ];
    }

    private function resolveProject(User $user, mixed $projectId): ?Project
    {
        if ($projectId === null || $projectId === '') {
            return null;
        }

        $project = Project::query()->findOrFail((int) $projectId);
        $this->access->ensureAccess($user, $project);

        return $project;
    }

    private function modeRequiresKnowledge(string $mode): bool
    {
        return in_array($mode, [
            AiAnalyzeOutputValidator::MODE_ANALYZE,
            AiAnalyzeOutputValidator::MODE_GENERATE,
        ], true);
    }

    /**
     * @param  array<int, array{name: string, mime: string, size: int}>  $attachments
     */
    private function persistGatedResponse(
        User $user,
        ?Project $project,
        string $mode,
        string $requirement,
        array $attachments,
        PolicyRetrievalResult $retrieval,
        Request $request,
        string $action,
        ?AiSession $session,
    ): AiSession {
        return DB::transaction(function () use (
            $user,
            $project,
            $mode,
            $requirement,
            $attachments,
            $retrieval,
            $request,
            $action,
            $session,
        ): AiSession {
            if ($session === null) {
                $session = AiSession::create([
                    'user_id' => $user->getKey(),
                    'project_id' => $project?->getKey(),
                    'mode' => $mode,
                    'status' => 'out_of_scope',
                    'title' => $this->titleFor($requirement),
                    'retrieval_confidence' => $retrieval->confidence,
                    'policy_ids' => [],
                ]);
            } else {
                $session->forceFill([
                    'mode' => $mode,
                    'status' => 'out_of_scope',
                    'retrieval_confidence' => $retrieval->confidence,
                ])->save();
            }

            AiMessage::create([
                'ai_session_id' => $session->getKey(),
                'role' => 'user',
                'content' => $requirement,
                'attachments' => $attachments !== [] ? $attachments : null,
                'metadata' => [
                    'mode' => $mode,
                    'attachment_count' => count($attachments),
                ],
            ]);

            AiMessage::create([
                'ai_session_id' => $session->getKey(),
                'role' => 'assistant',
                'content' => self::OUT_OF_SCOPE_MESSAGE,
                'report' => self::OUT_OF_SCOPE_BODY,
                'metadata' => [
                    'mode' => $mode,
                    'status' => 'out_of_scope',
                ],
            ]);

            AuditLogger::log(
                $action,
                $request,
                "Solve AI {$mode} request returned out_of_scope without calling the LLM.",
                $session,
                [
                    'project_id' => $project?->getKey(),
                    'session_id' => $session->getKey(),
                    'mode' => $mode,
                    'outcome' => 'out_of_scope',
                    'llm_called' => false,
                    'retrieval_confidence' => $retrieval->confidence,
                    'threshold' => $retrieval->threshold,
                    'knowledge_ids' => [],
                    'attachments_count' => count($attachments),
                ],
            );

            return $session;
        });
    }

    private function requireUserApiKey(Request $request): string
    {
        $apiKey = GeminiApiKey::getUserGeminiKey($request);
        if ($apiKey === null) {
            throw new AiAnalyzeException(
                'Add your Gemini API key to run analysis.',
                400,
                'missing_api_key'
            );
        }

        return $apiKey;
    }

    private function systemPrompt(User $user, ?Project $project, PolicyRetrievalResult $retrieval): string
    {
        return AiAnalyzePromptBuilder::buildSystemPrompt(
            userName: $this->displayName($user),
            knowledgeChunks: $retrieval->toPromptArray(),
            context: $this->context($project),
        );
    }

    private function displayName(User $user): string
    {
        $name = trim((string) ($user->name ?? ''));

        return $name !== '' ? $name : 'there';
    }

    /**
     * @return array<string, mixed>
     */
    private function context(?Project $project): array
    {
        if ($project instanceof Project) {
            $context = $project->toContextArray();
            $context['project_id'] = $project->getKey();

            return $context;
        }

        return [
            'product' => 'CheckinMe System',
            'assistant' => 'Solve AI',
            'role' => 'Business Analyst',
            'note' => 'Use only the verified knowledge chunks provided. Never invent CheckinMe features.',
        ];
    }

    private function buildUserPayload(string $requirement, string $attachmentText): string
    {
        $payload = "<user_requirement>\n{$requirement}\n</user_requirement>";

        if (trim($attachmentText) !== '') {
            $payload .= "\n\n<attached_files>\n{$attachmentText}\n</attached_files>";
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function answerFromReport(array $report): string
    {
        $answer = $report['answer'] ?? $report['text'] ?? $report['message'] ?? '';

        return is_string($answer) ? $answer : '';
    }

    private function titleFor(string $requirement): string
    {
        $singleLine = trim((string) preg_replace('/\s+/u', ' ', $requirement));

        return Str::limit($singleLine, 120);
    }

    /**
     * @param  array<int, array{role: string, parts: array<int, array<string, mixed>>}>  $contents
     * @param  array<int, array<string, mixed>>  $parts
     */
    private function appendContent(array &$contents, string $role, array $parts): void
    {
        $lastIndex = count($contents) - 1;
        if ($lastIndex >= 0 && $contents[$lastIndex]['role'] === $role) {
            $contents[$lastIndex]['parts'] = array_merge($contents[$lastIndex]['parts'], $parts);

            return;
        }

        $contents[] = ['role' => $role, 'parts' => $parts];
    }
}
