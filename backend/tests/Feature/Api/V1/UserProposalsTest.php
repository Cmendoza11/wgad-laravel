<?php

namespace Tests\Feature\Api\V1;

use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserProposalsTest extends TestCase
{
    use RefreshDatabase;

    public function test_lists_one_users_proposals_with_filters()
    {
        $admin = User::factory()->admin()->create();
        $scorer = User::factory()->scorer()->create();
        $sender = User::factory()->sender()->create();
        $pending = Proposal::factory()->create(['sender_id' => $sender->id]);
        $finished = Proposal::factory()->finished($scorer)->create(['sender_id' => $sender->id]);
        Proposal::factory()->create();

        $ids = fn (string $query = '') => collect($this->actingAs($admin, 'api')->getJson("/api/v1/users/{$sender->id}/proposals{$query}")->assertOk()->json('data'))
            ->pluck('id')->sort()->values()->all();

        $this->assertSame([$pending->id, $finished->id], $ids());
        $this->assertSame([$finished->id], $ids('?status=finished'));
    }

    public function test_only_visible_proposals_of_a_visible_proponent()
    {
        $scorer = User::factory()->scorer()->create();
        $sender = User::factory()->sender()->create();
        $assigned = Proposal::factory()->grading($scorer)->create(['sender_id' => $sender->id]);
        Proposal::factory()->create(['sender_id' => $sender->id]);
        $stranger = Proposal::factory()->create()->sender_id;

        $this->actingAs($scorer, 'api')->getJson("/api/v1/users/{$sender->id}/proposals")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $assigned->id);
        $this->actingAs($scorer, 'api')->getJson("/api/v1/users/{$stranger}/proposals")->assertNotFound();
    }
}
