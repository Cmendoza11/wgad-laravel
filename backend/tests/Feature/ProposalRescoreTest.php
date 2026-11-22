<?php

namespace Tests\Feature;

use App\Enums\GadRating;
use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Models\ProposalRevision;
use App\Models\Question;
use App\Models\User;
use App\Services\Gad\QuestionSync;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesDocxFiles;
use Tests\TestCase;

/**
 * Re-scoring: the scorer who returned a proposal reopens it, the earlier evaluation is kept in its history (scores,
 * comments, note, files), and returning it again produces new files and tells the proponent it was re-scored.
 */
class ProposalRescoreTest extends TestCase
{
    use CreatesDocxFiles, RefreshDatabase;

    private User $scorer;

    private User $sender;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        app(QuestionSync::class)->sync();
        $this->scorer = User::factory()->scorer()->create();
        $this->sender = User::factory()->sender()->create();
    }

    public function test_reopening_keeps_the_earlier_evaluation_and_the_item_scores()
    {
        $proposal = $this->returnedProposal();
        $before = $proposal->only(['total_score', 'graded_excel_path', 'reviewed_docx_path']);

        $response = $this->actingAs($this->scorer)->postJson(route('scoring.rescore', $proposal), ['reason' => 'Item 2 was scored too high.']);

        $response->assertOk()->assertJsonPath('message', "'Women in Agriculture' is open for re-scoring. The earlier result is kept in its history.");

        $earlier = ProposalRevision::sole();
        $this->assertSame(ProposalRevision::KIND_RESCORE, $earlier->kind);
        $this->assertSame(1, $earlier->revision);
        $this->assertSame(20.0, $earlier->total_score);
        $this->assertSame(GadRating::GenderResponsive, $earlier->rating);
        $this->assertSame('Well done.', $earlier->scoring_notes);
        $this->assertSame('Item 2 was scored too high.', $earlier->reason);
        $this->assertSame($this->scorer->id, $earlier->reopened_by);
        $this->assertSame($before['graded_excel_path'], $earlier->graded_excel_path);
        $this->assertSame($before['reviewed_docx_path'], $earlier->reviewed_docx_path);
        $this->assertCount(17, $earlier->item_scores);
        $this->assertSame(['item_code' => '1', 'score' => 2, 'comment' => 'Women were consulted.'], $earlier->item_scores[0]);

        $proposal->refresh();
        $this->assertSame(ProposalStatus::NowGrading, $proposal->status);
        $this->assertNull($proposal->total_score);
        $this->assertNull($proposal->graded_excel_path);
        $this->assertSame(17, $proposal->scores()->whereNotNull('score')->count(), 'item scores stay for the scorer to adjust');
        Storage::disk('local')->assertExists($before['graded_excel_path']);

        $this->assertDatabaseHas('audit_logs', ['action' => 'proposal_rescore_started', 'proposal_id' => $proposal->id, 'user_id' => $this->scorer->id]);
        $this->assertContains('Your proposal is being re-scored', $this->sender->fresh()->notifications->pluck('data.title'));
    }

    public function test_returning_it_again_makes_new_files_and_says_it_was_re_scored()
    {
        $proposal = $this->returnedProposal();
        $firstForm = $proposal->graded_excel_path;
        $this->actingAs($this->scorer)->postJson(route('scoring.rescore', $proposal), ['reason' => 'Item 2 was scored too high.'])->assertOk();
        $item2 = Question::where('item_code', '2')->firstOrFail();

        $this->actingAs($this->scorer)->putJson(route('scoring.scores.save', [$proposal, $item2]), ['score' => 0])->assertSuccessful();
        $this->actingAs($this->scorer)->postJson(route('scoring.finalize', $proposal), ['notes' => 'Corrected item 2.'])->assertOk();

        $proposal->refresh();
        $this->assertSame(ProposalStatus::Finished, $proposal->status);
        $this->assertSame(18.0, $proposal->total_score);
        $this->assertSame('Corrected item 2.', $proposal->scoring_notes);
        $this->assertNotSame($firstForm, $proposal->graded_excel_path);
        Storage::disk('local')->assertExists($firstForm);
        Storage::disk('local')->assertExists($proposal->graded_excel_path);
        $this->assertDatabaseHas('audit_logs', ['action' => 'proposal_returned', 'details' => 'Re-scored and returned to the proponent with total 18 / 20 (Gender-Responsive, 75% GAD budget attribution)']);
        $this->assertContains('Your proposal has been re-scored', $this->sender->fresh()->notifications->pluck('data.title'));
    }

    public function test_the_scoring_page_shows_the_score_being_replaced()
    {
        $proposal = $this->returnedProposal();

        $this->actingAs($this->scorer)->getJson(route('scoring.show', $proposal))
            ->assertOk()
            ->assertJsonPath('canRescore', true)
            ->assertJsonPath('rescore', null);

        $this->actingAs($this->scorer)->postJson(route('scoring.rescore', $proposal), ['reason' => 'Item 2 was scored too high.'])->assertOk();

        $this->actingAs($this->scorer)->getJson(route('scoring.show', $proposal))
            ->assertOk()
            ->assertJsonPath('canRescore', false)
            ->assertJsonPath('rescore.total_score', 20)
            ->assertJsonPath('rescore.reason', 'Item 2 was scored too high.');
    }

    public function test_the_earlier_evaluation_appears_in_scored_proposals_and_the_file_manager()
    {
        $admin = User::factory()->admin()->create();
        $proposal = $this->returnedProposal();
        $this->actingAs($this->scorer)->postJson(route('scoring.rescore', $proposal), ['reason' => 'Item 2 was scored too high.'])->assertOk();
        $this->actingAs($this->scorer)->postJson(route('scoring.finalize', $proposal))->assertOk();

        $history = $this->actingAs($this->scorer)->getJson(route('scoring.history'));
        $files = $this->actingAs($admin)->getJson(route('admin.files.index', ['proposal_id' => $proposal->id]));

        $history->assertOk()->assertJsonCount(2, 'records.data');
        $rows = collect($history->json('records.data'))->keyBy('kind');
        $this->assertTrue($rows['current']['can_rescore']);
        $this->assertFalse($rows['rescore']['can_rescore']);
        $this->assertSame('Item 2 was scored too high.', $rows['rescore']['rescore_reason']);

        $files->assertOk();
        $labels = collect($files->json('proposals.data.0.versions'))->pluck('label')->all();
        $this->assertSame(['Version 1 (before re-score 1)', 'Version 1'], $labels);
    }

    public function test_a_reason_is_required()
    {
        $proposal = $this->returnedProposal();

        $this->actingAs($this->scorer)->postJson(route('scoring.rescore', $proposal), ['reason' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason' => 'The reason field is required.']);

        $this->assertSame(ProposalStatus::Finished, $proposal->fresh()->status);
        $this->assertSame(0, ProposalRevision::count());
    }

    public static function notAllowed(): array
    {
        return [
            'another scorer' => [fn () => User::factory()->scorer()->create()],
            'an administrator' => [fn () => User::factory()->admin()->create()],
            'the proponent' => [fn (self $test) => $test->sender],
        ];
    }

    #[DataProvider('notAllowed')]
    public function test_only_the_scorer_who_returned_it_can_reopen_it(Closure $who)
    {
        $proposal = $this->returnedProposal();

        $this->actingAs($who($this))->postJson(route('scoring.rescore', $proposal), ['reason' => 'Let me score it again.'])->assertForbidden();

        $this->assertSame(ProposalStatus::Finished, $proposal->fresh()->status);
        $this->assertSame(0, ProposalRevision::count());
    }

    public function test_a_proposal_still_being_scored_cannot_be_reopened()
    {
        $proposal = $this->returnedProposal();
        $this->actingAs($this->scorer)->postJson(route('scoring.rescore', $proposal), ['reason' => 'Item 2 was scored too high.'])->assertOk();

        $this->actingAs($this->scorer)->postJson(route('scoring.rescore', $proposal), ['reason' => 'Twice by mistake.'])->assertForbidden();

        $this->assertSame(1, ProposalRevision::count());
    }

    public function test_an_administrator_reopening_it_keeps_the_earlier_evaluation_too()
    {
        $admin = User::factory()->admin()->create();
        $proposal = $this->returnedProposal();

        $this->actingAs($admin)->patchJson(route('admin.proposals.status', $proposal), ['status' => 'now_grading'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason' => 'Give a short reason for re-scoring.']);

        $this->actingAs($admin)->patchJson(route('admin.proposals.status', $proposal), ['status' => 'now_grading', 'reason' => 'Requested by the proponent.'])
            ->assertOk();

        $earlier = ProposalRevision::sole();
        $this->assertSame(ProposalRevision::KIND_RESCORE, $earlier->kind);
        $this->assertSame(20.0, $earlier->total_score);
        $this->assertSame($admin->id, $earlier->reopened_by);
        $this->assertSame(ProposalStatus::NowGrading, $proposal->fresh()->status);
        $this->assertNull($proposal->fresh()->total_score);
        $this->assertSame($this->scorer->id, $proposal->fresh()->assigned_scorer_id);
    }

    public function test_an_administrator_cannot_unassign_a_returned_proposal()
    {
        $admin = User::factory()->admin()->create();
        $proposal = $this->returnedProposal();

        $this->actingAs($admin)->patchJson(route('admin.proposals.status', $proposal), ['status' => 'pending'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertSame(ProposalStatus::Finished, $proposal->fresh()->status);
        $this->assertSame(20.0, $proposal->fresh()->total_score);
    }

    /**
     * A proposal scored at full marks on every item and returned with a note.
     */
    private function returnedProposal(): Proposal
    {
        $path = 'proposals/test/'.uniqid().'.docx';
        Storage::disk('local')->put($path, $this->docxBytes(['Project Background', 'Women farmers of Bongabong.']));

        $proposal = Proposal::factory()->grading($this->scorer)->create([
            'sender_id' => $this->sender->id,
            'title' => 'Women in Agriculture',
            'file_path' => $path,
            'original_filename' => 'proposal.docx',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'budget' => 100000,
        ]);

        $questions = Question::active()->get();
        $parents = $questions->pluck('parent_code')->filter()->unique();
        foreach ($questions->reject(fn ($q) => $q->parent_code === null && $parents->contains($q->item_code)) as $q) {
            $this->actingAs($this->scorer)
                ->putJson(route('scoring.scores.save', [$proposal, $q]), [
                    'score' => $q->max_score,
                    'comment' => $q->item_code === '1' ? 'Women were consulted.' : null,
                ])
                ->assertSuccessful();
        }
        $this->actingAs($this->scorer)->postJson(route('scoring.finalize', $proposal), ['notes' => 'Well done.'])->assertOk();

        return $proposal->fresh();
    }
}
