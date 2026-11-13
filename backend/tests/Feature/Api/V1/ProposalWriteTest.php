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
        $response = $this->actingAs($this->sender, 'api')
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
        $this->actingAs($this->sender, 'api')
            ->postJson('/api/v1/proposals', ['data' => ['attributes' => ['title' => '', 'budget' => -5]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['data.attributes.title', 'data.attributes.budget', 'data.relationships.office.data.id', 'file']);

        $this->actingAs($this->sender, 'api')
            ->post('/api/v1/proposals', $this->body([], ['office' => ['data' => ['id' => 9999]]]) + ['file' => $this->docxUpload()], ['Accept' => 'application/json'])
            ->assertJsonValidationErrors(['data.relationships.office.data.id' => 'active college or office']);
    }

    public function test_only_an_administrator_may_submit_for_another_proponent()
    {
        $other = User::factory()->sender()->create();
        $onBehalf = $this->body([], ['proponent' => ['data' => ['id' => $other->id]]]);

        $this->actingAs($this->sender, 'api')
            ->post('/api/v1/proposals', $onBehalf + ['file' => $this->docxUpload()], ['Accept' => 'application/json'])
            ->assertForbidden();
        $this->actingAs(User::factory()->scorer()->create(), 'api')
            ->post('/api/v1/proposals', $this->body() + ['file' => $this->docxUpload()], ['Accept' => 'application/json'])
            ->assertForbidden();

        $this->actingAs(User::factory()->admin()->create(), 'api')
            ->post('/api/v1/proposals', $onBehalf + ['file' => $this->docxUpload()], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.relationships.proponent.data.id', $other->id);
    }
}
