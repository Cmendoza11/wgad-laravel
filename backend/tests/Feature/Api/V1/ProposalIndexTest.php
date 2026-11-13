<?php

namespace Tests\Feature\Api\V1;

use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProposalIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_api_is_versioned_under_v1()
    {
        $this->assertSame(url('/api/v1/proposals'), route('api.v1.proposals.index'));
    }

    public function test_guests_get_401_json()
    {
        $this->getJson('/api/v1/proposals')->assertUnauthorized()->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_each_user_only_lists_the_proposals_they_may_see()
    {
        $sender = User::factory()->sender()->create();
        $scorer = User::factory()->scorer()->create();
        $own = Proposal::factory()->create(['sender_id' => $sender->id]);
        $assigned = Proposal::factory()->grading($scorer)->create();
        $other = Proposal::factory()->create();

        $ids = fn (User $user) => collect($this->actingAs($user, 'api')->getJson('/api/v1/proposals')->assertOk()->json('data'))
            ->pluck('id')->sort()->values()->all();

        $this->assertSame([$own->id], $ids($sender));
        $this->assertSame([$assigned->id], $ids($scorer));
        $this->assertSame([$own->id, $assigned->id, $other->id], $ids(User::factory()->admin()->create()));
    }

    public function test_the_list_is_paginated_15_per_page()
    {
        Proposal::factory(20)->create();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'api')->getJson('/api/v1/proposals')
            ->assertOk()
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('meta.total', 20)
            ->assertJsonStructure(['data', 'links' => ['first', 'last', 'prev', 'next'], 'meta' => ['current_page', 'last_page', 'per_page']]);

        $this->actingAs($admin, 'api')->getJson('/api/v1/proposals?page=2')->assertJsonCount(5, 'data');
    }

    public function test_a_proposal_has_a_json_api_style_payload_without_storage_paths()
    {
        $sender = User::factory()->sender()->create();
        $proposal = Proposal::factory()->create(['sender_id' => $sender->id, 'title' => 'Women in Agriculture']);

        $this->actingAs($sender, 'api')->getJson("/api/v1/proposals/{$proposal->id}")
            ->assertOk()
            ->assertJsonPath('data.type', 'proposal')
            ->assertJsonPath('data.id', $proposal->id)
            ->assertJsonPath('data.attributes.title', 'Women in Agriculture')
            ->assertJsonPath('data.attributes.status', 'pending')
            ->assertJsonPath('data.relationships.proponent.data', ['type' => 'user', 'id' => $sender->id])
            ->assertJsonPath('data.links.self', route('api.v1.proposals.show', $proposal))
            ->assertJsonMissingPath('data.attributes.file_path')
            ->assertJsonMissingPath('data.attributes.filePath');
    }

    public function test_show_answers_404_for_unknown_and_403_for_someone_elses_proposal()
    {
        $sender = User::factory()->sender()->create();
        $theirs = Proposal::factory()->create();

        $this->actingAs($sender, 'api')->getJson('/api/v1/proposals/9999')->assertNotFound();
        $this->actingAs($sender, 'api')->getJson("/api/v1/proposals/{$theirs->id}")->assertForbidden();
    }
}
