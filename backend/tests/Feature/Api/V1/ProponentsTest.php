<?php

namespace Tests\Feature\Api\V1;

use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProponentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_lists_only_proponents_of_visible_proposals()
    {
        $scorer = User::factory()->scorer()->create();
        $assigned = Proposal::factory()->grading($scorer)->create();
        Proposal::factory()->create();
        User::factory()->sender()->create(); // no proposals: never a proponent

        $this->actingAs($scorer, 'api')->getJson('/api/v1/proponents')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $assigned->sender_id)
            ->assertJsonPath('data.0.type', 'user')
            ->assertJsonStructure(['data' => [['attributes' => ['name', 'email', 'createdAt']]], 'meta']);

        $this->actingAs(User::factory()->admin()->create(), 'api')->getJson('/api/v1/proponents')->assertJsonCount(2, 'data');
    }

    public function test_show_hides_proponents_outside_the_visible_set()
    {
        $sender = User::factory()->sender()->create();
        Proposal::factory()->create(['sender_id' => $sender->id]);
        $stranger = Proposal::factory()->create()->sender_id;

        $this->actingAs($sender, 'api')->getJson("/api/v1/proponents/{$sender->id}")
            ->assertOk()
            ->assertJsonPath('data.links.self', route('api.v1.proponents.show', $sender->id));
        $this->actingAs($sender, 'api')->getJson("/api/v1/proponents/{$stranger}")->assertNotFound();
    }

    public function test_account_dates_only_appear_on_the_proponents_endpoints()
    {
        $sender = User::factory()->sender()->create();
        $proposal = Proposal::factory()->create(['sender_id' => $sender->id]);

        $this->actingAs($sender, 'api')->getJson("/api/v1/proponents/{$sender->id}")->assertJsonStructure(['data' => ['attributes' => ['createdAt']]]);
        $this->actingAs($sender, 'api')->getJson('/api/v1/auth/me')->assertJsonMissingPath('data.attributes');
        $this->actingAs($sender, 'api')->getJson("/api/v1/proposals/{$proposal->id}")
            ->assertJsonPath('data.relationships.proponent.links.self', route('api.v1.proponents.show', $sender->id));
    }

    public function test_long_text_is_left_out_of_lists()
    {
        $sender = User::factory()->sender()->create();
        $proposal = Proposal::factory()->create(['sender_id' => $sender->id, 'scoring_notes' => 'Needs sex-disaggregated data.']);

        $this->actingAs($sender, 'api')->getJson('/api/v1/proposals')->assertJsonMissingPath('data.0.attributes.scoringNotes');
        $this->actingAs($sender, 'api')->getJson("/api/v1/proposals/{$proposal->id}")->assertJsonPath('data.attributes.scoringNotes', 'Needs sex-disaggregated data.');
    }
}
