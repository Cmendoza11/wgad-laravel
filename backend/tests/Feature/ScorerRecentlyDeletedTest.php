<?php

namespace Tests\Feature;

use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Models\Question;
use App\Models\User;
use App\Services\Gad\QuestionSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A scorer can delete a proposal from their lists; it waits in "Recently deleted" (and the admin's Recycle Bin)
 * and comes back exactly as it was.
 */
class ScorerRecentlyDeletedTest extends TestCase
{
    use RefreshDatabase;

    private User $scorer;

    protected function setUp(): void
    {
        parent::setUp();

        app(QuestionSync::class)->sync();
        $this->scorer = User::factory()->scorer()->create();
    }

    public function test_a_deleted_proposal_can_be_restored_with_its_scores()
    {
        $proposal = Proposal::factory()->grading($this->scorer)->create(['title' => 'IT Day Testing']);
        $item = Question::where('item_code', '1')->firstOrFail();
        $this->actingAs($this->scorer)->putJson(route('scoring.scores.save', [$proposal, $item]), ['score' => 2])->assertSuccessful();

        $this->actingAs($this->scorer)->deleteJson(route('scoring.destroy', $proposal))
            ->assertOk()
            ->assertJsonPath('message', "'IT Day Testing' was moved to Recently deleted. You can restore it from there.");

        $this->assertSoftDeleted($proposal);
        $this->assertSame([], $this->actingAs($this->scorer)->getJson(route('scoring.index'))->json('proposals.data'));
        $this->actingAs($this->scorer)->getJson(route('scoring.deleted.index'))->assertJsonPath('proposals.data.0.id', $proposal->id);
        $this->assertDatabaseHas('deleted_records', ['record_type' => 'proposal', 'record_id' => $proposal->id, 'deleted_by' => $this->scorer->id, 'restored_at' => null]);

        $this->actingAs($this->scorer)->postJson(route('scoring.deleted.restore', $proposal))->assertOk();

        $proposal->refresh();
        $this->assertFalse($proposal->trashed());
        $this->assertSame(ProposalStatus::NowGrading, $proposal->status);
        $this->assertSame(2.0, $proposal->scores()->where('question_id', $item->id)->value('score'));
        $this->assertSame([], $this->actingAs($this->scorer)->getJson(route('scoring.deleted.index'))->json('proposals.data'));
        $this->assertDatabaseMissing('deleted_records', ['record_id' => $proposal->id, 'restored_at' => null]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'proposal_restored', 'proposal_id' => $proposal->id]);
    }

    public function test_only_its_own_scorer_can_delete_see_or_restore_a_proposal()
    {
        $proposal = Proposal::factory()->grading($this->scorer)->create();
        $other = User::factory()->scorer()->create();
        $sender = User::factory()->sender()->create();

        $this->actingAs($other)->deleteJson(route('scoring.destroy', $proposal))->assertForbidden();
        $this->actingAs($sender)->deleteJson(route('scoring.destroy', $proposal))->assertForbidden();

        $proposal->delete();

        $this->assertSame([], $this->actingAs($other)->getJson(route('scoring.deleted.index'))->json('proposals.data'));
        $this->actingAs($other)->postJson(route('scoring.deleted.restore', $proposal))->assertForbidden();
        $this->assertSoftDeleted($proposal);
    }
}
