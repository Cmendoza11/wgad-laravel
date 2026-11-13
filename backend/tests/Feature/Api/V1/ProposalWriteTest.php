<?php

namespace Tests\Feature\Api\V1;

use App\Models\Office;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesDocxFiles;
use Tests\TestCase;

class ProposalWriteTest extends TestCase
{
    use CreatesDocxFiles, RefreshDatabase;

    private User $sender;

    private Office $office;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Notification::fake();
        $this->office = Office::factory()->create();
        $this->sender = User::factory()->sender()->create(['office_id' => $this->office->id]);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(array $attributes = [], array $relationships = []): array
    {
        return [
            'data' => [
                'type' => 'proposal',
                'attributes' => $attributes + ['title' => 'Women in Agriculture', 'budget' => 150000],
                'relationships' => $relationships + ['office' => ['data' => ['id' => $this->office->id]]],
            ],
        ];
    }

    public function test_a_proponent_submits_a_proposal_with_its_document()
    {
        $response = $this->actingAsApi($this->sender)
            ->post('/api/v1/proposals', $this->body() + ['file' => $this->docxUpload()], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'proposal')
            ->assertJsonPath('data.attributes.title', 'Women in Agriculture')
            ->assertJsonPath('data.attributes.status', 'pending')
            ->assertJsonPath('data.relationships.proponent.data.id', $this->sender->id);

        $proposal = Proposal::findOrFail($response->json('data.id'));
        $this->assertSame(150000.0, $proposal->budget);
        Storage::disk('local')->assertExists($proposal->file_path);
        $this->assertDatabaseHas('audit_logs', ['action' => 'proposal_submitted', 'proposal_id' => $proposal->id]);
    }

