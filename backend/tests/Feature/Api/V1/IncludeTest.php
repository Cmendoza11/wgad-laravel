<?php

namespace Tests\Feature\Api\V1;

use App\Models\Office;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IncludeTest extends TestCase
{
    use RefreshDatabase;

    public function test_relationships_are_only_added_when_requested()
    {
        $sender = User::factory()->sender()->create(['name' => 'Ana Cruz']);
        $office = Office::factory()->create();
        $proposal = Proposal::factory()->create(['sender_id' => $sender->id, 'office_id' => $office->id]);

        $this->actingAs($sender, 'api')->getJson('/api/v1/proposals')->assertJsonMissingPath('data.0.includes');

        $this->actingAs($sender, 'api')->getJson('/api/v1/proposals?include=proponent')
            ->assertJsonPath('data.0.includes.proponent.attributes.name', 'Ana Cruz')
            ->assertJsonMissingPath('data.0.includes.office');

        $this->actingAs($sender, 'api')->getJson("/api/v1/proposals/{$proposal->id}?include=proponent,office,unknown")
            ->assertJsonPath('data.includes.proponent.id', $sender->id)
            ->assertJsonPath('data.includes.office.attributes.code', $office->code);
    }

    public function test_a_proponents_included_proposals_are_limited_to_what_the_viewer_may_see()
    {
        $scorer = User::factory()->scorer()->create();
        $sender = User::factory()->sender()->create();
        $assigned = Proposal::factory()->grading($scorer)->create(['sender_id' => $sender->id]);
        Proposal::factory()->create(['sender_id' => $sender->id]); // same proponent, not assigned to this scorer

        $this->actingAs($scorer, 'api')->getJson("/api/v1/proponents/{$sender->id}?include=proposals")
            ->assertOk()
            ->assertJsonCount(1, 'data.includes')
            ->assertJsonPath('data.includes.0.id', $assigned->id);
    }
}
