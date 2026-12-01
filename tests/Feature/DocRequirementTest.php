<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocRequirementTest extends TestCase
{
    use RefreshDatabase;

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
}
