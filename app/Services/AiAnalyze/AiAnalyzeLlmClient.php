<?php

namespace App\Services\AiAnalyze;

use App\Exceptions\AiAnalyzeException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;

class AiAnalyzeLlmClient
{
    public function __construct(private AiAnalyzeOutputValidator $validator) {}

    /**
     * @param  array<int, array{role: string, parts: array<int, array<string, mixed>>}>  $contents
     * @param  array<int, string>  $allowedPolicyIds
     * @return array<string, mixed>
     */
    public function generate(
        string $apiKey,
        string $systemPrompt,
        array $contents,
        string $mode,
        array $allowedPolicyIds,
    ): array {
        $apiKey = trim($apiKey);
        if ($apiKey === '') {
            throw new AiAnalyzeException(
                'Add your Gemini API key to run analysis.',
                400,
                'missing_api_key'
            );
        }

        $modelCandidates = array_merge(
            [(string) config('services.gemini.model', 'gemini-3.5-flash-lite')],
            (array) config('services.gemini.fallback_models', [])
        );
        $models = array_values(array_unique(array_filter(
            array_map(static fn ($model): string => trim((string) $model), $modelCandidates),
            static fn (string $model): bool => $model !== ''
        )));

        $timeout = (int) config('services.gemini.timeout', 60);
        $connectTimeout = (int) config('services.gemini.connect_timeout', 10);
        $timedOut = false;
        $invalidOutput = false;
        $lastStatus = null;
        $allModelsBusy = true;

        foreach ($models as $model) {
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
                .rawurlencode($model)
                .':generateContent';
            $response = null;

            for ($attempt = 0; $attempt < 2; $attempt++) {
                try {
                    $response = Http::withHeaders(['x-goog-api-key' => $apiKey])
                        ->timeout($timeout)
                        ->connectTimeout($connectTimeout)
                        ->post($url, [
                            'systemInstruction' => [
                                'parts' => [['text' => $systemPrompt]],
                            ],
                            'contents' => $contents,
                            'generationConfig' => [
                                'responseMimeType' => 'application/json',
                                'responseSchema' => $this->responseSchema($mode),
                                'temperature' => $mode === AiAnalyzeOutputValidator::MODE_DISCUSS ? 0.4 : 0.1,
                            ],
                        ]);
                } catch (ConnectionException $exception) {
                    $requestTimedOut = preg_match('/timed?\s*out|timeout/i', $exception->getMessage()) === 1;
                    Log::warning('Gemini AI Analyze request connection failed.', [
                        'model' => $model,
                        'timed_out' => $requestTimedOut,
                    ]);

                    if ($requestTimedOut) {
                        $timedOut = true;
                    }

                    $allModelsBusy = false;
                    break;
                } catch (JsonException $exception) {
                    Log::error('Unable to prepare the Gemini AI Analyze request.', [
                        'error' => $exception->getMessage(),
                    ]);
                    throw new AiAnalyzeException(
                        'Unable to prepare the AI Analyze request.',
                        502,
                        'request_encoding_failed'
                    );
                }

                if ($response->status() !== 503 || $attempt === 1) {
                    break;
                }

                sleep(1);
            }

            if ($response === null) {
                continue;
            }

            if (! $response->successful()) {
                $lastStatus = $response->status();
                Log::warning('Gemini API rejected the AI Analyze request.', [
                    'model' => $model,
                    'status' => $lastStatus,
                ]);

                if ($lastStatus !== 503) {
                    $allModelsBusy = false;
                }

                if (in_array($lastStatus, [400, 401, 403], true)) {
                    throw new AiAnalyzeException(
                        'Invalid or unauthorized Gemini API key. Please check your key in Google AI Studio.',
                        $lastStatus,
                        'provider_auth_failed'
                    );
                }

                if ($lastStatus === 429) {
                    throw new AiAnalyzeException(
                        'Gemini API quota or rate limit reached for this key. Please wait a moment or try another key.',
                        429,
                        'provider_rate_limited'
                    );
                }

                continue;
            }

            $text = $response->json('candidates.0.content.parts.0.text');
            if (! is_string($text)) {
                $invalidOutput = true;
                Log::warning('Gemini returned no AI Analyze content.', ['model' => $model]);

                continue;
            }

            try {
                $decoded = json_decode($this->stripCodeFences($text), true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                $invalidOutput = true;
                Log::warning('Gemini returned malformed AI Analyze JSON.', [
                    'model' => $model,
                    'error' => $exception->getMessage(),
                ]);

                continue;
            }

            try {
                return $this->validator->validate($mode, $decoded, $allowedPolicyIds);
            } catch (AiAnalyzeException $exception) {
                $invalidOutput = true;
                Log::warning('Gemini returned AI Analyze JSON that failed schema validation.', [
                    'model' => $model,
                    'error_code' => $exception->errorCode,
                ]);

                continue;
            }
        }

        if ($timedOut) {
            throw new AiAnalyzeException('AI provider request timed out.', 504, 'provider_timeout');
        }

        if ($invalidOutput) {
            throw new AiAnalyzeException('AI returned invalid JSON output.', 422, 'invalid_output');
        }

        if ($lastStatus === 503 && $allModelsBusy) {
            throw new AiAnalyzeException(
                'AI provider is temporarily busy. Please try again in a few seconds.',
                503,
                'provider_busy'
            );
        }

        if ($lastStatus !== null) {
            throw new AiAnalyzeException(
                "AI provider request failed with HTTP status {$lastStatus}.",
                502,
                'provider_error'
            );
        }

        throw new AiAnalyzeException('AI provider could not complete the request.', 502, 'provider_error');
    }

    private function stripCodeFences(string $text): string
    {
        $trimmed = trim($text);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $trimmed, $matches) === 1) {
            return $matches[1];
        }

