<?php

namespace Tests\Feature;

use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Proponent → Submitted Proposals: every own proposal, ten to a page, filtered by status and title; My Proposals
 * keeps only the latest few with counts over all of them.
 */
class SenderProposalListTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_own_proposals_are_listed_newest_first_ten_to_a_page()
    {
        $sender = User::factory()->sender()->create();
        Proposal::factory()->count(12)->for($sender, 'sender')
            ->sequence(fn ($s) => ['title' => 'Proposal '.($s->index + 1), 'submitted_at' => now()->subDays(12 - $s->index)])
            ->create();

        $first = $this->actingAs($sender)->getJson(route('sender.proposals.browse'));
        $second = $this->actingAs($sender)->getJson(route('sender.proposals.browse', ['page' => 2]));

        $first->assertOk()
            ->assertJsonPath('proposals.total', 12)
            ->assertJsonPath('proposals.last_page', 2)
            ->assertJsonCount(10, 'proposals.data')
            ->assertJsonPath('proposals.data.0.title', 'Proposal 12')
            ->assertJsonPath('proposals.data.0.progress.0.key', 'submitted');
        $second->assertOk()->assertJsonCount(2, 'proposals.data')->assertJsonPath('proposals.data.1.title', 'Proposal 1');
    }

    public function test_the_list_can_be_narrowed_by_status_and_title()
    {
        $sender = User::factory()->sender()->create();
        $scorer = User::factory()->scorer()->create();
        Proposal::factory()->for($sender, 'sender')->create(['title' => 'Women in agriculture']);
        Proposal::factory()->for($sender, 'sender')->finished($scorer)->create(['title' => 'Women in IT']);
        Proposal::factory()->for($sender, 'sender')->finished($scorer)->create(['title' => 'Coastal clean-up']);

        $response = $this->actingAs($sender)->getJson(route('sender.proposals.browse', ['status' => 'finished', 'search' => 'women']));

        $response->assertOk()->assertJsonCount(1, 'proposals.data')->assertJsonPath('proposals.data.0.title', 'Women in IT');
    }

    public function test_only_the_proponents_own_proposals_appear()
    {
        $sender = User::factory()->sender()->create();
        Proposal::factory()->for($sender, 'sender')->create(['title' => 'Mine']);
        Proposal::factory()->create(['title' => 'Someone else’s']);

        $this->actingAs($sender)->getJson(route('sender.proposals.browse'))
            ->assertOk()
            ->assertJsonPath('proposals.total', 1)
            ->assertJsonPath('proposals.data.0.title', 'Mine');
    }

    public function test_an_unknown_status_is_rejected()
    {
        $sender = User::factory()->sender()->create();

        $this->actingAs($sender)->getJson(route('sender.proposals.browse', ['status' => 'archived']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => 'The selected status is invalid.']);
    }

    public function test_only_proponents_can_open_the_list()
    {
        $this->getJson(route('sender.proposals.browse'))->assertUnauthorized();
        $this->actingAs(User::factory()->scorer()->create())->getJson(route('sender.proposals.browse'))->assertForbidden();
    }

    public function test_my_proposals_shows_the_latest_five_with_counts_over_all()
    {
        $sender = User::factory()->sender()->create();
        $scorer = User::factory()->scorer()->create();
        Proposal::factory()->count(6)->for($sender, 'sender')->create();
        Proposal::factory()->for($sender, 'sender')->finished($scorer)->create();

        $this->actingAs($sender)->getJson(route('sender.proposals.index'))
            ->assertOk()
            ->assertJsonCount(5, 'proposals')
            ->assertJsonPath('stats.total', 7)
            ->assertJsonPath('stats.pending', 6)
            ->assertJsonPath('stats.finished', 1);
    }
}
