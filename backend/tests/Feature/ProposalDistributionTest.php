<?php

namespace Tests\Feature;

use App\Enums\ProposalStatus;
use App\Models\Office;
use App\Models\Proposal;
use App\Models\Question;
use App\Models\User;
use App\Services\Gad\QuestionSync;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesDocxFiles;
use Tests\TestCase;

/**
 * The main scorer receives every new proposal and shares the work out: they pass proposals (one or a batch) to
 * other scorers, who score them and submit them back. Only the main scorer returns them to the proponent.
 */
class ProposalDistributionTest extends TestCase
{
    use CreatesDocxFiles, RefreshDatabase;

    private User $main;

    private User $helper;

    private User $sender;

    private Office $office;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        app(QuestionSync::class)->sync();

        $this->main = User::factory()->scorer()->create(['name' => 'Jamael Bantog']);
        $this->helper = User::factory()->scorer()->create(['name' => 'Helper Scorer']);
        $this->office = Office::factory()->create();
        $this->sender = User::factory()->sender()->create(['office_id' => $this->office->id]);
        Settings::put(['main_scorer_id' => $this->main->id]);
    }

    public function test_new_proposals_go_to_the_main_scorer_even_when_others_are_free()
    {
        Proposal::factory()->grading($this->main)->count(3)->create();

        $proposal = $this->submit('IT Day 2026');

        $this->assertSame($this->main->id, $proposal->assigned_scorer_id);
        $this->assertSame(ProposalStatus::Pending, $proposal->status);
    }

    public function test_the_main_scorer_passes_a_batch_to_a_helper_who_scores_and_submits_back()
    {
        $first = $this->submit('IT Day 2026');
        $second = $this->submit('Coastal Cleanup');

        $this->actingAs($this->main)->getJson(route('scoring.proposals.index'))
            ->assertJsonPath('canDistribute', true)
            ->assertJsonPath('mainScorerId', $this->main->id);

        $this->actingAs($this->main)
            ->postJson(route('scoring.proposals.transfer'), ['proposal_ids' => [$first->id, $second->id], 'scorer_id' => $this->helper->id, 'note' => 'Please help with these.'])
            ->assertOk()
            ->assertJsonPath('message', '2 proposals were passed to Helper Scorer.');

        $first->refresh();
        $this->assertSame($this->helper->id, $first->assigned_scorer_id);
        $this->assertSame($this->main->id, $first->delegated_by);
        $this->assertStringContainsString('passed 2 proposals to you to score. Note: Please help with these.', $this->helper->notifications()->sole()->data['message']);

        // The helper sees them; the main scorer still sees them too, marked as being with the helper.
        $this->actingAs($this->helper)->getJson(route('scoring.proposals.index'))
            ->assertJsonPath('proposals.total', 2)
            ->assertJsonPath('canDistribute', false);
        $this->actingAs($this->main)->getJson(route('scoring.proposals.index'))
            ->assertJsonPath('proposals.total', 2)
            ->assertJsonPath('proposals.data.0.with_helper', true)
            ->assertJsonPath('proposals.data.0.scorer.name', 'Helper Scorer');

        // Team review: the main scorer follows what the helpers have; helpers have no team page.
        $this->actingAs($this->main)->getJson(route('user'))->assertJsonPath('user.is_main_scorer', true);
        $this->actingAs($this->helper)->getJson(route('user'))->assertJsonPath('user.is_main_scorer', false);
        $this->actingAs($this->main)->getJson(route('scoring.team'))
            ->assertJsonPath('withHelpers.total', 2)
            ->assertJsonPath('toReview.total', 0);
        $this->actingAs($this->helper)->getJson(route('scoring.team'))->assertForbidden();

        // Helpers do not share work out themselves.
        $this->actingAs($this->helper)
            ->postJson(route('scoring.proposals.transfer'), ['proposal_ids' => [$first->id], 'scorer_id' => $this->main->id])
            ->assertForbidden();

        // The helper accepts and scores every criterion, but cannot return it to the proponent...
        $this->actingAs($this->helper)->postJson(route('scoring.proposals.accept', $first))->assertOk();
        $this->scoreEverything($first, $this->helper);
        $this->actingAs($this->helper)->getJson(route('scoring.show', $first))
            ->assertJsonPath('canReturn', false)
            ->assertJsonPath('canSubmitToMain', true)
            ->assertJsonPath('delegation.main_scorer.name', 'Jamael Bantog');
        $this->actingAs($this->helper)->postJson(route('scoring.finalize', $first))->assertForbidden();

        // ...they submit it to the main scorer, who reviews it and returns it.
        $this->actingAs($this->helper)->postJson(route('scoring.submit-to-main', $first))->assertOk();

        $first->refresh();
        $this->assertSame($this->main->id, $first->assigned_scorer_id);
        $this->assertNull($first->delegated_by);
        $this->assertSame($this->helper->id, $first->helper_scorer_id);
        $this->assertNotNull($first->helper_submitted_at);
        $this->assertContains('Scored proposal to review', $this->main->notifications()->get()->pluck('data.title')->all());
        $this->actingAs($this->main)->getJson(route('scoring.team'))
            ->assertJsonPath('toReview.total', 1)
            ->assertJsonPath('toReview.data.0.helper.name', 'Helper Scorer')
            ->assertJsonPath('toReview.data.0.stage', 'scored')
            ->assertJsonPath('withHelpers.total', 1);

        $this->actingAs($this->main)->getJson(route('scoring.show', $first))
            ->assertJsonPath('canReturn', true)
            ->assertJsonPath('delegation.helper.name', 'Helper Scorer');
        $this->actingAs($this->main)->postJson(route('scoring.finalize', $first))->assertOk();

        $this->assertSame(ProposalStatus::Finished, $first->fresh()->status);
        // The helper keeps the proposal they scored in "Scored proposals".
        $this->actingAs($this->helper)->getJson(route('scoring.history'))->assertJsonPath('records.data.0.title', 'IT Day 2026');
    }

    public function test_the_main_scorer_can_take_a_proposal_back_and_others_cannot_share_out_work()
    {
        $proposal = $this->submit('IT Day 2026');
        $other = User::factory()->scorer()->create();

        $this->actingAs($this->main)->postJson(route('scoring.proposals.transfer'), ['proposal_ids' => [$proposal->id], 'scorer_id' => $this->helper->id])->assertOk();
        $this->actingAs($other)->postJson(route('scoring.proposals.transfer'), ['proposal_ids' => [$proposal->id], 'scorer_id' => $other->id])->assertForbidden();

        $this->actingAs($this->main)->postJson(route('scoring.proposals.transfer'), ['proposal_ids' => [$proposal->id], 'scorer_id' => $this->main->id])->assertOk();

        $proposal->refresh();
        $this->assertSame($this->main->id, $proposal->assigned_scorer_id);
        $this->assertNull($proposal->delegated_by);

        // Only open proposals move, and only to an active scorer.
        $finished = Proposal::factory()->finished($this->main)->create();
        $this->actingAs($this->main)->postJson(route('scoring.proposals.transfer'), ['proposal_ids' => [$finished->id], 'scorer_id' => $this->helper->id])->assertForbidden();
        $this->actingAs($this->main)->postJson(route('scoring.proposals.transfer'), ['proposal_ids' => [$proposal->id], 'scorer_id' => $this->sender->id])
            ->assertJsonValidationErrors(['scorer_id' => 'Pick an active GAD scorer.']);
    }

    private function submit(string $title): Proposal
    {
        $this->actingAs($this->sender)->postJson(route('sender.proposals.store'), [
            'title' => $title,
            'office_id' => $this->office->id,
            'budget' => 25000,
            'file' => $this->docxUpload(),
        ])->assertSuccessful();

        return Proposal::where('title', $title)->sole();
    }

    private function scoreEverything(Proposal $proposal, User $scorer): void
    {
        foreach (Question::active()->get() as $q) {
            if ($q->parent_code !== null || Question::where('parent_code', $q->item_code)->doesntExist()) {
                $this->actingAs($scorer)->putJson(route('scoring.scores.save', [$proposal, $q]), ['score' => 0])->assertSuccessful();
            }
        }
    }
}
