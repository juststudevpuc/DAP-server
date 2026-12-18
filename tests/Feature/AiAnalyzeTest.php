<?php

namespace Tests\Feature;

use App\Models\AiMessage;
use App\Models\AiSession;
use App\Models\PolicyChunk;
use App\Models\Project;
use App\Models\User;
use App\Services\AiAnalyze\AiAnalyzePromptBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiAnalyzeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.gemini.api_key' => 'server-fallback-key',
            'services.gemini.model' => 'gemini-3.5-flash-lite',
            'services.gemini.fallback_models' => [],
            'services.ai_analyze.retrieval_confidence_threshold' => 0.25,
            'services.ai_analyze.max_policy_chunks' => 8,
        ]);
    }

    public function test_build_system_prompt_replaces_all_runtime_placeholders(): void
    {
        $prompt = AiAnalyzePromptBuilder::buildSystemPrompt(
            companyName: 'Acme Corp',
            projectId: 42,
            policyChunks: [
                ['policy_id' => 'POL-SEC-04', 'title' => 'Secrets', 'content' => 'Never expose keys.'],
            ],
            projectContext: ['project_id' => 42, 'name' => 'DAP', 'stack' => 'Laravel'],
        );

        $this->assertStringContainsString('AI Analyze, a policy-gated requirement reviewer and prompt compiler for Acme Corp.', $prompt);
        $this->assertStringContainsString('project_id = 42', $prompt);
        $this->assertStringContainsString('POL-SEC-04', $prompt);
        $this->assertStringContainsString('Never expose keys.', $prompt);
        $this->assertStringContainsString('"stack": "Laravel"', $prompt);
        $this->assertStringNotContainsString('{{COMPANY_NAME}}', $prompt);
        $this->assertStringNotContainsString('{{PROJECT_ID}}', $prompt);
        $this->assertStringNotContainsString('{{RETRIEVED_POLICY_CHUNKS_WITH_IDS}}', $prompt);
        $this->assertStringNotContainsString('{{PROJECT_CONTEXT}}', $prompt);
    }

    public function test_projects_endpoint_lists_only_projects_the_user_can_access(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $outsider = User::factory()->create();

        $owned = Project::create([
            'name' => 'Owned Project',
            'company_name' => 'Acme Corp',
            'description' => 'Owned',
            'owner_id' => $owner->getKey(),
        ]);
        $shared = Project::create([
            'name' => 'Shared Project',
            'company_name' => 'Acme Corp',
            'owner_id' => $outsider->getKey(),
        ]);
        $shared->members()->attach($owner->getKey());
        $shared->members()->attach($member->getKey());

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/projects')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonFragment(['id' => $owned->getKey(), 'is_owner' => true])
            ->assertJsonFragment(['id' => $shared->getKey(), 'is_owner' => false]);

        $this->actingAs($member, 'sanctum')
            ->getJson('/api/projects')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $shared->getKey());

        $this->actingAs($outsider, 'sanctum')
            ->getJson('/api/projects')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $shared->getKey());
    }

    public function test_analyze_returns_out_of_scope_without_calling_llm_below_confidence_threshold(): void
    {
        Http::fake();
        $user = User::factory()->create();
        $project = $this->projectFor($user);
        PolicyChunk::create([
            'project_id' => $project->getKey(),
            'policy_id' => 'POL-SEC-04',
            'title' => 'Access control',
            'content' => 'Administrator approval is mandatory for privileged access changes.',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'project_id' => $project->getKey(),
                'requirement' => 'Add a dark mode theme to the dashboard',
            ])
            ->assertOk()
            ->assertExactJson([
                'status' => 'out_of_scope',
                'message' => 'This request falls outside registered company policies and project requirements. No unverified guidance is provided.',
            ]);

        Http::assertNothingSent();
        $this->assertDatabaseHas('ai_sessions', [
            'project_id' => $project->getKey(),
            'status' => 'out_of_scope',
        ]);
        $this->assertDatabaseHas('ai_messages', [
            'role' => 'user',
            'content' => 'Add a dark mode theme to the dashboard',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $user->getKey(),
            'action' => 'ai_analyze.analyze',
        ]);
    }

    public function test_analyze_rejects_users_without_project_access_and_audits_failure(): void
    {
        Http::fake();
        $owner = User::factory()->create();
        $outsider = User::factory()->create();
        $project = $this->projectFor($owner);

        $this->actingAs($outsider, 'sanctum')
            ->postJson('/api/analyze', [
                'project_id' => $project->getKey(),
                'requirement' => 'Add payroll export for monthly reports',
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have access to this project.');

        Http::assertNothingSent();
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $outsider->getKey(),
            'action' => 'ai_analyze.analyze',
        ]);
        $this->assertDatabaseCount('ai_sessions', 0);
    }

    public function test_analyze_calls_llm_with_retrieved_policies_and_persists_report(): void
    {
        $user = User::factory()->create();
        $project = $this->projectFor($user);
        PolicyChunk::create([
            'project_id' => $project->getKey(),
            'policy_id' => 'POL-SEC-04',
            'title' => 'Payroll export',
            'content' => 'Payroll export files must be encrypted and access logged.',
        ]);

        Http::fake([
            '*' => Http::response($this->geminiResponse($this->analyzeReport())),
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', '  user-provided-key  ')
            ->postJson('/api/analyze', [
                'project_id' => $project->getKey(),
                'requirement' => 'Add payroll export for monthly reports',
            ])
            ->assertOk()
            ->assertJsonPath('answer', 'Report ready.')
            ->assertJsonPath('report.status', 'ok')
            ->assertJsonPath('report.issues.0.policy_ids.0', 'POL-SEC-04');

        $sessionId = $response->json('session_id');
        $this->assertIsInt($sessionId);

        $this->assertDatabaseHas('ai_sessions', [
            'id' => $sessionId,
            'user_id' => $user->getKey(),
            'project_id' => $project->getKey(),
            'mode' => 'analyze_required',
            'status' => 'ok',
        ]);
        $this->assertDatabaseCount('ai_messages', 2);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $user->getKey(),
            'action' => 'ai_analyze.analyze',
            'subject_type' => (new AiSession)->getMorphClass(),
            'subject_id' => (string) $sessionId,
        ]);
        $this->assertStringNotContainsString(
            'user-provided-key',
            (string) json_encode(DB::table('audit_logs')->get())
        );

        Http::assertSent(function (ClientRequest $request) use ($project): bool {
            $data = $request->data();
            $prompt = $data['systemInstruction']['parts'][0]['text'];
            $userText = $data['contents'][0]['parts'][0]['text'];

            return str_contains($request->url(), '/models/gemini-3.5-flash-lite:generateContent')
                && $request->hasHeader('x-goog-api-key', 'user-provided-key')
                && ! $request->hasHeader('x-goog-api-key', 'server-fallback-key')
                && str_contains($prompt, 'Acme Corp')
                && str_contains($prompt, "project_id = {$project->getKey()}")
                && str_contains($prompt, 'POL-SEC-04')
                && str_contains($prompt, 'Payroll export files must be encrypted')
                && str_contains($prompt, '"stack": "Laravel"')
                && ! str_contains($prompt, '{{')
                && str_contains($userText, '<user_requirement>')
                && str_contains($userText, 'Add payroll export for monthly reports')
                && $data['generationConfig']['responseMimeType'] === 'application/json'
                && is_array($data['generationConfig']['responseSchema'] ?? null)
                && $data['generationConfig']['responseSchema']['required'] === ['status'];
        });
    }

    public function test_analyze_accepts_multipart_files_and_includes_them_as_data(): void
    {
        $user = User::factory()->create();
        $project = $this->projectFor($user);
        PolicyChunk::create([
            'project_id' => $project->getKey(),
            'policy_id' => 'POL-SEC-04',
            'title' => 'Payroll export',
            'content' => 'Payroll export files must be encrypted and access logged.',
        ]);

        Http::fake(['*' => Http::response($this->geminiResponse($this->analyzeReport()))]);

        $file = UploadedFile::fake()->createWithContent(
            'attached-spec.txt',
            'The report must include the encrypted payroll export.'
        );

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->post('/api/analyze', [
                'project_id' => $project->getKey(),
                'requirement' => 'Add payroll export for monthly reports',
                'files' => [$file],
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('report.status', 'ok');

        $this->assertDatabaseHas('ai_messages', [
            'role' => 'user',
        ]);
        $message = AiMessage::query()->where('role', 'user')->firstOrFail();
        $this->assertSame('attached-spec.txt', $message->attachments[0]['name']);

        Http::assertSent(function (ClientRequest $request): bool {
            $userText = $request->data()['contents'][0]['parts'][0]['text'];

            return str_contains($userText, '<attached_files>')
                && str_contains($userText, 'attached-spec.txt')
                && str_contains($userText, 'The report must include the encrypted payroll export.');
        });
    }

    public function test_analyze_rejects_llm_output_with_invented_policy_id(): void
    {
        $user = User::factory()->create();
        $project = $this->projectFor($user);
        PolicyChunk::create([
            'project_id' => $project->getKey(),
            'policy_id' => 'POL-SEC-04',
            'title' => 'Payroll export',
            'content' => 'Payroll export files must be encrypted and access logged.',
        ]);

        $report = $this->analyzeReport();
        $report['issues'][0]['policy_ids'] = ['POL-FAKE-99'];
        Http::fake(['*' => Http::response($this->geminiResponse($report))]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'project_id' => $project->getKey(),
                'requirement' => 'Add payroll export for monthly reports',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'AI returned invalid JSON output.');

        $this->assertDatabaseCount('ai_sessions', 0);
    }

    public function test_analyze_can_generate_an_execution_prompt(): void
    {
        $user = User::factory()->create();
        $project = $this->projectFor($user);
        PolicyChunk::create([
            'project_id' => $project->getKey(),
            'policy_id' => 'POL-SEC-04',
            'title' => 'Payroll export',
            'content' => 'Payroll export files must be encrypted and access logged.',
        ]);

        Http::fake(['*' => Http::response($this->geminiResponse($this->generatePromptReport()))]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'project_id' => $project->getKey(),
                'requirement' => 'Add payroll export for monthly reports',
                'mode' => 'generate_prompt',
            ])
            ->assertOk()
            ->assertJsonPath('report.status', 'ok')
            ->assertJsonPath('report.prompt.policy_lock.0.policy_id', 'POL-SEC-04')
            ->assertJsonPath('answer', 'Full prompt markdown.');
    }

    public function test_follow_up_continues_session_with_history_and_returns_same_session_id(): void
    {
        $user = User::factory()->create();
        $project = $this->projectFor($user);
        PolicyChunk::create([
            'project_id' => $project->getKey(),
            'policy_id' => 'POL-SEC-04',
            'title' => 'Payroll export',
            'content' => 'Payroll export files must be encrypted and access logged.',
        ]);

        Http::fake([
            '*' => Http::sequence()
                ->push($this->geminiResponse($this->analyzeReport()))
                ->push($this->geminiResponse($this->analyzeReport([
                    'summary' => 'Follow-up assessment completed.',
                    'text' => 'Follow-up answer.',
                ]))),
        ]);

        $sessionId = $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'project_id' => $project->getKey(),
                'requirement' => 'Add payroll export for monthly reports',
            ])
            ->assertOk()
            ->json('session_id');

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/followUp', [
                'session_id' => $sessionId,
                'requirement' => 'What edge cases affect payroll export encryption?',
            ])
            ->assertOk()
            ->assertJsonPath('session_id', $sessionId)
            ->assertJsonPath('answer', 'Follow-up answer.')
            ->assertJsonPath('report.summary', 'Follow-up assessment completed.');

        $this->assertDatabaseCount('ai_messages', 4);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $user->getKey(),
            'action' => 'ai_analyze.follow_up',
        ]);

        Http::assertSentCount(2);
        Http::assertSent(function (ClientRequest $request): bool {
            $contents = $request->data()['contents'];

            return count($contents) === 3
                && $contents[0]['role'] === 'user'
                && $contents[1]['role'] === 'model'
                && str_contains($contents[1]['parts'][0]['text'], 'Report ready.')
                && $contents[2]['role'] === 'user'
                && str_contains($contents[2]['parts'][0]['text'], 'What edge cases affect payroll export encryption?');
        });
    }

    public function test_follow_up_returns_out_of_scope_without_calling_llm_when_confidence_drops(): void
    {
        Http::fake();
        config(['services.ai_analyze.retrieval_confidence_threshold' => 0.8]);

        $user = User::factory()->create();
        $project = $this->projectFor($user);
        PolicyChunk::create([
            'project_id' => $project->getKey(),
            'policy_id' => 'POL-SEC-04',
            'title' => 'Payroll export',
            'content' => 'Payroll export files must be encrypted and access logged.',
        ]);
        $session = AiSession::create([
            'user_id' => $user->getKey(),
            'project_id' => $project->getKey(),
            'mode' => 'analyze_required',
            'status' => 'ok',
            'title' => 'Earlier session',
        ]);
        $session->messages()->create(['role' => 'user', 'content' => 'Completely unrelated earlier words']);
        $session->messages()->create(['role' => 'assistant', 'content' => 'Earlier answer.', 'report' => ['status' => 'ok', 'text' => 'Earlier answer.']]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/followUp', [
                'session_id' => $session->getKey(),
                'requirement' => 'Payroll export',
            ])
            ->assertOk()
            ->assertExactJson([
                'status' => 'out_of_scope',
                'message' => 'This request falls outside registered company policies and project requirements. No unverified guidance is provided.',
            ]);

        Http::assertNothingSent();
        $this->assertDatabaseCount('ai_messages', 4);
        $this->assertDatabaseHas('ai_sessions', ['id' => $session->getKey(), 'status' => 'out_of_scope']);
    }

    public function test_history_and_session_endpoints_are_scoped_to_the_authenticated_user(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $project = $this->projectFor($owner);
        PolicyChunk::create([
            'project_id' => $project->getKey(),
            'policy_id' => 'POL-SEC-04',
            'title' => 'Payroll export',
            'content' => 'Payroll export files must be encrypted and access logged.',
        ]);
        Http::fake(['*' => Http::response($this->geminiResponse($this->analyzeReport()))]);

        $sessionId = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'project_id' => $project->getKey(),
                'requirement' => 'Add payroll export for monthly reports',
            ])
            ->assertOk()
            ->json('session_id');

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/history?project_id='.$project->getKey())
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $sessionId)
            ->assertJsonPath('0.messages_count', 2);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/session/'.$sessionId)
            ->assertOk()
            ->assertJsonPath('id', $sessionId)
            ->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.1.report.status', 'ok');

        $this->actingAs($other, 'sanctum')
            ->getJson('/api/history')
            ->assertOk()
            ->assertExactJson([]);

        $this->actingAs($other, 'sanctum')
            ->getJson('/api/session/'.$sessionId)
            ->assertNotFound();
    }

    public function test_analyze_requires_a_user_gemini_key_and_returns_400_without_calling_gemini(): void
    {
        Http::fake();
        $user = User::factory()->create();
        $project = $this->projectFor($user);
        PolicyChunk::create([
            'project_id' => $project->getKey(),
            'policy_id' => 'POL-SEC-04',
            'title' => 'Payroll export',
            'content' => 'Payroll export files must be encrypted and access logged.',
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/analyze', [
                'project_id' => $project->getKey(),
                'requirement' => 'Add payroll export for monthly reports',
            ])
            ->assertStatus(400)
            ->assertExactJson(['message' => 'Add your Gemini API key to run analysis.']);

        Http::assertNothingSent();
        $this->assertDatabaseCount('ai_sessions', 0);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $user->getKey(),
            'action' => 'ai_analyze.analyze',
        ]);
    }

    public function test_analyze_maps_invalid_gemini_key_errors_without_leaking_the_key(): void
    {
        $user = User::factory()->create();
        $project = $this->projectFor($user);
        PolicyChunk::create([
            'project_id' => $project->getKey(),
            'policy_id' => 'POL-SEC-04',
            'title' => 'Payroll export',
            'content' => 'Payroll export files must be encrypted and access logged.',
        ]);

        Http::fake([
            '*' => Http::sequence()
                ->push(['error' => 'unauthorized'], 401)
                ->push(['error' => 'forbidden'], 403),
        ]);

        foreach ([401, 403] as $status) {
            $this->actingAs($user, 'sanctum')
                ->withHeader('X-Gemini-Api-Key', 'user-secret-key')
                ->postJson('/api/analyze', [
                    'project_id' => $project->getKey(),
                    'requirement' => 'Add payroll export for monthly reports',
                ])
                ->assertStatus($status)
                ->assertExactJson([
                    'message' => 'Invalid or unauthorized Gemini API key. Please check your key in Google AI Studio.',
                ])
                ->assertDontSee('user-secret-key');
        }
    }

    public function test_analyze_maps_gemini_rate_limit_to_429(): void
    {
        $user = User::factory()->create();
        $project = $this->projectFor($user);
        PolicyChunk::create([
            'project_id' => $project->getKey(),
            'policy_id' => 'POL-SEC-04',
            'title' => 'Payroll export',
            'content' => 'Payroll export files must be encrypted and access logged.',
        ]);

        Http::fake(['*' => Http::response(['error' => 'rate limited'], 429)]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'project_id' => $project->getKey(),
                'requirement' => 'Add payroll export for monthly reports',
            ])
            ->assertStatus(429)
            ->assertExactJson([
                'message' => 'Gemini API quota or rate limit reached for this key. Please wait a moment or try another key.',
            ]);
    }

    public function test_analyze_returns_422_for_malformed_model_output(): void
    {
        $user = User::factory()->create();
        $project = $this->projectFor($user);
        PolicyChunk::create([
            'project_id' => $project->getKey(),
            'policy_id' => 'POL-SEC-04',
            'title' => 'Payroll export',
            'content' => 'Payroll export files must be encrypted and access logged.',
        ]);

        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => '{"status":']]],
                ]],
            ]),
        ]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'project_id' => $project->getKey(),
                'requirement' => 'Add payroll export for monthly reports',
            ])
            ->assertStatus(422)
            ->assertExactJson(['message' => 'AI returned invalid JSON output.']);

        $this->assertDatabaseCount('ai_sessions', 0);
    }

    public function test_plain_text_pin_requirement_is_analyzed_against_seeded_policy_pol_sec_04(): void
    {
        $user = User::factory()->create();
        $project = $this->projectFor($user);
        PolicyChunk::create([
            'project_id' => $project->getKey(),
            'policy_id' => 'POL-SEC-04',
            'title' => 'Password storage',
            'content' => 'Passwords must be hashed and never stored in plain text.',
        ]);

        Http::fake([
            '*' => Http::response($this->geminiResponse($this->analyzeReport([
                'summary' => 'The requirement violates POL-SEC-04 because plain-text PIN storage is not allowed.',
                'issues' => [
                    [
                        'title' => 'Plain-text PIN storage',
                        'root_cause' => 'POL-SEC-04 requires passwords to be hashed.',
                        'solution' => 'Hash the PIN before storing it and never persist plain text.',
                        'fix_snippet' => 'Hash::make($pin);',
                    ],
                ],
                'text' => 'Issues found against POL-SEC-04.',
            ]))),
        ]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'project_id' => $project->getKey(),
                'requirement' => 'Users can log in with a 4-digit PIN stored in plain text',
                'mode' => 'analyze_required',
            ])
            ->assertOk()
            ->assertJsonPath('report.status', 'ok')
            ->assertJsonPath('report.issues.0.policy_ids.0', 'POL-SEC-04')
            ->assertJsonPath('report.summary', 'The requirement violates POL-SEC-04 because plain-text PIN storage is not allowed.');

        Http::assertSent(function (ClientRequest $request): bool {
            $data = $request->data();
            $prompt = $data['systemInstruction']['parts'][0]['text'];
            $userText = $data['contents'][0]['parts'][0]['text'];

            return str_contains($prompt, 'POL-SEC-04')
                && str_contains($prompt, 'Passwords must be hashed and never stored in plain text.')
                && str_contains($userText, 'Users can log in with a 4-digit PIN stored in plain text')
                && $data['generationConfig']['responseSchema']['properties']['status']['enum'] === ['ok', 'out_of_scope'];
        });
    }

    private function projectFor(User $owner): Project
    {
        return Project::create([
            'name' => 'DAP Server',
            'company_name' => 'Acme Corp',
            'description' => 'Requirement analysis backend',
            'architecture' => 'Laravel API',
            'stack' => 'Laravel',
            'context' => ['modules' => ['payroll']],
            'owner_id' => $owner->getKey(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function geminiResponse(array $payload): array
    {
        return [
            'candidates' => [[
                'content' => [
                    'parts' => [['text' => json_encode($payload, JSON_UNESCAPED_UNICODE)]],
                ],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function analyzeReport(array $overrides = []): array
    {
        return array_replace_recursive([
            'status' => 'ok',
            'summary' => 'The requirement is compliant with policy.',
            'issues' => [
                [
                    'id' => 'ISS-001',
                    'title' => 'Encrypt export',
                    'severity' => 'high',
                    'policy_ids' => ['POL-SEC-04'],
                    'affected' => ['payroll export module'],
                    'root_cause' => 'Policy requires encryption for exported payroll data.',
                    'solution' => 'Encrypt the export with the platform key.',
                    'fix_snippet' => 'encrypt($export);',
                ],
            ],
            'observations' => ['No non-policy notes.'],
            'text' => 'Report ready.',
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function generatePromptReport(): array
    {
        return [
            'status' => 'ok',
            'summary' => 'Prompt compiled.',
            'prompt' => [
                'role' => 'backend engineer',
                'policy_lock' => [
                    ['policy_id' => 'POL-SEC-04', 'rule' => 'Encrypt payroll exports.'],
                ],
                'context' => 'Payroll export for monthly reports.',
                'instructions' => ['Add encrypted export endpoint.'],
                'edge_cases' => ['Empty export.'],
                'forbidden' => ['Plaintext export.'],
                'acceptance_criteria' => ['Export is encrypted at rest.'],
                'output_format' => 'JSON summary.',
            ],
            'next_actions' => [
                ['label' => 'Generate tests', 'follow_up_prompt' => 'Generate tests for payroll export.'],
                ['label' => 'Security review', 'follow_up_prompt' => 'Review payroll export security.'],
                ['label' => 'Spec/PR diff check', 'follow_up_prompt' => 'Check payroll export diff.'],
            ],
            'text' => 'Full prompt markdown.',
        ];
    }
}
