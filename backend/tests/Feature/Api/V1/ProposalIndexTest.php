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

        $ids = fn (User $user) => collect($this->actingAs($user, 'api')->getJson('/api/v1/proposals')->assertOk()->json())->pluck('id')->sort()->values()->all();

        $this->assertSame([$own->id], $ids($sender));
        $this->assertSame([$assigned->id], $ids($scorer));
        $this->assertSame([$own->id, $assigned->id, $other->id], $ids(User::factory()->admin()->create()));
    }
}
