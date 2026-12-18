<?php

namespace App\Http\Controllers;

use App\Exceptions\AiAnalyzeException;
use App\Models\AiMessage;
use App\Models\AiSession;
use App\Models\Project;
use App\Services\AiAnalyze\AiAnalyzeOutputValidator;
use App\Services\AiAnalyze\AiAnalyzeService;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class AiAnalyzeController extends Controller
{
    public function projects(Request $request): JsonResponse
    {
        $user = $request->user();

        $projects = Project::query()
            ->where(function ($query) use ($user): void {
                $query->where('owner_id', $user->getKey())
                    ->orWhereHas('members', function ($members) use ($user): void {
                        $members->where('users.id', $user->getKey());
                    });
            })
            ->orderBy('name')
            ->get()
            ->map(static fn (Project $project): array => [
                'id' => $project->getKey(),
                'name' => $project->name,
                'company_name' => $project->company_name,
                'description' => $project->description,
                'architecture' => $project->architecture,
                'stack' => $project->stack,
                'context' => $project->context,
                'is_owner' => (int) $project->owner_id === (int) $user->getKey(),
                'created_at' => $project->created_at?->utc()->toIso8601String(),
            ]);

        return response()->json($projects);
    }

    public function history(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'project_id' => ['sometimes', 'nullable', 'integer', 'exists:projects,id'],
        ]);

        $query = AiSession::query()
            ->where('user_id', $request->user()->getKey())
            ->with('project:id,name')
            ->withCount('messages')
            ->latest('id');

        if (isset($validated['project_id'])) {
            $query->where('project_id', $validated['project_id']);
        }

        $sessions = $query->limit(100)->get()->map(static fn (AiSession $session): array => [
            'id' => $session->getKey(),
            'project_id' => $session->project_id,
            'project_name' => $session->project?->name,
            'title' => $session->title,
            'mode' => $session->mode,
            'status' => $session->status,
            'retrieval_confidence' => $session->retrieval_confidence,
            'policy_ids' => $session->policy_ids ?? [],
            'messages_count' => (int) $session->messages_count,
            'created_at' => $session->created_at?->utc()->toIso8601String(),
            'updated_at' => $session->updated_at?->utc()->toIso8601String(),
        ]);

        return response()->json($sessions);
    }

    public function session(Request $request, int $id): JsonResponse
    {
        $session = AiSession::query()
            ->where('user_id', $request->user()->getKey())
            ->with(['project:id,name', 'messages'])
            ->findOrFail($id);

        return response()->json([
            'id' => $session->getKey(),
            'project_id' => $session->project_id,
            'project' => $session->project ? [
                'id' => $session->project->getKey(),
                'name' => $session->project->name,
            ] : null,
            'title' => $session->title,
            'mode' => $session->mode,
            'status' => $session->status,
            'retrieval_confidence' => $session->retrieval_confidence,
            'policy_ids' => $session->policy_ids ?? [],
            'created_at' => $session->created_at?->utc()->toIso8601String(),
            'updated_at' => $session->updated_at?->utc()->toIso8601String(),
            'messages' => $session->messages->map(static fn (AiMessage $message): array => [
                'id' => $message->getKey(),
                'role' => $message->role,
                'content' => $message->content,
                'report' => $message->report,
                'attachments' => $message->attachments,
                'metadata' => $message->metadata,
                'created_at' => $message->created_at?->utc()->toIso8601String(),
            ])->values(),
        ]);
    }

    public function analyze(Request $request, AiAnalyzeService $service): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'project_id' => ['sometimes', 'nullable', 'integer', 'exists:projects,id'],
            'requirement' => ['required', 'string', 'min:1', 'max:20000'],
            'mode' => ['sometimes', 'string', Rule::in(AiAnalyzeOutputValidator::MODES)],
        ], $this->fileRules()));

        try {
            $result = $service->analyze($request->user(), $validated, $request);
        } catch (AiAnalyzeException $exception) {
            return $this->failedResponse($request, 'ai_analyze.analyze', $validated, $exception);
        }

        return response()->json($result['body'], $result['status']);
    }

    public function followUp(Request $request, AiAnalyzeService $service): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'session_id' => ['required', 'integer'],
            'requirement' => ['required', 'string', 'min:1', 'max:20000'],
            'mode' => ['sometimes', 'string', Rule::in(AiAnalyzeOutputValidator::MODES)],
        ], $this->fileRules()));

        try {
            $result = $service->followUp($request->user(), $validated, $request);
        } catch (AiAnalyzeException $exception) {
            return $this->failedResponse($request, 'ai_analyze.follow_up', $validated, $exception);
        }

        return response()->json($result['body'], $result['status']);
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function fileRules(): array
    {
        $maxFiles = max(1, (int) config('services.ai_analyze.max_files', 5));
        $maxFileKb = max(1, (int) config('services.ai_analyze.max_file_kb', 5120));

        return [
            'files' => ['sometimes', 'array', 'max:'.$maxFiles],
            'files.*' => ['file', 'max:'.$maxFileKb, 'mimes:txt,md,csv,json,xml,html,log,pdf,png,jpg,jpeg,webp'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function failedResponse(Request $request, string $action, array $validated, AiAnalyzeException $exception): JsonResponse
    {
        Log::warning('AI Analyze request failed.', [
            'action' => $action,
            'error_code' => $exception->errorCode,
            'status_code' => $exception->statusCode,
        ]);

        AuditLogger::log(
            $action,
            $request,
            "AI Analyze request failed ({$exception->errorCode}).",
            null,
            [
                'project_id' => $validated['project_id'] ?? null,
                'session_id' => $validated['session_id'] ?? null,
                'mode' => $validated['mode'] ?? null,
                'outcome' => 'error',
                'status_code' => $exception->statusCode,
                'error_code' => $exception->errorCode,
            ],
        );

        return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
    }
}