        return $trimmed;
    }

    /**
     * @return array<string, mixed>
     */
    private function responseSchema(string $mode): array
    {
        if ($mode === AiAnalyzeOutputValidator::MODE_DISCUSS) {
            return [
                'type' => 'OBJECT',
                'properties' => [
                    'status' => ['type' => 'STRING', 'enum' => ['ok', 'out_of_scope']],
                    'message' => ['type' => 'STRING'],
                    'answer' => ['type' => 'STRING'],
                    'summary' => ['type' => 'STRING'],
                    'clarifications' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                    'knowledge_ids' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                ],
                'required' => ['status'],
            ];
        }

        if ($mode === AiAnalyzeOutputValidator::MODE_REQUIREMENT) {
            return [
                'type' => 'OBJECT',
                'properties' => [
                    'status' => ['type' => 'STRING', 'enum' => ['ok', 'out_of_scope']],
                    'message' => ['type' => 'STRING'],
                    'summary' => ['type' => 'STRING'],
                    'requirement' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'title' => ['type' => 'STRING'],
                            'background' => ['type' => 'STRING'],
                            'objective' => ['type' => 'STRING'],
                            'scope' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                            'functional_requirements' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                            'non_functional_requirements' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                            'acceptance_criteria' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                            'assumptions' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                            'open_questions' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                            'priority' => [
                                'type' => 'STRING',
                                'enum' => ['low', 'medium', 'high', 'critical'],
                            ],
                            'knowledge_ids' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                        ],
                        'required' => [
                            'title',
                            'background',
                            'objective',
                            'scope',
                            'functional_requirements',
                            'non_functional_requirements',
                            'acceptance_criteria',
                            'assumptions',
                            'open_questions',
                            'priority',
                            'knowledge_ids',
                        ],
                    ],
                    'next_actions' => [
                        'type' => 'ARRAY',
                        'items' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'label' => ['type' => 'STRING'],
                                'follow_up_prompt' => ['type' => 'STRING'],
                            ],
                            'required' => ['label', 'follow_up_prompt'],
                        ],
                    ],
                    'text' => ['type' => 'STRING'],
                ],
                'required' => ['status'],
            ];
        }

        if ($mode === AiAnalyzeOutputValidator::MODE_GENERATE) {
            return [
                'type' => 'OBJECT',
                'properties' => [
                    'status' => ['type' => 'STRING', 'enum' => ['ok', 'out_of_scope']],
                    'message' => ['type' => 'STRING'],
                    'summary' => ['type' => 'STRING'],
                    'prompt' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'role' => ['type' => 'STRING'],
                            'policy_lock' => [
                                'type' => 'ARRAY',
                                'items' => [
                                    'type' => 'OBJECT',
                                    'properties' => [
                                        'policy_id' => ['type' => 'STRING'],
                                        'rule' => ['type' => 'STRING'],
                                    ],
                                    'required' => ['policy_id', 'rule'],
                                ],
                            ],
                            'context' => ['type' => 'STRING'],
                            'instructions' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                            'edge_cases' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                            'forbidden' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                            'acceptance_criteria' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                            'output_format' => ['type' => 'STRING'],
                        ],
                        'required' => [
                            'role',
                            'policy_lock',
                            'context',
                            'instructions',
                            'edge_cases',
                            'forbidden',
                            'acceptance_criteria',
                            'output_format',
                        ],
                    ],
                    'next_actions' => [
                        'type' => 'ARRAY',
                        'items' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'label' => ['type' => 'STRING'],
                                'follow_up_prompt' => ['type' => 'STRING'],
                            ],
                            'required' => ['label', 'follow_up_prompt'],
                        ],
                    ],
                    'text' => ['type' => 'STRING'],
                ],
                'required' => ['status'],
            ];
        }

        return [
            'type' => 'OBJECT',
            'properties' => [
                'status' => ['type' => 'STRING', 'enum' => ['ok', 'out_of_scope']],
                'message' => ['type' => 'STRING'],
                'summary' => ['type' => 'STRING'],
                'issues' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'id' => ['type' => 'STRING'],
                            'title' => ['type' => 'STRING'],
                            'severity' => [
                                'type' => 'STRING',
                                'enum' => ['critical', 'high', 'medium', 'low'],
                            ],
                            'policy_ids' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                            'affected' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                            'root_cause' => ['type' => 'STRING'],
                            'solution' => ['type' => 'STRING'],
                            'fix_snippet' => ['type' => 'STRING'],
                        ],
                        'required' => [
                            'id',
                            'title',
                            'severity',
                            'policy_ids',
                            'affected',
                            'root_cause',
                            'solution',
                            'fix_snippet',
                        ],
                    ],
                ],
                'observations' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                'text' => ['type' => 'STRING'],
            ],
            'required' => ['status'],
        ];
    }
}
