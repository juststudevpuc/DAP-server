<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class FlowchartGenerationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.gemini.api_key' => 'test-api-key',
            'services.gemini.model' => 'gemini-primary',
            'services.gemini.fallback_models' => ['gemini-fallback'],
        ]);
    }

    public function test_authenticated_user_gets_the_validated_flowchart_and_structured_output_is_requested(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [['text' => json_encode($this->flowchart())]],
                    ],
                ]],
            ]),
        ]);

        $response = $this->actingAs(User::factory()->create(), 'sanctum')
            ->withHeader('X-Gemini-Api-Key', '   ')
            ->postJson('/api/flowcharts/generate', $this->input());

        $response->assertOk()->assertExactJson($this->flowchart());
        Http::assertSent(function (ClientRequest $request): bool {
            $data = $request->data();

            return str_contains($request->url(), '/models/gemini-primary:generateContent')
                && $request->hasHeader('x-goog-api-key', 'test-api-key')
                && ! str_contains($request->url(), 'test-api-key')
                && $data['generationConfig']['responseMimeType'] === 'application/json'
                && $data['generationConfig']['responseSchema']['required']
                    === ['title', 'subtitle', 'pages', 'analysis'];
        });
    }

    public function test_multiple_pages_and_four_or_more_lanes_are_accepted(): void
    {
        $flowchart = $this->flowchart();
        $themes = ['blue', 'teal', 'indigo', 'purple', 'rose', 'amber'];
        $lanes = [];

        foreach ($themes as $index => $theme) {
            $lane = $flowchart['pages'][0]['lanes'][0];
            $lane['name'] = "Role {$index}";
            $lane['theme'] = $theme;
            $lanes[] = $lane;
        }

        $flowchart['pages'][0]['lanes'] = $lanes;
        $flowchart['pages'][] = [
            'id' => 'review',
            'name' => 'Review',
            'summary' => 'Review the completed flow.',
            'lanes' => [$lanes[0]],
        ];

        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [['text' => json_encode($flowchart)]],
                    ],
                ]],
            ]),
        ]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/flowcharts/generate', $this->input())
            ->assertOk()
            ->assertExactJson($flowchart);
    }

    public function test_user_api_key_is_trimmed_and_overrides_the_server_key(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [['text' => json_encode($this->flowchart())]],
                    ],
                ]],
            ]),
        ]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->withHeader('X-Gemini-Api-Key', '  user-provided-key  ')
            ->postJson('/api/flowcharts/generate', $this->input())
            ->assertOk()
            ->assertExactJson($this->flowchart());

        Http::assertSent(function (ClientRequest $request): bool {
            return $request->hasHeader('x-goog-api-key', 'user-provided-key')
                && ! str_contains($request->url(), 'user-provided-key');
        });
    }

    public function test_missing_user_and_server_keys_returns_a_clear_bad_request_without_calling_gemini(): void
    {
        config(['services.gemini.api_key' => null]);
        Http::fake();

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/flowcharts/generate', $this->input())
            ->assertBadRequest()
            ->assertExactJson([
                'message' => 'Please enter your Gemini API key to generate a flowchart.',
            ]);

        Http::assertNothingSent();
    }

    public function test_invalid_gemini_key_returns_a_safe_unauthorized_error(): void
    {
        Http::fake(['*' => Http::response(['error' => 'invalid key'], 401)]);
        Log::spy();

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'user-provided-key')
            ->postJson('/api/flowcharts/generate', $this->input())
            ->assertUnauthorized()
            ->assertExactJson([
                'message' => 'Invalid or unauthorized Gemini API key. Please check your key in Google AI Studio.',
            ])
            ->assertDontSee('user-provided-key');

        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $message === 'Gemini API rejected the flowchart request.'
            && ! str_contains(json_encode($context), 'user-provided-key'));
        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context) => $message === 'Gemini flowchart generation failed.'
            && ! str_contains(json_encode($context), 'user-provided-key'));
    }

    public function test_gemini_bad_request_and_forbidden_key_errors_are_mapped_to_a_safe_message(): void
    {
        Http::fake([
            '*' => Http::sequence()
                ->push(['error' => 'rejected'], 400)
                ->push(['error' => 'rejected'], 403),
        ]);

        foreach ([400, 403] as $status) {
            $this->actingAs(User::factory()->create(), 'sanctum')
                ->postJson('/api/flowcharts/generate', $this->input())
                ->assertStatus($status)
                ->assertExactJson([
                    'message' => 'Invalid or unauthorized Gemini API key. Please check your key in Google AI Studio.',
                ]);
        }
    }

    public function test_gemini_rate_limit_returns_a_clear_too_many_requests_error(): void
    {
        Http::fake(['*' => Http::response(['error' => 'rate limited'], 429)]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/flowcharts/generate', $this->input())
            ->assertStatus(429)
            ->assertExactJson([
                'message' => 'API rate limit reached for this key. Please wait a moment or try another key.',
            ]);

        Http::assertSentCount(1);
    }

    public function test_flowchart_generation_requires_authentication_and_valid_input(): void
    {
        $this->postJson('/api/flowcharts/generate', $this->input())
            ->assertUnauthorized();

        Http::fake();

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/flowcharts/generate', ['title' => 'Missing purpose'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['purpose']);

        Http::assertNothingSent();
    }

    public function test_fallback_model_is_used_when_the_primary_model_fails(): void
    {
        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), '/models/gemini-primary:')) {
                return Http::response(['error' => 'model unavailable'], 404);
            }

            return Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [['text' => json_encode($this->flowchart())]],
                    ],
                ]],
            ]);
        });

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/flowcharts/generate', $this->input())
            ->assertOk()
            ->assertExactJson($this->flowchart());

        Http::assertSentCount(2);
    }

    public function test_model_is_retried_once_after_a_503_before_using_fallback(): void
    {
        $requests = [];
        Http::fake(function (ClientRequest $request) use (&$requests) {
            $requests[] = $request->url();

            if (count($requests) <= 2) {
                return Http::response(['error' => 'temporarily busy'], 503);
            }

            return Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [['text' => json_encode($this->flowchart())]],
                    ],
                ]],
            ]);
        });

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/flowcharts/generate', $this->input())
            ->assertOk()
            ->assertExactJson($this->flowchart());

        $this->assertCount(3, $requests);
        $this->assertStringContainsString('/models/gemini-primary:', $requests[0]);
        $this->assertSame($requests[0], $requests[1]);
        $this->assertStringContainsString('/models/gemini-fallback:', $requests[2]);
    }

    public function test_all_models_returning_503_gives_a_service_unavailable_response(): void
    {
        Http::fake(['*' => Http::response(['error' => 'temporarily busy'], 503)]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/flowcharts/generate', $this->input())
            ->assertStatus(503)
            ->assertExactJson([
                'message' => 'Gemini is temporarily busy. Please try again in a few seconds.',
            ]);

        Http::assertSentCount(4);
    }

    public function test_invalid_gemini_json_returns_a_clean_bad_gateway_response(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => '{"title":']]],
                ]],
            ]),
        ]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/flowcharts/generate', $this->input())
            ->assertStatus(502)
            ->assertExactJson(['message' => 'Gemini returned invalid flowchart JSON.']);
    }

    public function test_gemini_json_that_does_not_match_the_required_shape_is_rejected(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [['text' => json_encode(['title' => 'Incomplete'])]],
                    ],
                ]],
            ]),
        ]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/flowcharts/generate', $this->input())
            ->assertStatus(502)
            ->assertExactJson(['message' => 'Gemini returned invalid flowchart JSON.']);
    }

    public function test_gemini_timeout_returns_a_gateway_timeout_response(): void
    {
        Http::fake(function () {
            throw new ConnectionException('Operation timed out');
        });

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/flowcharts/generate', $this->input())
            ->assertStatus(504)
            ->assertExactJson(['message' => 'Gemini request timed out.']);
    }

    public function test_gemini_api_503_failures_are_logged_and_return_service_unavailable(): void
    {
        Http::fake(['*' => Http::response(['error' => 'unavailable'], 503)]);
        Log::spy();

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/flowcharts/generate', $this->input())
            ->assertStatus(503)
            ->assertExactJson([
                'message' => 'Gemini is temporarily busy. Please try again in a few seconds.',
            ]);

        Log::shouldHaveReceived('warning')
            ->twice()
            ->withArgs(fn ($message, $context) => $message === 'Gemini API rejected the flowchart request.'
                && $context['status'] === 503);
        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(fn ($message, $context) => $message === 'Gemini flowchart generation failed.'
                && $context['status'] === 503);
    }

    private function input(): array
    {
        return [
            'title' => 'Example flow',
            'purpose' => 'Explain the sample process.',
            'subtitle' => null,
            'problems' => null,
            'solutions' => null,
            'platforms' => null,
        ];
    }

    private function flowchart(): array
    {
        return [
            'title' => 'Example flow',
            'subtitle' => '',
            'pages' => [[
                'id' => 'main',
                'name' => 'Main Flow',
                'summary' => 'Process the sample request.',
                'lanes' => [[
                    'name' => 'Backend/API',
                    'theme' => 'blue',
                    'steps' => [
                        ['type' => 'start', 'text' => 'Begin **request**', 'branches' => []],
                        ['type' => 'decision', 'text' => 'Is it valid?', 'branches' => ['Yes', 'No']],
                        ['type' => 'end', 'text' => 'Finish', 'branches' => []],
                    ],
                ]],
            ]],
            'analysis' => [
                'security_gaps' => [],
                'missing_edge_cases' => [],
                'dev_checklist' => ['Add request validation.'],
            ],
        ];
    }
}
