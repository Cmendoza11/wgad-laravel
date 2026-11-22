<?php

namespace Tests\Feature;

use App\Enums\GadRating;
use App\Enums\ProposalStatus;
use App\Enums\Role;
use App\Models\Office;
use App\Models\Proposal;
use App\Models\Question;
use App\Models\User;
use App\Services\Gad\ChecklistTemplate;
use App\Services\Gad\QuestionSync;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesDocxFiles;
use Tests\TestCase;

class ProposalWorkflowTest extends TestCase
{
    use CreatesDocxFiles, RefreshDatabase;

    private User $admin;

    private User $scorer;

    private User $sender;

    private Office $office;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        app(QuestionSync::class)->sync();
        // These tests follow the admin assigning each proposal; automatic assignment has its own tests.
        Settings::put(['auto_assign_scorer' => false]);

        $this->office = Office::factory()->create();
        $this->admin = User::factory()->admin()->create();
        $this->scorer = User::factory()->scorer()->create();
        $this->sender = User::factory()->sender()->create(['office_id' => $this->office->id]);
    }

    public function test_full_sender_admin_scorer_round_trip()
    {
        // Sender submits.
        $this->actingAs($this->sender)
            ->postJson(route('sender.proposals.store'), [
                'title' => 'Women in Agriculture',
                'office_id' => $this->office->id,
                'budget' => 150000,
                'file' => $this->docxUpload(),
            ])
            ->assertSuccessful();

        $proposal = Proposal::firstOrFail();
        $this->assertSame(ProposalStatus::Pending, $proposal->status);
        $this->assertSame($this->office->id, $proposal->office_id);
        $this->assertSame(150000.0, $proposal->budget);
        $this->assertSame(1, $proposal->revision);
        $this->assertNotNull($proposal->submitted_at);
        Storage::disk('local')->assertExists($proposal->file_path);
        $this->assertCount(1, $this->admin->notifications);

        // Admin assigns a scorer.
        $this->actingAs($this->admin)
            ->patchJson(route('admin.proposals.assign', $proposal), ['scorer_id' => $this->scorer->id])
            ->assertSuccessful();

        $proposal->refresh();
        $this->assertSame(ProposalStatus::NowGrading, $proposal->status);
        $this->assertCount(1, $this->scorer->notifications);

        // Scorer cannot return before every item is scored.
        $this->actingAs($this->scorer)
            ->postJson(route('scoring.finalize', $proposal))
            ->assertJsonValidationErrors('scores');

        // Scorer scores every hand-scored item at its maximum, with a comment on item 1.
        foreach ($this->leafQuestions() as $q) {
            $this->actingAs($this->scorer)
                ->putJson(route('scoring.scores.save', [$proposal, $q]), [
                    'score' => $q->max_score,
                    'comment' => $q->item_code === '1' ? 'Women were consulted.' : null,
                ])
                ->assertSuccessful();
        }

        $this->actingAs($this->scorer)->getJson(route('scoring.status', $proposal))
            ->assertJsonPath('summary.total', 20)
            ->assertJsonPath('summary.attributionPercent', 100);

        $this->actingAs($this->scorer)
            ->postJson(route('scoring.finalize', $proposal), ['notes' => 'Well done.'])
            ->assertOk()
            ->assertJsonPath('message', "'Women in Agriculture' was scored and returned to the proponent.");

        $proposal->refresh();
        $this->assertSame(ProposalStatus::Finished, $proposal->status);
        $this->assertSame(20.0, $proposal->total_score);
        $this->assertSame(GadRating::GenderResponsive, $proposal->rating);
        $this->assertSame(100, $proposal->gad_attribution_percent);
        $this->assertSame(150000.0, $proposal->gad_budget);
        $this->assertSame('Well done.', $proposal->scoring_notes);
        $this->assertCount(1, $this->sender->notifications);

        // The graded workbook carries the scores into the template cells.
        Storage::disk('local')->assertExists($proposal->graded_excel_path);
        $cells = $this->readScoreColumn(Storage::disk('local')->path($proposal->graded_excel_path));
        $this->assertSame('20', $cells[32]['F'] ?? null, 'total row');
        $this->assertSame('2', $cells[11]['F'] ?? null, 'item 3 = sum of 3.1 + 3.2');
        $this->assertSame('Women were consulted.', $cells[9]['G'] ?? null);

        // The filled GAD Score Form goes to the GAD office (scorer, admin) and, once returned, to the proponent.
        $this->actingAs($this->scorer)->getJson(route('proposals.graded', $proposal))->assertOk()->assertDownload('GAD-Score-Form-women-in-agriculture-rev1.xlsx');
        $this->actingAs($this->admin)->getJson(route('proposals.graded', $proposal))->assertOk();
        $this->actingAs($this->sender)->getJson(route('proposals.graded', $proposal))->assertOk()->assertDownload('GAD-Score-Form-women-in-agriculture-rev1.xlsx');
        $this->actingAs(User::factory()->sender()->create())->getJson(route('proposals.graded', $proposal))->assertForbidden();

        // Scores are locked after return.
        $this->actingAs($this->scorer)
            ->putJson(route('scoring.scores.save', [$proposal, $this->leafQuestions()->first()]), ['score' => 0])
            ->assertForbidden();
    }

    /**
     * @param  list<string>  $fullMarks  leaf items scored at their maximum; every other item gets 0
     */
    #[DataProvider('attributionBands')]
    public function test_budget_attribution_follows_the_hgdg_bands(array $fullMarks, float $total, GadRating $rating, int $percent)
    {
        $proposal = Proposal::factory()->grading($this->scorer)->create(['budget' => 80000]);

        foreach ($this->leafQuestions() as $q) {
            $this->actingAs($this->scorer)
                ->putJson(route('scoring.scores.save', [$proposal, $q]), ['score' => in_array($q->item_code, $fullMarks, true) ? $q->max_score : 0])
                ->assertSuccessful();
        }

        $this->actingAs($this->scorer)->postJson(route('scoring.finalize', $proposal))->assertOk();

        $proposal->refresh();
        $this->assertSame($total, $proposal->total_score);
        $this->assertSame($rating, $proposal->rating);
        $this->assertSame($percent, $proposal->gad_attribution_percent);
        $this->assertSame(round(80000 * $percent / 100, 2), $proposal->gad_budget);
    }

    /**
     * @return array<string, array{list<string>, float, GadRating, int}>
     */
    public static function attributionBands(): array
    {
        $all = ['1', '2', '3.1', '3.2', '4.1', '4.2', '5', '6.1', '6.2', '6.3', '7', '8', '9.1', '9.2', '10.1', '10.2', '10.3'];

        return [
            'below 4: GAD is invisible' => [['1', '3.1', '6.1'], 3.67, GadRating::Invisible, 0],
            '4: conditional pass' => [['1', '2'], 4.0, GadRating::ConditionalPass, 25],
            '8: gender-sensitive' => [['1', '2', '5', '7'], 8.0, GadRating::GenderSensitive, 50],
            '15: gender-responsive' => [['1', '2', '3.1', '3.2', '4.1', '4.2', '5', '7', '8', '9.1'], 15.0, GadRating::GenderResponsive, 75],
            '20: fully gender-responsive' => [$all, 20.0, GadRating::GenderResponsive, 100],
        ];
    }

    public function test_submission_requires_an_active_office_and_a_budget()
    {
        $this->actingAs($this->sender)
            ->postJson(route('sender.proposals.store'), ['title' => 'No details', 'file' => $this->docxUpload()])
            ->assertJsonValidationErrors(['office_id', 'budget']);

        $this->actingAs($this->sender)
            ->postJson(route('sender.proposals.store'), [
                'title' => 'Closed office',
                'office_id' => Office::factory()->inactive()->create()->id,
                'budget' => -5,
                'file' => $this->docxUpload(),
            ])
            ->assertJsonValidationErrors(['office_id' => 'Select an active college or office.', 'budget']);

        $this->assertDatabaseCount('proposals', 0);
    }

    public function test_only_the_assigned_scorer_can_score()
    {
        $proposal = Proposal::factory()->grading($this->scorer)->create();
        $other = User::factory()->scorer()->create();
        $question = $this->leafQuestions()->first();

        $this->actingAs($other)->getJson(route('scoring.show', $proposal))->assertForbidden();
        $this->actingAs($other)->putJson(route('scoring.scores.save', [$proposal, $question]), ['score' => 0])->assertForbidden();
    }

    public function test_scores_must_be_one_of_the_allowed_values()
    {
        $proposal = Proposal::factory()->grading($this->scorer)->create();
        $question = Question::where('item_code', '3.1')->firstOrFail(); // 0, 0.5, 1

        $this->actingAs($this->scorer)
            ->putJson(route('scoring.scores.save', [$proposal, $question]), ['score' => 0.7])
            ->assertJsonValidationErrors('score');

        $this->actingAs($this->scorer)
            ->putJson(route('scoring.scores.save', [$proposal, $question]), ['score' => 0.5])
            ->assertSuccessful();
    }

    public function test_main_items_with_sub_items_cannot_be_scored_directly()
    {
        $proposal = Proposal::factory()->grading($this->scorer)->create();
        $parent = Question::where('item_code', '3')->firstOrFail();

        $this->actingAs($this->scorer)
            ->putJson(route('scoring.scores.save', [$proposal, $parent]), ['score' => 2])
            ->assertJsonValidationErrors('score');
    }

    public function test_proposal_files_are_private()
    {
        $proposal = Proposal::factory()->create(['sender_id' => $this->sender->id]);
        Storage::disk('local')->put($proposal->file_path, '%PDF-1.4');

        $this->actingAs($this->sender)->getJson(route('proposals.file', $proposal))->assertOk();
        $this->actingAs($this->admin)->getJson(route('proposals.file', $proposal))->assertOk();
        $this->actingAs($this->scorer)->getJson(route('proposals.file', $proposal))->assertForbidden();
        $this->actingAs(User::factory()->sender()->create())->getJson(route('proposals.file', $proposal))->assertForbidden();
    }

    public function test_uploads_must_be_real_docx_files()
    {
        $submit = fn (UploadedFile $file) => $this->actingAs($this->sender)->postJson(route('sender.proposals.store'), [
            'title' => 'Bad file',
            'office_id' => $this->office->id,
            'budget' => 1000,
            'file' => $file,
        ]);

        $submit(UploadedFile::fake()->create('script.php', 10, 'application/x-php'))->assertJsonValidationErrors('file');

        // AI scoring and the section viewer need text, so PDFs are no longer accepted.
        $submit(UploadedFile::fake()->create('proposal.pdf', 10, 'application/pdf'))->assertJsonValidationErrors('file');

        // Another file renamed to .docx is caught by looking inside it.
        $submit(UploadedFile::fake()->createWithContent('renamed.docx', 'MZ this is not a Word document'))
            ->assertJsonValidationErrors(['file' => 'The file is not a valid Word document. Open it in Word and save it as .docx.']);

        $this->assertDatabaseCount('proposals', 0);
    }

    public function test_proponent_can_withdraw_a_proposal_only_before_it_is_assigned()
    {
        $pending = Proposal::factory()->create(['sender_id' => $this->sender->id]);
        $grading = Proposal::factory()->grading($this->scorer)->create(['sender_id' => $this->sender->id]);
        $someoneElses = Proposal::factory()->create();

        $this->actingAs($this->sender)->deleteJson(route('sender.proposals.destroy', $grading))->assertForbidden();
        $this->actingAs($this->sender)->deleteJson(route('sender.proposals.destroy', $someoneElses))->assertForbidden();

        $this->actingAs($this->sender)->deleteJson(route('sender.proposals.destroy', $pending))->assertOk();
        $this->assertSoftDeleted($pending);
        $this->assertDatabaseHas('audit_logs', ['action' => 'proposal_withdrawn', 'proposal_id' => $pending->id]);
    }

    public function test_active_scorer_limit_is_enforced_on_approval()
    {
        config(['wgad.max_active_scorers' => 2]);
        User::factory()->scorer()->create(); // now 2 active scorers including setUp's
        $pending = User::factory()->scorer()->inactive()->create();

        $this->actingAs($this->admin)
            ->patchJson(route('admin.users.update', $pending), ['is_active' => true])
            ->assertJsonValidationErrors('user');

        $this->assertFalse($pending->fresh()->is_active);
    }

    public function test_a_scorer_who_is_still_grading_cannot_be_deactivated_or_demoted()
    {
        Proposal::factory()->grading($this->scorer)->create();

        $this->actingAs($this->admin)
            ->patchJson(route('admin.users.update', $this->scorer), ['is_active' => false])
            ->assertJsonValidationErrors(['user' => 'still grading 1 proposal(s)']);
        $this->actingAs($this->admin)
            ->patchJson(route('admin.users.update', $this->scorer), ['role' => 'sender'])
            ->assertJsonValidationErrors('user');

        $this->assertTrue($this->scorer->fresh()->is_active);
        $this->assertSame(Role::Scorer, $this->scorer->fresh()->role);
    }

    public function test_proposal_list_shows_how_many_proposals_each_scorer_is_grading()
    {
        $idle = User::factory()->scorer()->create(['name' => 'Aaa Idle Scorer']);
        Proposal::factory()->grading($this->scorer)->count(2)->create();
        Proposal::factory()->grading($this->scorer)->create()->delete();
        Proposal::factory()->grading($this->scorer)->create(['status' => ProposalStatus::Finished]);

        $scorers = collect($this->actingAs($this->admin)->getJson(route('admin.proposals.index'))->assertOk()->json('scorers'))
            ->keyBy('id');

        $this->assertSame(2, $scorers[$this->scorer->id]['grading_count']);
        $this->assertSame(0, $scorers[$idle->id]['grading_count']);
    }

    public function test_admin_can_set_the_office_of_any_account_including_their_own()
    {
        $this->actingAs($this->admin)
            ->patchJson(route('admin.users.update', $this->scorer), ['office_id' => $this->office->id])
            ->assertOk();
        $this->assertSame($this->office->id, $this->scorer->fresh()->office_id);

        $this->actingAs($this->admin)
            ->patchJson(route('admin.users.update', $this->admin), ['office_id' => $this->office->id])
            ->assertOk();
        $this->assertSame($this->office->id, $this->admin->fresh()->office_id);
    }

    public function test_admin_cannot_change_their_own_account()
    {
        $this->actingAs($this->admin)
            ->patchJson(route('admin.users.update', $this->admin), ['is_active' => false])
            ->assertJsonValidationErrors('user');

        $this->assertTrue($this->admin->fresh()->is_active);
    }

    public function test_item_codes_are_normalised_from_excel_floats()
    {
        $this->assertSame('4.1', ChecklistTemplate::normalizeItemCode('4.0999999999999996'));
        $this->assertSame('10', ChecklistTemplate::normalizeItemCode('10'));
        $this->assertSame([0.0, 0.33, 0.67], ChecklistTemplate::extractAllowedScores('(possible scores: 0,0.33.0,0.67)', 0.67));
    }

    /**
     * @return Collection<int, Question>
     */
    private function leafQuestions()
    {
        $questions = Question::active()->get();
        $parents = $questions->pluck('parent_code')->filter()->unique();

        return $questions->reject(fn ($q) => $q->parent_code === null && $parents->contains($q->item_code))->values();
    }

    /**
     * @return array<int, array<string, string>> row => [column letter => raw value]
     */
    private function readScoreColumn(string $path): array
    {
        $zip = new \ZipArchive;
        $zip->open($path);
        $xml = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->close();

        $out = [];
        foreach ($xml->sheetData->row as $row) {
            foreach ($row->c as $c) {
                if (preg_match('/^([FG])(\d+)$/', (string) $c['r'], $m)) {
                    $out[(int) $m[2]][$m[1]] = isset($c->is) ? (string) $c->is->t : (string) $c->v;
                }
            }
        }

        return $out;
    }
}
