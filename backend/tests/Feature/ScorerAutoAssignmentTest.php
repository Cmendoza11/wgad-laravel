<?php

namespace Tests\Feature;

use App\Enums\ProposalStatus;
use App\Models\Office;
use App\Models\Proposal;
use App\Models\Question;
use App\Models\User;
use App\Services\Gad\Ai\AiRunStore;
use App\Services\Gad\QuestionSync;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesDocxFiles;
use Tests\TestCase;

/**
 * A submitted proposal is offered to a scorer automatically (Admin → Settings can turn this off). It waits in the
 * scorer's "Proposals" list until they accept it (it moves to "To score") or reject it with a reason.
 */
class ScorerAutoAssignmentTest extends TestCase
{
    use CreatesDocxFiles, RefreshDatabase;

    private User $sender;

    private Office $office;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        app(QuestionSync::class)->sync();

        $this->office = Office::factory()->create();
        $this->sender = User::factory()->sender()->create(['office_id' => $this->office->id]);
    }

    public function test_a_new_proposal_waits_in_the_scorers_proposals_until_accepted()
    {
        $busy = User::factory()->scorer()->create();
        Proposal::factory()->grading($busy)->create();
        $free = User::factory()->scorer()->create();
        $admin = User::factory()->admin()->create();

        $proposal = $this->submit('IT Day Testing');

        $this->assertSame(ProposalStatus::Pending, $proposal->status);
        $this->assertSame($free->id, $proposal->assigned_scorer_id);
        $this->assertNull($proposal->accepted_at);
        $this->assertStringContainsString("sent to {$free->name} to accept or reject", $admin->notifications()->sole()->data['message']);
        $this->assertSame('New proposal to review', $free->notifications()->sole()->data['title']);

        // In "Proposals" as pending, not yet in "To score".
        $this->actingAs($free)->getJson(route('scoring.proposals.index'))
            ->assertJsonPath('proposals.data.0.id', $proposal->id)
            ->assertJsonPath('proposals.data.0.stage', 'pending')
            ->assertJsonPath('counts.pending', 1);
        $this->assertSame([], $this->actingAs($free)->getJson(route('scoring.index'))->json('proposals.data'));

        $this->actingAs($free)->postJson(route('scoring.proposals.accept', $proposal))->assertOk();

        $proposal->refresh();
        $this->assertSame(ProposalStatus::NowGrading, $proposal->status);
        $this->assertNotNull($proposal->accepted_at);
        $this->assertNull(app(AiRunStore::class)->get($proposal->id), 'the AI waits for "Use WGAD Assistant"');
        $this->assertSame('Your proposal was accepted', $this->sender->notifications()->sole()->data['title']);
        $this->actingAs($free)->getJson(route('scoring.index'))->assertJsonPath('proposals.data.0.id', $proposal->id);
        $this->actingAs($free)->getJson(route('scoring.proposals.index', ['stage' => 'accepted']))->assertJsonPath('proposals.total', 1);
        $this->actingAs($this->sender)->getJson(route('sender.proposals.index'))->assertJsonPath('proposals.0.stage', 'accepted');

        // Only a pending proposal can be accepted or rejected, and only by its scorer.
        $this->actingAs($free)->postJson(route('scoring.proposals.accept', $proposal))->assertForbidden();
        $another = $this->submit('Another proposal');
        $outsider = User::factory()->scorer()->create();
        $this->actingAs($outsider)->postJson(route('scoring.proposals.reject', $another), ['reason' => 'incomplete'])->assertForbidden();
        $this->actingAs($outsider)->postJson(route('scoring.proposals.accept', $another))->assertForbidden();
    }

    public function test_a_rejected_proposal_tells_the_proponent_why_and_can_be_revised()
    {
        $scorer = User::factory()->scorer()->create();
        $proposal = $this->submit('IT Day Testing');

        $this->actingAs($scorer)->postJson(route('scoring.proposals.reject', $proposal), ['reason' => 'other'])
            ->assertJsonValidationErrors(['note' => 'Explain the problem in the note when the reason is "Other".']);
        $this->actingAs($scorer)->postJson(route('scoring.proposals.reject', $proposal), ['reason' => 'incomplete', 'note' => 'Add the budget table.'])
            ->assertOk();

        $proposal->refresh();
        $this->assertSame(ProposalStatus::Rejected, $proposal->status);
        $why = 'The proposal is incomplete: required parts (objectives, activities, budget or monitoring plan) are missing. Add the budget table.';
        $this->assertStringContainsString($why, $this->sender->notifications()->sole()->data['message']);
        $this->actingAs($this->sender)->getJson(route('sender.proposals.index'))
            ->assertJsonPath('proposals.0.stage', 'rejected')
            ->assertJsonPath('proposals.0.rejection_text', $why)
            ->assertJsonPath('stats.rejected', 1);
        $this->actingAs($scorer)->getJson(route('scoring.proposals.index', ['stage' => 'rejected']))
            ->assertJsonPath('proposals.data.0.rejection_text', $why);

        // The proponent fixes it and sends a revision, which goes back to the same scorer for another look.
        User::factory()->scorer()->create();
        $this->actingAs($this->sender)->postJson(route('sender.proposals.revise', $proposal), ['file' => $this->docxUpload()])->assertOk();

        $proposal->refresh();
        $this->assertSame(ProposalStatus::Pending, $proposal->status);
        $this->assertSame(2, $proposal->revision);
        $this->assertSame($scorer->id, $proposal->assigned_scorer_id);
        $this->assertNull($proposal->rejection_reason);
        $this->assertSame("Rejected: {$why}", $proposal->revisions()->sole()->scoring_notes);
        // A rejected round was never scored, so it is not in "Scored proposals".
        $this->actingAs($scorer)->getJson(route('scoring.history'))->assertJsonPath('records.total', 0);
    }

    public function test_a_revision_goes_back_to_the_scorer_of_the_previous_round()
    {
        $first = User::factory()->scorer()->create();
        $proposal = $this->submit('IT Day Testing');
        $this->assertSame($first->id, $proposal->assigned_scorer_id);
        User::factory()->scorer()->create(); // idle, but did not score the first round

        $this->actingAs($first)->postJson(route('scoring.proposals.accept', $proposal))->assertOk();
        foreach (Question::active()->get() as $q) {
            if ($q->parent_code !== null || Question::where('parent_code', $q->item_code)->doesntExist()) {
                $this->actingAs($first)->putJson(route('scoring.scores.save', [$proposal, $q]), ['score' => 0])->assertSuccessful();
            }
        }
        $this->actingAs($first)->postJson(route('scoring.finalize', $proposal))->assertOk();
        Proposal::factory()->grading($first)->count(2)->create(); // busier than the idle scorer now

        $this->actingAs($this->sender)->postJson(route('sender.proposals.revise', $proposal), ['file' => $this->docxUpload()])->assertOk();

        $proposal->refresh();
        $this->assertSame(2, $proposal->revision);
        $this->assertSame(ProposalStatus::Pending, $proposal->status);
        $this->assertSame($first->id, $proposal->assigned_scorer_id);
    }

    public function test_the_proposal_waits_for_the_admin_when_automatic_assignment_is_off_or_no_scorer_is_active()
    {
        User::factory()->scorer()->inactive()->create();
        $this->assertNull($this->submit('No active scorer')->assigned_scorer_id);

        User::factory()->scorer()->create();
        Settings::put(['auto_assign_scorer' => false]);
        $proposal = $this->submit('Manual assignment');

        $this->assertSame(ProposalStatus::Pending, $proposal->status);
        $this->assertNull($proposal->assigned_scorer_id);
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
}
