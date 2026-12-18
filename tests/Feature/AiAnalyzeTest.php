<?php

namespace Tests\Feature;

use App\Models\AiMessage;
use App\Models\AiSession;
use App\Models\PolicyChunk;
use App\Models\Project;
use App\Models\User;
use App\Services\AiAnalyze\AiAnalyzePromptBuilder;
use App\Services\AiAnalyze\AiAnalyzeService;
use Database\Seeders\CheckinMeKnowledgeSeeder;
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
            'services.ai_analyze.default_mode' => 'discuss',
        ]);
    }

    public function test_build_system_prompt_replaces_all_runtime_placeholders(): void
    {
        $prompt = AiAnalyzePromptBuilder::buildSystemPrompt(
            userName: 'Dara',
            knowledgeChunks: [
                ['policy_id' => 'CM-WEEKLY-01', 'title' => 'Weekly plan', 'content' => 'Weeks start on Monday.'],
            ],
            context: ['product' => 'CheckinMe System'],
        );

        $this->assertStringContainsString('You are Solve AI', $prompt);
        $this->assertStringContainsString('Dara', $prompt);
        $this->assertStringContainsString('CM-WEEKLY-01', $prompt);
        $this->assertStringContainsString('Weeks start on Monday.', $prompt);
        $this->assertStringContainsString('"product": "CheckinMe System"', $prompt);
        $this->assertStringNotContainsString('{{USER_NAME}}', $prompt);
        $this->assertStringNotContainsString('{{KNOWLEDGE_CHUNKS}}', $prompt);
        $this->assertStringNotContainsString('{{CONTEXT}}', $prompt);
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
    }

    public function test_discuss_mode_greets_hi_without_project_and_persists_the_conversation(): void
    {
        $user = User::factory()->create(['name' => 'Dara']);
        Http::fake([
            '*' => Http::response($this->geminiResponse($this->discussReport([
                'answer' => 'Hi, nice to meet you, Dara! Welcome to Solve AI. Tell me about your CheckinMe concerns or ideas.',
            ]))),
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'requirement' => 'HI',
            ])
            ->assertOk()
            ->assertJsonPath('answer', 'Hi, nice to meet you, Dara! Welcome to Solve AI. Tell me about your CheckinMe concerns or ideas.')
            ->assertJsonPath('report.status', 'ok');

        $sessionId = $response->json('session_id');
        $this->assertIsInt($sessionId);
        $this->assertDatabaseHas('ai_sessions', [
            'id' => $sessionId,
            'user_id' => $user->getKey(),
            'project_id' => null,
            'mode' => 'discuss',
            'status' => 'ok',
        ]);
        $this->assertDatabaseCount('ai_messages', 2);

        Http::assertSent(function (ClientRequest $request): bool {
            $data = $request->data();
            $prompt = $data['systemInstruction']['parts'][0]['text'];
            $userText = $data['contents'][0]['parts'][0]['text'];

            return str_contains($prompt, 'You are Solve AI')
                && str_contains($prompt, 'Dara')
                && str_contains($userText, 'HI')
                && $data['generationConfig']['responseMimeType'] === 'application/json'
                && $data['generationConfig']['responseSchema']['properties']['answer']['type'] === 'STRING';
        });
    }

    public function test_feature_request_returns_clarification_questions(): void
    {
        $user = User::factory()->create();
        Http::fake([
            '*' => Http::response($this->geminiResponse($this->discussReport([
                'answer' => 'Leave management is not part of the verified CheckinMe knowledge yet. Let us clarify the need first.',
                'clarifications' => [
                    'Who will request leave: employees, managers, or HR?',
                    'What approval steps are required?',
                ],
            ]))),
        ]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'requirement' => 'I want to add leave management',
                'mode' => 'discuss',
            ])
            ->assertOk()
            ->assertJsonPath('report.clarifications.0', 'Who will request leave: employees, managers, or HR?')
            ->assertJsonPath('report.clarifications.1', 'What approval steps are required?');

        Http::assertSent(function (ClientRequest $request): bool {
            $prompt = $request->data()['systemInstruction']['parts'][0]['text'];

            return str_contains($prompt, 'ask 2-4 focused')
                && str_contains($prompt, 'Never invent features');
        });
    }

    public function test_discuss_mode_uses_verified_checkinme_knowledge(): void
    {
        $user = User::factory()->create();
        PolicyChunk::create([
            'project_id' => null,
            'policy_id' => 'CM-WEEKLY-01',
            'title' => 'Weekly action plan structure',
            'content' => 'A weekly action plan is stored per year, month, and week number and weeks start on Monday.',
        ]);

        Http::fake([
            '*' => Http::response($this->geminiResponse($this->discussReport([
                'answer' => 'Weekly plans are stored by year, month, and week number, and each week starts on Monday. [CM-WEEKLY-01]',
                'knowledge_ids' => ['CM-WEEKLY-01'],
            ]))),
        ]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'requirement' => 'How does the weekly action plan work?',
                'mode' => 'discuss',
            ])
            ->assertOk()
            ->assertJsonPath('report.knowledge_ids.0', 'CM-WEEKLY-01');

        Http::assertSent(function (ClientRequest $request): bool {
            $prompt = $request->data()['systemInstruction']['parts'][0]['text'];

            return str_contains($prompt, 'CM-WEEKLY-01')
                && str_contains($prompt, 'stored per year, month, and week number')
                && str_contains($prompt, 'weeks start on Monday');
        });
    }

    public function test_generate_requirement_mode_returns_a_structured_it_requirement(): void
    {
        $user = User::factory()->create();
        PolicyChunk::create([
            'project_id' => null,
            'policy_id' => 'CM-DOC-02',
            'title' => 'Requirement records and AI generation',
            'content' => 'Requirement requests can be created, viewed, edited, deleted, and searched by company code or request name.',
        ]);

        Http::fake(['*' => Http::response($this->geminiResponse($this->requirementReport()))]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'requirement' => 'Create an IT requirement for improving requirement search',
                'mode' => 'generate_requirement',
            ])
            ->assertOk()
            ->assertJsonPath('report.status', 'ok')
            ->assertJsonPath('report.requirement.title', 'Improve requirement request search')
            ->assertJsonPath('report.requirement.priority', 'high')
            ->assertJsonPath('report.requirement.functional_requirements.0', 'Search by company code and request name.')
            ->assertJsonPath('answer', 'IT requirement ready.');
    }

    public function test_analyze_returns_out_of_scope_without_calling_llm_below_confidence_threshold(): void
    {
        Http::fake();
        $user = User::factory()->create();
        PolicyChunk::create([
            'project_id' => null,
            'policy_id' => 'CM-DOC-01',
            'title' => 'Requirement form',
            'content' => 'The requirement form captures company, package, salesperson, and sign-offs.',
        ]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'requirement' => 'Add a dark mode theme to the dashboard',
                'mode' => 'analyze_required',
            ])
            ->assertOk()
            ->assertExactJson([
                'status' => 'out_of_scope',
                'message' => AiAnalyzeService::OUT_OF_SCOPE_MESSAGE,
            ]);

        Http::assertNothingSent();
        $this->assertDatabaseHas('ai_sessions', [
            'project_id' => null,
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

    public function test_analyze_calls_llm_with_retrieved_knowledge_and_persists_report(): void
    {
        $user = User::factory()->create(['name' => 'Dara']);
        PolicyChunk::create([
            'project_id' => null,
            'policy_id' => 'CM-DOC-01',
            'title' => 'Requirement request form fields',
            'content' => 'The requirement request form captures Company, Business Type, Code, Package, Request Name, Position, Request Date, Salesperson, Usage, and Important level.',
        ]);

        Http::fake([
            '*' => Http::response($this->geminiResponse($this->analyzeReport([
                'issues' => [
                    [
                        'policy_ids' => ['CM-DOC-01'],
                    ],
                ],
            ]))),
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', '  user-provided-key  ')
            ->postJson('/api/analyze', [
                'requirement' => 'Improve the requirement request form company and package fields',
                'mode' => 'analyze_required',
            ])
            ->assertOk()
            ->assertJsonPath('answer', 'Report ready.')
            ->assertJsonPath('report.status', 'ok')
            ->assertJsonPath('report.issues.0.policy_ids.0', 'CM-DOC-01');

        $sessionId = $response->json('session_id');
        $this->assertIsInt($sessionId);

        $this->assertDatabaseHas('ai_sessions', [
            'id' => $sessionId,
            'user_id' => $user->getKey(),
            'project_id' => null,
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

        Http::assertSent(function (ClientRequest $request): bool {
            $data = $request->data();
            $prompt = $data['systemInstruction']['parts'][0]['text'];
            $userText = $data['contents'][0]['parts'][0]['text'];

            return str_contains($request->url(), '/models/gemini-3.5-flash-lite:generateContent')
                && $request->hasHeader('x-goog-api-key', 'user-provided-key')
                && ! $request->hasHeader('x-goog-api-key', 'server-fallback-key')
                && str_contains($prompt, 'Dara')
                && str_contains($prompt, 'CM-DOC-01')
                && str_contains($prompt, 'The requirement request form captures Company')
                && str_contains($prompt, 'CheckinMe System')
                && ! str_contains($prompt, '{{')
                && str_contains($userText, '<user_requirement>')
                && str_contains($userText, 'Improve the requirement request form company and package fields')
                && $data['generationConfig']['responseMimeType'] === 'application/json'
                && is_array($data['generationConfig']['responseSchema'] ?? null)
                && $data['generationConfig']['responseSchema']['required'] === ['status'];
        });
    }

    public function test_analyze_accepts_multipart_files_and_includes_them_as_data(): void
    {
        $user = User::factory()->create();
        PolicyChunk::create([
            'project_id' => null,
            'policy_id' => 'CM-DOC-01',
            'title' => 'Requirement request form fields',
            'content' => 'The requirement request form captures Company, Business Type, Code, Package, and Request Name.',
        ]);

        Http::fake(['*' => Http::response($this->geminiResponse($this->analyzeReport([
            'issues' => [['policy_ids' => ['CM-DOC-01']]],
        ])))]);

        $file = UploadedFile::fake()->createWithContent(
            'attached-spec.txt',
            'The report must include the encrypted payroll export.'
        );

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->post('/api/analyze', [
                'requirement' => 'Improve the requirement request form company and package fields',
                'mode' => 'analyze_required',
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

    public function test_analyze_rejects_llm_output_with_invented_knowledge_id(): void
    {
        $user = User::factory()->create();
        PolicyChunk::create([
            'project_id' => null,
            'policy_id' => 'CM-DOC-01',
            'title' => 'Requirement request form fields',
            'content' => 'The requirement request form captures Company, Business Type, Code, Package, and Request Name.',
        ]);

        $report = $this->analyzeReport([
            'issues' => [['policy_ids' => ['CM-FAKE-99']]],
        ]);
        Http::fake(['*' => Http::response($this->geminiResponse($report))]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'requirement' => 'Improve the requirement request form company and package fields',
                'mode' => 'analyze_required',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'AI returned invalid JSON output.');

        $this->assertDatabaseCount('ai_sessions', 0);
    }

    public function test_analyze_can_generate_an_execution_prompt(): void
    {
        $user = User::factory()->create();
        PolicyChunk::create([
            'project_id' => null,
            'policy_id' => 'CM-DOC-01',
            'title' => 'Requirement request form fields',
            'content' => 'The requirement request form captures Company, Business Type, Code, Package, and Request Name.',
        ]);

        Http::fake(['*' => Http::response($this->geminiResponse($this->generatePromptReport()))]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'requirement' => 'Improve the requirement request form company and package fields',
                'mode' => 'generate_prompt',
            ])
            ->assertOk()
            ->assertJsonPath('report.status', 'ok')
            ->assertJsonPath('report.prompt.policy_lock.0.policy_id', 'CM-DOC-01')
            ->assertJsonPath('answer', 'Full prompt markdown.');
    }

    public function test_follow_up_continues_session_with_history_and_returns_same_session_id(): void
    {
        $user = User::factory()->create();
        PolicyChunk::create([
            'project_id' => null,
            'policy_id' => 'CM-WEEKLY-01',
            'title' => 'Weekly action plan structure',
            'content' => 'A weekly action plan is stored per year, month, and week number and weeks start on Monday.',
        ]);

        Http::fake([
            '*' => Http::sequence()
                ->push($this->geminiResponse($this->discussReport([
                    'answer' => 'Weekly plans are stored by year, month, and week number.',
                ])))
                ->push($this->geminiResponse($this->discussReport([
                    'answer' => 'The plan starts on Monday, and Sunday is a holiday.',
                ]))),
        ]);

        $sessionId = $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'requirement' => 'How does the weekly action plan work?',
                'mode' => 'discuss',
            ])
            ->assertOk()
            ->json('session_id');

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/followUp', [
                'session_id' => $sessionId,
                'requirement' => 'Which day does the week start?',
                'mode' => 'discuss',
            ])
            ->assertOk()
            ->assertJsonPath('session_id', $sessionId)
            ->assertJsonPath('answer', 'The plan starts on Monday, and Sunday is a holiday.');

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
                && str_contains($contents[1]['parts'][0]['text'], 'Weekly plans are stored by year, month, and week number.')
                && $contents[2]['role'] === 'user'
                && str_contains($contents[2]['parts'][0]['text'], 'Which day does the week start?');
        });
    }

    public function test_follow_up_returns_out_of_scope_without_calling_llm_when_confidence_drops(): void
    {
        Http::fake();
        config(['services.ai_analyze.retrieval_confidence_threshold' => 0.8]);

        $user = User::factory()->create();
        PolicyChunk::create([
            'project_id' => null,
            'policy_id' => 'CM-DOC-01',
            'title' => 'Requirement request form fields',
            'content' => 'The requirement request form captures Company, Business Type, Code, Package, and Request Name.',
        ]);
        $session = AiSession::create([
            'user_id' => $user->getKey(),
            'project_id' => null,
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
                'requirement' => 'Improve the requirement request form',
                'mode' => 'analyze_required',
            ])
            ->assertOk()
            ->assertExactJson([
                'status' => 'out_of_scope',
                'message' => AiAnalyzeService::OUT_OF_SCOPE_MESSAGE,
            ]);

        Http::assertNothingSent();
        $this->assertDatabaseCount('ai_messages', 4);
        $this->assertDatabaseHas('ai_sessions', ['id' => $session->getKey(), 'status' => 'out_of_scope']);
    }

    public function test_history_and_session_endpoints_are_scoped_to_the_authenticated_user(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        Http::fake(['*' => Http::response($this->geminiResponse($this->discussReport([
            'answer' => 'Weekly plans are stored per year, month, and week.',
        ])))]);

        $sessionId = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'requirement' => 'How does the weekly action plan work?',
                'mode' => 'discuss',
            ])
            ->assertOk()
            ->json('session_id');

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/history')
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

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/analyze', [
                'requirement' => 'HI',
                'mode' => 'discuss',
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

        Http::fake([
            '*' => Http::sequence()
                ->push(['error' => 'unauthorized'], 401)
                ->push(['error' => 'forbidden'], 403),
        ]);

        foreach ([401, 403] as $status) {
            $this->actingAs($user, 'sanctum')
                ->withHeader('X-Gemini-Api-Key', 'user-secret-key')
                ->postJson('/api/analyze', [
                    'requirement' => 'HI',
                    'mode' => 'discuss',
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
        Http::fake(['*' => Http::response(['error' => 'rate limited'], 429)]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/analyze', [
                'requirement' => 'HI',
                'mode' => 'discuss',
            ])
            ->assertStatus(429)
            ->assertExactJson([
                'message' => 'Gemini API quota or rate limit reached for this key. Please wait a moment or try another key.',
            ]);
    }

    public function test_analyze_returns_422_for_malformed_model_output(): void
    {
        $user = User::factory()->create();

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
                'requirement' => 'HI',
                'mode' => 'discuss',
            ])
            ->assertStatus(422)
            ->assertExactJson(['message' => 'AI returned invalid JSON output.']);

        $this->assertDatabaseCount('ai_sessions', 0);
    }

    public function test_checkinme_knowledge_seeder_populates_global_verified_chunks(): void
    {
        $this->seed(CheckinMeKnowledgeSeeder::class);

        $this->assertGreaterThanOrEqual(12, PolicyChunk::query()->whereNull('project_id')->count());
        $this->assertDatabaseHas('policy_chunks', [
            'policy_id' => 'CM-WEEKLY-01',
            'project_id' => null,
            'version' => '2026-12',
        ]);
        $this->assertDatabaseHas('policy_chunks', [
            'policy_id' => 'CM-DOC-02',
            'project_id' => null,
        ]);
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
                        'policy_ids' => ['POL-SEC-04'],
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
    private function discussReport(array $overrides = []): array
    {
        return array_replace_recursive([
            'status' => 'ok',
            'answer' => 'Happy to help with CheckinMe.',
            'clarifications' => [],
            'knowledge_ids' => [],
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function analyzeReport(array $overrides = []): array
    {
        return array_replace_recursive([
            'status' => 'ok',
            'summary' => 'The requirement is compliant with the verified knowledge.',
            'issues' => [
                [
                    'id' => 'ISS-001',
                    'title' => 'Clarify the form fields',
                    'severity' => 'high',
                    'policy_ids' => ['CM-DOC-01'],
                    'affected' => ['requirement request form'],
                    'root_cause' => 'The form fields must stay consistent with the verified workflow.',
                    'solution' => 'Keep the documented fields and validate them on save.',
                    'fix_snippet' => 'required|string|max:255',
                ],
            ],
            'observations' => ['No non-knowledge notes.'],
            'text' => 'Report ready.',
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function requirementReport(): array
    {
        return [
            'status' => 'ok',
            'summary' => 'An IT requirement for improving requirement search.',
            'requirement' => [
                'title' => 'Improve requirement request search',
                'background' => 'Users need to find requirement requests faster.',
                'objective' => 'Reduce the time needed to locate a requirement request.',
                'scope' => ['Search by company code and request name.'],
                'functional_requirements' => ['Search by company code and request name.'],
                'non_functional_requirements' => ['Search results return in under two seconds.'],
                'acceptance_criteria' => ['A user can find a request by company code.'],
                'assumptions' => ['Existing requirement records are migrated.'],
                'open_questions' => ['Should search include archived requests?'],
                'priority' => 'high',
                'knowledge_ids' => ['CM-DOC-02'],
            ],
            'next_actions' => [
                ['label' => 'Refine with stakeholders', 'follow_up_prompt' => 'Refine the search requirement with HR.'],
            ],
            'text' => 'IT requirement ready.',
        ];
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
                    ['policy_id' => 'CM-DOC-01', 'rule' => 'Keep the documented form fields.'],
                ],
                'context' => 'Requirement request form.',
                'instructions' => ['Add the documented fields.'],
                'edge_cases' => ['Empty package.'],
                'forbidden' => ['Removing documented fields.'],
                'acceptance_criteria' => ['All documented fields are saved.'],
                'output_format' => 'JSON summary.',
            ],
            'next_actions' => [
                ['label' => 'Generate tests', 'follow_up_prompt' => 'Generate tests for the form.'],
                ['label' => 'Security review', 'follow_up_prompt' => 'Review form security.'],
                ['label' => 'Spec/PR diff check', 'follow_up_prompt' => 'Check the form diff.'],
            ],
            'text' => 'Full prompt markdown.',
        ];
    }
}
