<?php

namespace Tests\Feature;

use App\Enums\GadRating;
use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Models\ProposalRevision;
use App\Models\Question;
use App\Models\User;
use App\Services\Gad\Ai\AiRunStore;
use App\Services\Gad\QuestionSync;
use App\Support\Settings;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesDocxFiles;
use Tests\TestCase;

class ProposalRevisionTest extends TestCase
{
    use CreatesDocxFiles, RefreshDatabase;

    private User $admin;

    private User $scorer;

    private User $sender;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        app(QuestionSync::class)->sync();
        // These tests follow the admin assigning each proposal; automatic assignment has its own tests.
        Settings::put(['auto_assign_scorer' => false]);

        $this->admin = User::factory()->admin()->create();
        $this->scorer = User::factory()->scorer()->create();
        $this->sender = User::factory()->sender()->create();
    }

    public function test_proponent_can_submit_a_revision_of_a_returned_proposal()
    {
        $proposal = $this->returnedProposal();
        $firstDocument = $proposal->file_path;
        $firstWorkbook = $proposal->graded_excel_path;
        app(AiRunStore::class)->update($proposal->id, fn () => ['run_id' => 'old', 'status' => 'completed', 'items' => []]);

        $this->actingAs($this->sender)
            ->postJson(route('sender.proposals.revise', $proposal), [
                'title' => 'Women in Agriculture (revised)',
                'budget' => 120000,
                'file' => $this->docxUpload('revised.docx', ['Gender Analysis', 'Sex-disaggregated baseline data.']),
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Revision 2 submitted. You will be notified once it has been scored again.');

        $proposal->refresh();
        $this->assertSame(2, $proposal->revision);
        $this->assertSame(ProposalStatus::Pending, $proposal->status);
        $this->assertSame('Women in Agriculture (revised)', $proposal->title);
        $this->assertSame(120000.0, $proposal->budget);
        $this->assertSame('revised.docx', $proposal->original_filename);
        $this->assertNotSame($firstDocument, $proposal->file_path);
        $this->assertNull($proposal->assigned_scorer_id);
        $this->assertNull($proposal->total_score);
        $this->assertNull($proposal->rating);
        $this->assertNull($proposal->gad_attribution_percent);
        $this->assertNull($proposal->graded_excel_path);
        $this->assertSame(0, $proposal->scores()->count());
        $this->assertNull(app(AiRunStore::class)->get($proposal->id), 'the AI suggestions were for the old document');

        $history = $proposal->revisions()->sole();
        $this->assertSame(1, $history->revision);
        $this->assertSame('Women in Agriculture', $history->title);
        $this->assertSame($firstDocument, $history->file_path);
        $this->assertSame($firstWorkbook, $history->graded_excel_path);
        $this->assertSame($this->scorer->id, $history->scorer_id);
        $this->assertSame(20.0, $history->total_score);
        $this->assertSame(GadRating::GenderResponsive, $history->rating);
        $this->assertSame(100, $history->gad_attribution_percent);
        $this->assertSame(100000.0, $history->budget);
        $this->assertCount(17, $history->item_scores);
        $this->assertSame(['item_code' => '1', 'score' => 2, 'comment' => 'Women were consulted.'], $history->item_scores[0]);
        Storage::disk('local')->assertExists([$firstDocument, $firstWorkbook, $proposal->file_path]);

        $this->assertDatabaseHas('audit_logs', ['action' => 'proposal_revised', 'proposal_id' => $proposal->id]);
        $this->assertTrue($this->admin->notifications->contains(fn ($n) => $n->data['title'] === 'Revised proposal submitted'));
    }

    public function test_a_revised_proposal_is_scored_again_and_keeps_its_history()
    {
        $proposal = $this->returnedProposal();
        $this->actingAs($this->sender)->postJson(route('sender.proposals.revise', $proposal), ['file' => $this->docxUpload()])->assertOk();

        $this->actingAs($this->admin)
            ->patchJson(route('admin.proposals.assign', $proposal), ['scorer_id' => $this->scorer->id])
            ->assertOk();
        $this->scoreEverything($proposal, fn () => 0);

        $proposal->refresh();
        $this->assertSame(ProposalStatus::Finished, $proposal->status);
        $this->assertSame(2, $proposal->revision);
        $this->assertSame(0.0, $proposal->total_score);
        $this->assertSame(1, $proposal->revisions()->count());

        $this->actingAs($this->sender)->getJson(route('sender.proposals.index'))
            ->assertOk()
            ->assertJsonPath('proposals.0.revision', 2)
            ->assertJsonPath('proposals.0.revisions.0.revision', 1)
            ->assertJsonPath('proposals.0.revisions.0.total_score', 20)
            ->assertJsonPath('proposals.0.revisions.0.has_graded_excel', true)
            ->assertJsonMissingPath('proposals.0.revisions.0.file_path');
    }

    public function test_only_the_proponent_of_a_returned_proposal_can_submit_a_revision()
    {
        $returned = $this->returnedProposal();
        $pending = Proposal::factory()->create(['sender_id' => $this->sender->id]);
        $revise = fn (User $user, Proposal $proposal, ?UploadedFile $file = null) => $this->actingAs($user)
            ->postJson(route('sender.proposals.revise', $proposal), ['file' => $file ?? $this->docxUpload()]);

        $revise(User::factory()->sender()->create(), $returned)->assertForbidden();
        $revise($this->sender, $pending)->assertForbidden();
        $revise($this->scorer, $returned)->assertForbidden();
        $revise($this->sender, $returned, UploadedFile::fake()->createWithContent('fake.docx', 'not a document'))->assertJsonValidationErrors('file');

        $this->assertSame(1, $returned->fresh()->revision);
        $this->assertSame(0, ProposalRevision::count());
    }

    public function test_earlier_documents_are_only_reachable_through_their_own_proposal()
    {
        $proposal = $this->returnedProposal();
        $this->actingAs($this->sender)->postJson(route('sender.proposals.revise', $proposal), ['file' => $this->docxUpload()])->assertOk();
        $revision = $proposal->revisions()->sole();
        $other = Proposal::factory()->create(['sender_id' => $this->sender->id]);

        $this->actingAs($this->sender)->get(route('proposals.revisions.file', [$proposal, $revision]))->assertOk();
        // The earlier GAD Score Form was already returned to the proponent; it stays available to them and the GAD office.
        $this->actingAs($this->sender)->get(route('proposals.revisions.graded', [$proposal, $revision]))->assertOk();
        $this->actingAs(User::factory()->sender()->create())->get(route('proposals.revisions.graded', [$proposal, $revision]))->assertForbidden();
        $this->actingAs($this->scorer)->get(route('proposals.revisions.graded', [$proposal, $revision]))
            ->assertOk()
            ->assertDownload('GAD-Score-Form-women-in-agriculture-rev1.xlsx');
        $this->actingAs($this->admin)->get(route('proposals.revisions.graded', [$proposal, $revision]))->assertOk();
        $this->actingAs($this->admin)->get(route('proposals.revisions.file', [$proposal, $revision]))->assertOk();

        $this->actingAs($this->sender)->get(route('proposals.revisions.file', [$other, $revision]))->assertNotFound();
        $this->actingAs(User::factory()->sender()->create())->get(route('proposals.revisions.file', [$proposal, $revision]))->assertForbidden();
    }

    /**
     * A proposal whose first round has been scored (every item at its maximum) and returned.
     */
    public function test_the_scorer_keeps_their_earlier_evaluations_and_files_after_a_revision()
    {
        $proposal = $this->returnedProposal();
        $this->actingAs($this->sender)->postJson(route('sender.proposals.revise', $proposal), ['file' => $this->docxUpload()])->assertOk();
        $revision = $proposal->revisions()->sole();

        // The proposal is back in the queue, no longer assigned to the scorer, yet their evaluation stays listed.
        $this->assertSame([], $this->actingAs($this->scorer)->getJson(route('scoring.index'))->assertOk()->json('proposals.data'));
        $this->actingAs($this->scorer)->getJson(route('scoring.history'))->assertOk()
            ->assertJsonPath('records.total', 1)
            ->assertJsonPath('records.data.0.kind', 'revision')
            ->assertJsonPath('records.data.0.id', $revision->id)
            ->assertJsonPath('records.data.0.title', 'Women in Agriculture')
            ->assertJsonPath('records.data.0.total_score', 20)
            ->assertJsonPath('records.data.0.has_graded_excel', true)
            ->assertJsonPath('stats.count', 1);

        // ...with its files: the document they scored and the GAD Score Form.
        $this->actingAs($this->scorer)->get(route('proposals.revisions.file', [$proposal, $revision]))->assertOk();
        $this->actingAs($this->scorer)->get(route('proposals.revisions.graded', [$proposal, $revision]))->assertOk();

        // Another scorer neither sees nor opens it.
        $other = User::factory()->scorer()->create();
        $this->assertSame([], $this->actingAs($other)->getJson(route('scoring.history'))->json('records.data'));
        $this->actingAs($other)->get(route('proposals.revisions.file', [$proposal, $revision]))->assertForbidden();
        $this->actingAs($other)->get(route('proposals.revisions.graded', [$proposal, $revision]))->assertForbidden();
    }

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
        $this->scoreEverything($proposal, fn (Question $q) => $q->max_score);

        return $proposal->fresh();
    }

    /**
     * @param  Closure(Question): float|int  $score
     */
    private function scoreEverything(Proposal $proposal, Closure $score): void
    {
        $questions = Question::active()->get();
        $parents = $questions->pluck('parent_code')->filter()->unique();

        foreach ($questions->reject(fn ($q) => $q->parent_code === null && $parents->contains($q->item_code)) as $q) {
            $this->actingAs($this->scorer)
                ->putJson(route('scoring.scores.save', [$proposal, $q]), [
                    'score' => $score($q),
                    'comment' => $q->item_code === '1' ? 'Women were consulted.' : null,
                ])
                ->assertSuccessful();
        }

        $this->actingAs($this->scorer)->postJson(route('scoring.finalize', $proposal))->assertOk();
    }
}
