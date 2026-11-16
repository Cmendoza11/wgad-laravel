<?php

namespace Tests\Feature;

use App\Enums\GadRating;
use App\Enums\ProposalStatus;
use App\Models\Office;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Gad\QuestionSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The scorer's lists load a page at a time and filter in the database, so they stay fast as proposals pile up.
 */
class ScorerListsTest extends TestCase
{
    use RefreshDatabase;

    private User $scorer;

    protected function setUp(): void
    {
        parent::setUp();

        app(QuestionSync::class)->sync();
        $this->scorer = User::factory()->scorer()->create();
    }

    public function test_to_score_is_paginated_and_filtered()
    {
        $ccs = Office::factory()->create(['code' => 'CCS']);
        Proposal::factory()->grading($this->scorer)->count(10)->create();
        Proposal::factory()->grading($this->scorer)->create(['title' => 'IT Day 2026', 'office_id' => $ccs->id]);
        Proposal::factory()->grading(User::factory()->scorer()->create())->create(['title' => 'IT Day of another scorer']);

        $this->actingAs($this->scorer)->getJson(route('scoring.index'))
            ->assertJsonPath('proposals.total', 11)
            ->assertJsonPath('proposals.per_page', 9)
            ->assertJsonCount(9, 'proposals.data');
        $this->actingAs($this->scorer)->getJson(route('scoring.index', ['page' => 2]))->assertJsonCount(2, 'proposals.data');

        $this->actingAs($this->scorer)->getJson(route('scoring.index', ['search' => 'IT Day']))
            ->assertJsonPath('proposals.total', 1)
            ->assertJsonPath('proposals.data.0.title', 'IT Day 2026');
        $this->actingAs($this->scorer)->getJson(route('scoring.index', ['office_id' => $ccs->id]))->assertJsonPath('proposals.total', 1);
        $this->actingAs($this->scorer)->getJson(route('scoring.index', ['progress' => 'not_started']))->assertJsonPath('proposals.total', 11);
        $this->actingAs($this->scorer)->getJson(route('scoring.index', ['progress' => 'ready']))->assertJsonPath('proposals.total', 0);
    }

    public function test_the_proposals_board_loads_every_stage_in_one_request()
    {
        Proposal::factory()->create(['assigned_scorer_id' => $this->scorer->id, 'title' => 'New one']);
        Proposal::factory()->grading($this->scorer)->count(7)->create();
        Proposal::factory()->finished($this->scorer)->create();
        Proposal::factory()->rejected($this->scorer)->create();
        Proposal::factory()->grading(User::factory()->scorer()->create())->create(); // someone else's

        $this->actingAs($this->scorer)->getJson(route('scoring.proposals.board', ['pages' => ['accepted' => 2]]))
            ->assertOk()
            ->assertJsonPath('groups.pending.total', 1)
            ->assertJsonPath('groups.pending.data.0.title', 'New one')
            ->assertJsonPath('groups.pending.data.0.stage', 'pending')
            ->assertJsonPath('groups.accepted.total', 7)
            ->assertJsonPath('groups.accepted.current_page', 2)
            ->assertJsonCount(2, 'groups.accepted.data')
            ->assertJsonPath('groups.finished.total', 1)
            ->assertJsonPath('groups.rejected.total', 1)
            ->assertJsonPath('counts.accepted', 7)
            ->assertJsonPath('counts.all', 10);
    }

    public function test_scored_proposals_are_paginated_filtered_and_summarised()
    {
        $finished = fn (array $attributes) => Proposal::factory()->grading($this->scorer)->create([
            'status' => ProposalStatus::Finished,
            'returned_at' => now(),
            ...$attributes,
        ]);
        $finished(['title' => 'IT Day 2026', 'total_score' => 13.5, 'rating' => GadRating::GenderSensitive]);
        $finished(['title' => 'Coastal Cleanup', 'total_score' => 3.0, 'rating' => GadRating::Invisible]);

        $this->actingAs($this->scorer)->getJson(route('scoring.history'))
            ->assertJsonPath('records.total', 2)
            ->assertJsonPath('stats.count', 2)
            ->assertJsonPath('stats.average', 8.25);

        $this->actingAs($this->scorer)->getJson(route('scoring.history', ['rating' => 'gender_sensitive']))
            ->assertJsonPath('records.total', 1)
            ->assertJsonPath('records.data.0.title', 'IT Day 2026')
            ->assertJsonPath('records.data.0.gad_remark', 'Proposed project is gender-sensitive with 13.5 GAD Score (Project passes the GAD test).')
            ->assertJsonPath('stats.count', 2);

        $this->actingAs($this->scorer)->getJson(route('scoring.history', ['search' => 'coastal']))->assertJsonPath('records.total', 1);
        $this->actingAs($this->scorer)->getJson(route('scoring.history', ['rating' => 'not-a-rating']))->assertJsonValidationErrors('rating');
    }
}
