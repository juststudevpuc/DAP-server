<?php

namespace App\Http\Controllers;

use App\Exceptions\DocRequirementAiGenerationException;
use App\Models\DocRequirement;
use App\Services\DocRequirementAiService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DocRequirementController extends Controller
{
    public function aiGenerate(Request $request, DocRequirementAiService $service): JsonResponse
    {
        $input = $request->validate([
            'prompt' => ['required', 'string', 'min:5', 'max:5000'],
            'language' => ['nullable', 'string', 'in:auto,en,km'],
            'company' => ['sometimes', 'nullable', 'string', 'max:255'],
            'business_type' => ['sometimes', 'nullable', 'string', 'max:255'],
            'package' => ['sometimes', 'nullable', 'string', 'max:255'],
            'request_name' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        $input['language'] = $input['language'] ?? 'auto';
        $apiKey = trim((string) $request->header('X-Gemini-Api-Key'));

        try {
            return response()->json($service->generate($input, $apiKey !== '' ? $apiKey : null));
        } catch (DocRequirementAiGenerationException $exception) {
            Log::error('Gemini doc requirement generation failed.', [
                'status' => $exception->statusCode,
            ]);

            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
        }
    }

    public function index(Request $request): JsonResponse
    {
        $search = $request->query('search');
        $search = is_string($search) ? trim($search) : '';

        $requirements = $request->user()
            ->docRequirements()
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $pattern = "%{$search}%";
                    $query->where('company', 'like', $pattern)
                        ->orWhere('code', 'like', $pattern)
                        ->orWhere('request_name', 'like', $pattern);
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return response()->json($requirements);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules(true));
        $requirement = $request->user()->docRequirements()->create($validated);

        return response()->json($requirement, 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json($request->user()->docRequirements()->findOrFail($id));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $requirement = $request->user()->docRequirements()->findOrFail($id);
        $requirement->update($request->validate($this->rules(false)));

        return response()->json($requirement->refresh());
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $request->user()->docRequirements()->findOrFail($id)->delete();

        return response()->json(null, 204);
    }

    public function sendTelegram(Request $request, ?int $id = null): JsonResponse
    {
        if ($id !== null) {
            $requirement = $request->user()->docRequirements()->findOrFail($id);
        } else {
            $requirement = new DocRequirement($request->validate($this->rules(true)));
        }

        $botToken = config('services.telegram.bot_token');
        if (! is_string($botToken) || trim($botToken) === '') {
            return response()->json([
                'success' => false,
                'message' => 'Telegram bot is not configured.',
            ], 503);
        }

        $chatId = $request->user()->telegram_chat_id ?: config('services.telegram.chat_id');
        if (! is_string($chatId) || trim($chatId) === '') {
            return response()->json([
                'success' => false,
                'message' => 'Please connect your Telegram account first.',
            ], 403);
        }

        $message = $this->telegramMessage($requirement);

        try {
            $response = Http::timeout(15)->post(
                "https://api.telegram.org/bot{$botToken}/sendMessage",
                [
                    'chat_id' => $chatId,
                    'text' => $message,
                ]
            );
        } catch (ConnectionException) {
            return response()->json([
                'success' => false,
                'message' => 'Unable to connect to Telegram. Please try again.',
            ], 502);
        }

        if (! $response->successful() || $response->json('ok') !== true) {
            return response()->json([
                'success' => false,
                'message' => 'Telegram could not send this requirement.',
            ], 502);
        }

        return response()->json([
            'success' => true,
            'message' => 'Requirement sent to Telegram.',
        ]);
    }

    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes|required';

        return [
            'company' => [$required, 'string', 'max:255'],
            'business_type' => ['sometimes', 'nullable', 'string', 'max:255'],
            'code' => ['sometimes', 'nullable', 'string', 'max:255'],
            'package' => ['sometimes', 'nullable', 'string', 'max:255'],
            'request_name' => [$required, 'string', 'max:255'],
            'position' => ['sometimes', 'nullable', 'string', 'max:255'],
            'request_date' => ['sometimes', 'nullable', 'date'],
            'salesperson' => ['sometimes', 'nullable', 'string', 'max:255'],
            'usage' => ['sometimes', 'string', 'max:255'],
            'important' => ['sometimes', 'nullable', 'string', 'max:255'],
            'requirement_summary' => ['sometimes', 'nullable', 'string'],
            'impact_of_requirement' => ['sometimes', 'nullable', 'string'],
            'purpose' => ['sometimes', 'nullable', 'string'],
            'proposed_solution' => ['sometimes', 'nullable', 'string'],
            'prepared_by_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'prepared_by_date' => ['sometimes', 'nullable', 'string', 'max:255'],
            'confirmed_by_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'confirmed_by_date' => ['sometimes', 'nullable', 'string', 'max:255'],
            'checked_by_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'checked_by_date' => ['sometimes', 'nullable', 'string', 'max:255'],
            'approved_by_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'approved_by_date' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'in:draft,confirmed,approved'],
        ];
    }

    private function telegramMessage(DocRequirement $requirement): string
    {
        $fields = [
            'Company' => $requirement->company,
            'Business Type' => $requirement->business_type,
            'Code' => $requirement->code,
            'Package' => $requirement->package,
            'Request Name' => $requirement->request_name,
            'Position' => $requirement->position,
            'Request Date' => $requirement->request_date?->format('Y-m-d'),
            'Salesperson' => $requirement->salesperson,
            'Usage' => $requirement->usage,
            'Important' => $requirement->important,
            'Requirement Summary' => $requirement->requirement_summary,
            'Impact of Requirement' => $requirement->impact_of_requirement,
            'Purpose' => $requirement->purpose,
            'Proposed Solution' => $requirement->proposed_solution,
            'Prepared By' => $requirement->prepared_by_name,
            'Prepared Date' => $requirement->prepared_by_date,
            'Confirmed By' => $requirement->confirmed_by_name,
            'Confirmed Date' => $requirement->confirmed_by_date,
            'Checked By' => $requirement->checked_by_name,
            'Checked Date' => $requirement->checked_by_date,
            'Approved By' => $requirement->approved_by_name,
            'Approved Date' => $requirement->approved_by_date,
            'Status' => $requirement->status,
        ];
        $lines = ['Doc Requirement'];

        foreach ($fields as $label => $value) {
            if ($value !== null && $value !== '') {
                $lines[] = "{$label}: {$value}";
            }
        }

        $message = implode("\n", $lines);

        return mb_strlen($message) > 4000
            ? mb_substr($message, 0, 3988)."\n[truncated]"
            : $message;
    }
}
