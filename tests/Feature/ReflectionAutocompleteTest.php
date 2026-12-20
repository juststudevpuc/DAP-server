<?php

namespace Tests\Feature;

use App\Models\TeamSummaryNote;
use App\Models\User;
use App\Models\WeeklyActionPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReflectionAutocompleteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.gemini.api_key' => 'server-test-key',
            'services.gemini.model' => 'gemini-test',
            'services.gemini.fallback_models' => [],
        ]);
        Http::preventStrayRequests();
    }

    public function test_individual_continuation_uses_saved_week_data_and_preserves_the_draft(): void
    {
        $owner = User::factory()->create();
        $plan = $this->plan($owner, '2026-12-07', '2026-12-13', 'Selected week coaching', 7);
        $this->plan($owner, '2026-12-14', '2026-12-20', 'Other week secret', 99);
        $this->fakeCompletion(' seven training sessions.');

        $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'owner-key')
            ->postJson("/api/weekly-plans/{$plan->id}/recommendations", [
                'language' => 'en',
                'autocomplete' => ['field' => 'what_worked', 'prefix' => 'Completed'],
                'daily_metrics' => [['comment' => 'Forged data']],
            ])
            ->assertOk()
            ->assertJsonPath('period.weekly_plan_id', $plan->id)
            ->assertJsonPath('autocomplete.field', 'what_worked')
            ->assertJsonPath('autocomplete.prefix', 'Completed')
            ->assertJsonPath('autocomplete.completion', ' seven training sessions.')
            ->assertJsonMissingPath('recommendations');

        Http::assertSentCount(1);
        Http::assertSent(function (ClientRequest $request): bool {
            $payload = $request->data();
            $input = json_decode($payload['contents'][0]['parts'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
            $prompt = $payload['systemInstruction']['parts'][0]['text'];
            $this->assertStringContainsString('simple, everyday English (A2-B1 level)', $prompt);
            $this->assertStringContainsString('natural, neutral and respectful tone', $prompt);
            $this->assertStringContainsString('Base every new suggestion only on the selected week\'s metrics and comments.', $prompt);
            $this->assertStringContainsString('Do not use claims from the prefix as facts unless the selected-week evidence supports them.', $prompt);
            return $request->hasHeader('x-goog-api-key', 'owner-key')
                && $input['autocomplete'] === ['field' => 'what_worked', 'prefix' => 'Completed']
                && $input['selected_week']['metrics']['training']['actual'] === 7
                && str_contains($payload['contents'][0]['parts'][0]['text'], 'Selected week coaching')
                && ! str_contains($payload['contents'][0]['parts'][0]['text'], 'Other week secret')
                && ! str_contains($payload['contents'][0]['parts'][0]['text'], 'Forged data')
                && $payload['generationConfig']['responseJsonSchema']['required'] === ['completion'];
        });
        $this->assertSame('Saved reflection', $plan->fresh()->what_worked);
    }

    public function test_team_continuation_uses_selected_team_totals_and_empty_prefix_in_khmer(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $first = $this->plan(User::factory()->create(), '2026-12-07', '2026-12-13', 'First team member coaching', 3);
        $this->plan(User::factory()->create(), '2026-12-07', '2026-12-13', 'Second team member coaching', 5);
        $this->plan(User::factory()->create(), '2026-12-14', '2026-12-20', 'Other week secret', 90);
        TeamSummaryNote::create([
            'year' => 2026, 'month' => 12, 'week_number' => 2, 'what_worked' => 'Saved team note',
        ]);
        $this->fakeCompletion('បន្តការបណ្តុះបណ្តាល។');

        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Gemini-Api-Key', 'admin-key')
            ->postJson('/api/admin/company-summary/recommendations', $this->teamPayload([
                'language' => 'km', 'autocomplete' => ['field' => 'what_is_next', 'prefix' => ''],
            ]))
            ->assertOk()
            ->assertJsonPath('period.start_date', '2026-12-07')
            ->assertJsonPath('language', 'km')
            ->assertJsonPath('autocomplete.prefix', '')
            ->assertJsonPath('autocomplete.completion', 'បន្តការបណ្តុះបណ្តាល។');

        Http::assertSent(function (ClientRequest $request): bool {
            $payload = $request->data();
            $encodedInput = $payload['contents'][0]['parts'][0]['text'];
            $input = json_decode($encodedInput, true, 512, JSON_THROW_ON_ERROR);
            $this->assertStringContainsString('For km, use natural professional Khmer.', $payload['systemInstruction']['parts'][0]['text']);
            $this->assertStringContainsString('Base every new suggestion only on the selected week\'s metrics and comments.', $payload['systemInstruction']['parts'][0]['text']);
            $this->assertStringContainsString('First team member coaching', $encodedInput);
            $this->assertStringContainsString('Second team member coaching', $encodedInput);
            $this->assertStringNotContainsString('Other week secret', $encodedInput);
            return $request->hasHeader('x-goog-api-key', 'admin-key')
                && $input['selected_week']['metrics']['training']['actual'] === 8
                && count($input['selected_week']['members']) === 2
                && ! isset($input['selected_week']['members'][0]['user_id'])
                && $input['autocomplete'] === ['field' => 'what_is_next', 'prefix' => ''];
        });
        $this->assertSame('Saved team note', TeamSummaryNote::firstOrFail()->what_worked);
        $this->assertSame('Saved reflection', $first->fresh()->what_worked);
    }

    public function test_permissions_missing_key_and_invalid_context_never_call_the_provider(): void
    {
        $owner = User::factory()->create(['role' => 'user']);
        $other = User::factory()->create(['role' => 'user']);
        $plan = $this->plan($owner, '2026-12-07', '2026-12-13', 'Saved data', 5);
        $payload = ['autocomplete' => ['field' => 'what_worked', 'prefix' => 'Completed']];
        $endpoint = "/api/weekly-plans/{$plan->id}/recommendations";

        $this->actingAs($other, 'sanctum')->withHeader('X-Gemini-Api-Key', 'other-key')
            ->postJson($endpoint, $payload)->assertForbidden();
        $this->postJson('/api/admin/company-summary/recommendations', $this->teamPayload($payload))->assertForbidden();
        $this->actingAs($owner, 'sanctum')->withHeader('X-Gemini-Api-Key', '')
            ->postJson($endpoint, $payload)->assertStatus(400);
        $this->withHeader('X-Gemini-Api-Key', 'owner-key')->postJson($endpoint, [
            'autocomplete' => ['field' => 'not_a_reflection', 'prefix' => 'Test'],
        ])->assertUnprocessable()->assertJsonValidationErrors('autocomplete.field');
        $this->postJson($endpoint, [
            'autocomplete' => ['field' => 'what_worked', 'prefix' => str_repeat('x', 601)],
        ])->assertUnprocessable()->assertJsonValidationErrors('autocomplete.prefix');
        $this->postJson($endpoint, [
            'autocomplete' => ['field' => 'what_worked'],
        ])->assertUnprocessable()->assertJsonValidationErrors('autocomplete');
        Http::assertNothingSent();
        $this->assertSame('Saved reflection', $plan->fresh()->what_worked);
    }

    public function test_empty_completion_and_provider_failure_leave_reflections_unchanged(): void
    {
        $owner = User::factory()->create();
        $plan = $this->plan($owner, '2026-12-07', '2026-12-13', 'Saved data', 5);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push(['candidates' => [['finishReason' => 'STOP', 'content' => [
                'parts' => [['text' => '{"completion":""}']],
            ]]]])
            ->push([], 429)]);
        $payload = ['autocomplete' => ['field' => 'what_worked', 'prefix' => 'Complete sentence.']];
        $endpoint = "/api/weekly-plans/{$plan->id}/recommendations";
        $this->actingAs($owner, 'sanctum')->withHeader('X-Gemini-Api-Key', 'owner-key')
            ->postJson($endpoint, $payload)->assertOk()->assertJsonPath('autocomplete.completion', '');

        $this->postJson($endpoint, $payload)->assertStatus(429);
        $this->assertSame('Saved reflection', $plan->fresh()->what_worked);
    }

    private function plan(User $user, string $start, string $end, string $comment, int $completed): WeeklyActionPlan
    {
        $plan = $user->weeklyActionPlans()->create([
            'week_number' => $start === '2026-12-07' ? 2 : 3,
            'start_date' => $start,
            'end_date' => $end,
            'target_completed_training' => 10,
            'what_worked' => 'Saved reflection',
        ]);
        $plan->dailyMetrics()->create([
            'day_name' => 'Mon', 'record_date' => $start, 'train_completed' => $completed, 'comment' => $comment,
        ]);
        return $plan;
    }

    private function teamPayload(array $fields): array
    {
        return ['year' => 2026, 'month' => 12, 'week_number' => 2, ...$fields];
    }

    private function fakeCompletion(string $completion): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['finishReason' => 'STOP', 'content' => [
                'parts' => [['text' => json_encode(['completion' => $completion], JSON_UNESCAPED_UNICODE)]],
            ]]],
        ])]);
    }
}
