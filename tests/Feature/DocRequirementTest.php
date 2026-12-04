<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DocRequirementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.gemini.api_key' => 'test-api-key',
            'services.gemini.model' => 'gemini-3.5-flash-lite',
            'services.gemini.fallback_models' => ['gemini-3.1-flash-lite'],
        ]);
    }

    public function test_ai_generation_returns_structured_text_and_uses_the_byok_header(): void
    {
        config([
            'services.gemini.api_key' => 'server-key',
            'services.gemini.model' => 'gemini-3.5-flash-lite',
            'services.gemini.fallback_models' => ['gemini-3.1-flash-lite'],
        ]);
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [['text' => json_encode($this->generatedRequirement())]],
                    ],
                ]],
            ]),
        ]);

        $input = [
            'prompt' => 'Add payroll export for monthly reports.',
            'language' => 'en',
            'company' => 'Acme Co.',
            'business_type' => 'Retail',
            'package' => 'Pro',
            'request_name' => 'Payroll export',
        ];

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->withHeader('X-Gemini-Api-Key', '  user-provided-key  ')
            ->postJson('/api/doc-requirements/ai-generate', $input)
            ->assertOk()
            ->assertExactJson($this->generatedRequirement());

        Http::assertSent(function (ClientRequest $request) use ($input): bool {
            $data = $request->data();
            $systemPrompt = $data['systemInstruction']['parts'][0]['text'];
            $contents = json_decode($data['contents'][0]['parts'][0]['text'], true);

            return str_contains($request->url(), '/models/gemini-3.5-flash-lite:generateContent')
                && $request->hasHeader('x-goog-api-key', 'user-provided-key')
                && ! str_contains($request->url(), 'user-provided-key')
                && $contents === $input
                && str_contains($systemPrompt, 'natural, professional Khmer (ភាសាខ្មែរ)')
                && str_contains($systemPrompt, 'Do NOT awkwardly translate technical or feature terms')
                && str_contains($systemPrompt, 'Style example:')
                && str_contains($systemPrompt, 'pure professional English')
                && str_contains($systemPrompt, 'A4 form table')
                && $data['generationConfig']['responseMimeType'] === 'application/json'
                && $data['generationConfig']['responseSchema']['required'] === [
                    'requirement_summary',
                    'impact_of_requirement',
                    'purpose',
                    'proposed_solution',
                ];
        });
    }

    public function test_ai_generation_retries_once_when_khmer_output_contains_thai_characters(): void
    {
        config(['services.gemini.fallback_models' => []]);
        $requests = [];
        $thaiOutput = $this->generatedRequirement();
        $thaiOutput['purpose'] = 'ช่วยให้การทำงานผ่านขั้นตอนที่กำหนด';
        Http::fake(function (ClientRequest $request) use (&$requests, $thaiOutput) {
            $requests[] = $request;
            $output = count($requests) === 1 ? $thaiOutput : $this->generatedRequirement();

            return Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [['text' => json_encode($output)]],
                    ],
                ]],
            ]);
        });

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/doc-requirements/ai-generate', [
                'prompt' => 'បន្ថែមរបាយការណ៍ប្រាក់ខែ',
                'language' => 'km',
            ])
            ->assertOk()
            ->assertExactJson($this->generatedRequirement());

        $this->assertCount(2, $requests);
        $firstPrompt = $requests[0]->data()['systemInstruction']['parts'][0]['text'];
        $retryPrompt = $requests[1]->data()['systemInstruction']['parts'][0]['text'];
        $this->assertStringContainsString('STRICT SCRIPT RULE', $firstPrompt);
        $this->assertStringContainsString('Your previous output contained Thai characters.', $retryPrompt);
        $this->assertStringContainsString('zero Thai characters.', $retryPrompt);
    }

    public function test_ai_generation_requires_authentication_and_validates_prompt_and_language(): void
    {
        Http::fake();

        $this->postJson('/api/doc-requirements/ai-generate', ['prompt' => 'Generate this'])
            ->assertUnauthorized();

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/doc-requirements/ai-generate', [
                'prompt' => 'no',
                'language' => 'fr',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['prompt', 'language']);

        Http::assertNothingSent();
    }

    public function test_ai_generation_maps_invalid_key_and_rate_limit_errors(): void
    {
        config([
            'services.gemini.model' => 'gemini-3.5-flash-lite',
            'services.gemini.fallback_models' => ['gemini-3.1-flash-lite'],
        ]);
        Http::fake([
            '*' => Http::sequence()
                ->push(['error' => 'unauthorized'], 401)
                ->push(['error' => 'forbidden'], 403)
                ->push(['error' => 'rate limited'], 429),
        ]);
        $user = User::factory()->create();

        foreach ([
            401 => 'Invalid or unauthorized Gemini API key. Please check your key in Google AI Studio.',
            403 => 'Invalid or unauthorized Gemini API key. Please check your key in Google AI Studio.',
            429 => 'API rate limit reached for this key. Please wait a moment or try another key.',
        ] as $status => $message) {
            $this->actingAs($user, 'sanctum')
                ->postJson('/api/doc-requirements/ai-generate', ['prompt' => 'Add a payroll export'])
                ->assertStatus($status)
                ->assertExactJson(['message' => $message]);
        }

        Http::assertSentCount(3);
    }

    public function test_ai_generation_uses_the_fallback_model_when_the_primary_model_is_busy(): void
    {
        config([
            'services.gemini.model' => 'gemini-3.5-flash-lite',
            'services.gemini.fallback_models' => ['gemini-3.1-flash-lite'],
        ]);
        $urls = [];
        Http::fake(function (ClientRequest $request) use (&$urls) {
            $urls[] = $request->url();

            if (count($urls) < 3) {
                return Http::response(['error' => 'temporarily busy'], 503);
            }

            return Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [['text' => json_encode($this->generatedRequirement())]],
                    ],
                ]],
            ]);
        });

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/doc-requirements/ai-generate', ['prompt' => 'Add a payroll export'])
            ->assertOk()
            ->assertExactJson($this->generatedRequirement());

        $this->assertCount(3, $urls);
        $this->assertSame($urls[0], $urls[1]);
        $this->assertStringContainsString('/models/gemini-3.1-flash-lite:', $urls[2]);
        Http::assertSent(function (ClientRequest $request): bool {
            $input = json_decode($request->data()['contents'][0]['parts'][0]['text'], true);

            return str_contains($request->url(), '/models/gemini-3.1-flash-lite:generateContent')
                && $request->hasHeader('x-goog-api-key', 'test-api-key')
                && $input['language'] === 'auto';
        });
    }

    public function test_ai_generation_reports_service_unavailable_after_all_models_are_busy(): void
    {
        config([
            'services.gemini.model' => 'gemini-3.5-flash-lite',
            'services.gemini.fallback_models' => ['gemini-3.1-flash-lite'],
        ]);
        Http::fake(['*' => Http::response(['error' => 'temporarily busy'], 503)]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/doc-requirements/ai-generate', ['prompt' => 'Add a payroll export'])
            ->assertStatus(503)
            ->assertExactJson([
                'message' => 'Gemini is temporarily busy. Please try again in a few seconds.',
            ]);

        Http::assertSentCount(4);
    }

    public function test_ai_generation_rejects_output_with_keys_outside_the_required_schema(): void
    {
        config([
            'services.gemini.model' => 'gemini-3.5-flash-lite',
            'services.gemini.fallback_models' => ['gemini-3.1-flash-lite'],
        ]);
        $unexpectedOutput = $this->generatedRequirement() + ['extra' => 'not allowed'];
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [['text' => json_encode($unexpectedOutput)]],
                    ],
                ]],
            ]),
        ]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/doc-requirements/ai-generate', ['prompt' => 'Add a payroll export'])
            ->assertStatus(502)
            ->assertExactJson(['message' => 'Gemini returned invalid requirement JSON.']);
    }

    public function test_authenticated_user_can_create_read_update_and_delete_a_requirement(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        $created = $this->actingAs($user, 'sanctum')
            ->postJson('/api/doc-requirements', [
                'user_id' => $otherUser->id,
                'company' => 'Acme Co.',
                'request_name' => 'Payroll export',
                'request_date' => '2026-12-01',
                'requirement_summary' => 'Export payroll details.',
            ])
            ->assertCreated()
            ->assertJsonPath('user_id', $user->id)
            ->assertJsonPath('usage', 'daily')
            ->assertJsonPath('status', 'draft')
            ->assertJsonPath('requirement_summary', 'Export payroll details.');

        $id = $created->json('id');
        $this->assertDatabaseHas('doc_requirements', [
            'id' => $id,
            'user_id' => $user->id,
            'company' => 'Acme Co.',
            'request_name' => 'Payroll export',
        ]);

        $this->getJson("/api/doc-requirements/{$id}")
            ->assertOk()
            ->assertJsonPath('id', $id);

        $this->putJson("/api/doc-requirements/{$id}", [
            'status' => 'confirmed',
            'approved_by_name' => 'Alex Approver',
        ])
            ->assertOk()
            ->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('approved_by_name', 'Alex Approver')
            ->assertJsonPath('company', 'Acme Co.');

        $this->deleteJson("/api/doc-requirements/{$id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('doc_requirements', ['id' => $id]);
    }

    public function test_list_is_newest_first_and_can_search_company_code_or_request_name(): void
    {
        $user = User::factory()->create();
        $old = $user->docRequirements()->create([
            'company' => 'Old Company',
            'code' => 'OLD-1',
            'request_name' => 'Legacy request',
        ]);
        $new = $user->docRequirements()->create([
            'company' => 'New Company',
            'code' => 'NEW-2',
            'request_name' => 'Current workflow',
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/doc-requirements')
            ->assertOk()
            ->assertJsonPath('0.id', $new->id)
            ->assertJsonPath('1.id', $old->id);

        foreach (['New Company', 'NEW-2', 'Current workflow'] as $search) {
            $this->getJson('/api/doc-requirements?search='.urlencode($search))
                ->assertOk()
                ->assertJsonCount(1)
                ->assertJsonPath('0.id', $new->id);
        }
    }

    public function test_users_cannot_view_update_or_delete_another_users_requirement(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $requirement = $owner->docRequirements()->create([
            'company' => 'Private Company',
            'request_name' => 'Private request',
        ]);

        $this->actingAs($otherUser, 'sanctum')
            ->getJson('/api/doc-requirements')
            ->assertOk()
            ->assertExactJson([]);

        $this->getJson("/api/doc-requirements/{$requirement->id}")->assertNotFound();
        $this->putJson("/api/doc-requirements/{$requirement->id}", ['status' => 'approved'])
            ->assertNotFound();
        $this->deleteJson("/api/doc-requirements/{$requirement->id}")->assertNotFound();

        $this->assertDatabaseHas('doc_requirements', ['id' => $requirement->id]);
    }

    public function test_telegram_can_send_an_unsaved_payload_to_the_configured_chat(): void
    {
        config([
            'services.telegram.bot_token' => 'test-telegram-token',
            'services.telegram.chat_id' => 'configured-chat-id',
        ]);
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/doc-requirements/send-telegram', [
                'company' => 'Acme Co.',
                'request_name' => 'Payroll export',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        Http::assertSent(function (ClientRequest $request): bool {
            return str_contains($request->url(), '/bottest-telegram-token/sendMessage')
                && $request['chat_id'] === 'configured-chat-id'
                && str_contains($request['text'], 'Payroll export');
        });
    }

    public function test_telegram_can_send_a_saved_requirement_to_the_linked_user_chat(): void
    {
        config([
            'services.telegram.bot_token' => 'test-telegram-token',
            'services.telegram.chat_id' => 'configured-chat-id',
        ]);
        Http::fake(['*' => Http::response(['ok' => true])]);

        $user = User::factory()->create(['telegram_chat_id' => 'linked-chat-id']);
        $requirement = $user->docRequirements()->create([
            'company' => 'Acme Co.',
            'request_name' => 'Saved workflow',
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/doc-requirements/{$requirement->id}/send-telegram")
            ->assertOk()
            ->assertJsonPath('success', true);

        Http::assertSent(function (ClientRequest $request): bool {
            return $request['chat_id'] === 'linked-chat-id'
                && str_contains($request['text'], 'Saved workflow');
        });
    }

    public function test_endpoints_require_authentication_and_validate_required_fields_and_status(): void
    {
        $this->getJson('/api/doc-requirements')->assertUnauthorized();
        $this->postJson('/api/doc-requirements', [])->assertUnauthorized();

        $user = User::factory()->create();
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/doc-requirements', [
                'company' => 'Acme Co.',
                'request_name' => 'Payroll export',
                'status' => 'submitted',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->postJson('/api/doc-requirements', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['company', 'request_name']);
    }

    private function generatedRequirement(): array
    {
        return [
            'requirement_summary' => 'Export monthly payroll details.',
            'impact_of_requirement' => 'Reduces manual reporting work.',
            'purpose' => 'Support accurate monthly payroll review.',
            'proposed_solution' => 'Add a downloadable monthly payroll report.',
        ];
    }
}