    public function test_invalid_bodies_are_rejected_with_422()
    {
        $this->actingAsApi($this->sender)
            ->postJson('/api/v1/proposals', ['data' => ['attributes' => ['title' => '', 'budget' => -5]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['data.attributes.title', 'data.attributes.budget', 'data.relationships.office.data.id', 'file']);

        $this->actingAsApi($this->sender)
            ->post('/api/v1/proposals', $this->body([], ['office' => ['data' => ['id' => 9999]]]) + ['file' => $this->docxUpload()], ['Accept' => 'application/json'])
            ->assertJsonValidationErrors(['data.relationships.office.data.id' => 'active college or office']);
    }

    public function test_only_an_administrator_may_submit_for_another_proponent()
    {
        $other = User::factory()->sender()->create();
        $onBehalf = $this->body([], ['proponent' => ['data' => ['id' => $other->id]]]);

        // Granular rule (proposal:own:create): the proponent, when named, must be yourself
        $this->actingAsApi($this->sender)
            ->post('/api/v1/proposals', $onBehalf + ['file' => $this->docxUpload()], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['data.relationships.proponent.data.id' => 'only submit proposals for yourself']);
        $this->actingAsApi($this->sender)
            ->post('/api/v1/proposals', $this->body([], ['proponent' => ['data' => ['id' => $this->sender->id]]]) + ['file' => $this->docxUpload()], ['Accept' => 'application/json'])
            ->assertCreated();

        // No create ability at all: the policy refuses
        $this->actingAsApi(User::factory()->scorer()->create())
            ->post('/api/v1/proposals', $this->body() + ['file' => $this->docxUpload()], ['Accept' => 'application/json'])
            ->assertForbidden();

        // proposal:create: on behalf of anyone, and the proponent must be named
        $admin = User::factory()->admin()->create();
        $this->actingAsApi($admin)
            ->post('/api/v1/proposals', $this->body() + ['file' => $this->docxUpload()], ['Accept' => 'application/json'])
            ->assertJsonValidationErrors('data.relationships.proponent.data.id');
        $this->actingAsApi($admin)
            ->post('/api/v1/proposals', $onBehalf + ['file' => $this->docxUpload()], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.relationships.proponent.data.id', $other->id);
    }

    public function test_only_an_administrator_may_move_a_proposal_to_another_proponent()
    {
        $proposal = Proposal::factory()->create(['sender_id' => $this->sender->id]);
        $other = User::factory()->sender()->create();
        $transfer = ['data' => ['relationships' => ['proponent' => ['data' => ['id' => $other->id]]]]];

        $this->actingAsApi($this->sender)->patchJson("/api/v1/proposals/{$proposal->id}", $transfer)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['data.relationships.proponent.data.id' => 'Only an administrator']);
        $this->assertSame($this->sender->id, $proposal->fresh()->sender_id);

        $this->actingAsApi(User::factory()->admin()->create())->patchJson("/api/v1/proposals/{$proposal->id}", $transfer)
            ->assertOk()
            ->assertJsonPath('data.relationships.proponent.data.id', $other->id);
    }

    public function test_a_proponent_withdraws_their_pending_proposal_and_a_second_delete_is_404()
    {
        $proposal = Proposal::factory()->create(['sender_id' => $this->sender->id]);

        $this->actingAsApi($this->sender)->deleteJson("/api/v1/proposals/{$proposal->id}")
            ->assertOk()
            ->assertExactJson(['data' => null, 'message' => 'Proposal successfully deleted', 'status' => 200]);

        $this->assertSoftDeleted($proposal);
        $this->actingAsApi($this->sender)->getJson("/api/v1/proposals/{$proposal->id}")->assertNotFound();
        $this->actingAsApi($this->sender)->deleteJson("/api/v1/proposals/{$proposal->id}")->assertNotFound();
    }

    public function test_put_replaces_the_whole_proposal_including_its_document()
    {
        $proposal = Proposal::factory()->create(['sender_id' => $this->sender->id, 'title' => 'Draft', 'budget' => 1]);
        Storage::disk('local')->put($proposal->file_path, 'old document');
        $newOffice = Office::factory()->create();

        $this->actingAsApi($this->sender)
            ->post("/api/v1/proposals/{$proposal->id}", [
                '_method' => 'PUT',
                ...$this->body(['title' => 'Final Title', 'budget' => 75000], ['office' => ['data' => ['id' => $newOffice->id]]]),
                'file' => $this->docxUpload('final.docx'),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.attributes.title', 'Final Title')
            ->assertJsonPath('data.attributes.originalFilename', 'final.docx')
            ->assertJsonPath('data.relationships.office.data.id', $newOffice->id);

        Storage::disk('local')->assertMissing($proposal->getOriginal('file_path'));
        Storage::disk('local')->assertExists($proposal->fresh()->file_path);
    }

    public function test_put_requires_every_field()
    {
        $proposal = Proposal::factory()->create(['sender_id' => $this->sender->id]);

        $this->actingAsApi($this->sender)
            ->putJson("/api/v1/proposals/{$proposal->id}", ['data' => ['attributes' => ['title' => 'Only the title']]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['data.attributes.budget', 'data.relationships.office.data.id', 'file']);
    }

    public function test_put_is_only_allowed_on_your_own_pending_proposal()
    {
        $graded = Proposal::factory()->grading(User::factory()->scorer()->create())->create(['sender_id' => $this->sender->id]);
        $someoneElses = Proposal::factory()->create();

        foreach ([$graded, $someoneElses] as $proposal) {
            $this->actingAsApi($this->sender)
                ->post("/api/v1/proposals/{$proposal->id}", ['_method' => 'PUT', ...$this->body(), 'file' => $this->docxUpload()], ['Accept' => 'application/json'])
                ->assertForbidden();
        }
    }

    public function test_patch_changes_only_the_fields_sent()
    {
        $proposal = Proposal::factory()->create(['sender_id' => $this->sender->id, 'title' => 'Draft', 'budget' => 1000, 'office_id' => $this->office->id]);

        $this->actingAsApi($this->sender)
            ->patchJson("/api/v1/proposals/{$proposal->id}", ['data' => ['attributes' => ['budget' => 2500.5]]])
            ->assertOk()
            ->assertJsonPath('data.attributes.title', 'Draft')
            ->assertJsonPath('data.attributes.budget', 2500.5)
            ->assertJsonPath('data.relationships.office.data.id', $this->office->id);

        $this->actingAsApi($this->sender)
            ->patchJson("/api/v1/proposals/{$proposal->id}", ['data' => ['attributes' => ['title' => '']]])
            ->assertJsonValidationErrors('data.attributes.title');
    }

    public function test_patch_can_swap_the_document()
    {
        $proposal = Proposal::factory()->create(['sender_id' => $this->sender->id]);
        Storage::disk('local')->put($proposal->file_path, 'old');

        $this->actingAsApi($this->sender)
            ->post("/api/v1/proposals/{$proposal->id}", ['_method' => 'PATCH', 'data' => ['type' => 'proposal'], 'file' => $this->docxUpload('v2.docx')], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.attributes.originalFilename', 'v2.docx');

        Storage::disk('local')->assertMissing($proposal->file_path);
    }

    public function test_patch_is_only_allowed_on_your_own_pending_proposal()
    {
        $graded = Proposal::factory()->finished(User::factory()->scorer()->create())->create(['sender_id' => $this->sender->id]);
        $someoneElses = Proposal::factory()->create();

        $this->actingAsApi($this->sender)->patchJson("/api/v1/proposals/{$graded->id}", ['data' => ['attributes' => ['title' => 'X']]])->assertForbidden();
        $this->actingAsApi($this->sender)->patchJson("/api/v1/proposals/{$someoneElses->id}", ['data' => ['attributes' => ['title' => 'X']]])->assertForbidden();
        $this->actingAsApi(User::factory()->admin()->create())
            ->patchJson("/api/v1/proposals/{$someoneElses->id}", ['data' => ['attributes' => ['title' => 'Fixed by admin']]])
            ->assertOk();
    }

    public function test_the_policy_answers_403_json_and_the_refusal_is_audited()
    {
        $someoneElses = Proposal::factory()->create();

        $this->actingAsApi($this->sender)
            ->patchJson("/api/v1/proposals/{$someoneElses->id}", ['data' => ['attributes' => ['title' => 'Hacked']]])
            ->assertForbidden()
            ->assertExactJson(['message' => 'You are not authorized to update that resource.', 'status' => 403]);

        $this->assertDatabaseHas('audit_logs', ['action' => 'access_denied', 'user_id' => $this->sender->id, 'details' => "PATCH api/v1/proposals/{$someoneElses->id} (update)"]);
        $this->assertNotSame('Hacked', $someoneElses->fresh()->title);
    }

    public function test_delete_rules()
    {
        $scorer = User::factory()->scorer()->create();
        $grading = Proposal::factory()->grading($scorer)->create(['sender_id' => $this->sender->id]);
        $someoneElses = Proposal::factory()->create();

        $this->actingAsApi($this->sender)->deleteJson("/api/v1/proposals/{$grading->id}")->assertForbidden();
        $this->actingAsApi($this->sender)->deleteJson("/api/v1/proposals/{$someoneElses->id}")->assertForbidden();
        $this->actingAsApi($scorer)->deleteJson("/api/v1/proposals/{$grading->id}")->assertForbidden();

        $this->actingAsApi(User::factory()->admin()->create())->deleteJson("/api/v1/proposals/{$grading->id}")->assertOk();
        $this->assertSoftDeleted($grading);
    }
}
