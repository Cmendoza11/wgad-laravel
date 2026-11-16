<?php

namespace Tests\Feature;

use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Models\Question;
use App\Models\User;
use App\Services\Gad\Ai\AiRunStore;
use App\Services\Gad\Ai\AiScoringException;
use App\Services\Gad\Ai\CriterionScorer;
use App\Services\Gad\DocxSections;
use App\Services\Gad\QuestionSync;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class AiScoringTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $scorer;

    private User $sender;

    private FakeCriterionScorer $ai;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        app(QuestionSync::class)->sync();
        config(['services.anthropic.key' => 'test-key', 'wgad.ai.max_attempts' => 3]);

        $this->admin = User::factory()->admin()->create();
        $this->scorer = User::factory()->scorer()->create();
        $this->sender = User::factory()->sender()->create();

        $this->ai = new FakeCriterionScorer;
        $this->app->instance(CriterionScorer::class, $this->ai);
    }

    public function test_the_ai_runs_only_when_the_scorer_asks_for_the_wgad_assistant()
    {
        $proposal = $this->docxProposal();

        $this->actingAs($this->admin)
            ->patchJson(route('admin.proposals.assign', $proposal), ['scorer_id' => $this->scorer->id])
            ->assertSuccessful();

        // Assigned or accepted proposals start without AI suggestions.
        $this->assertNull(app(AiRunStore::class)->get($proposal->id));
        $this->assertSame([], $this->ai->calls);

        // "Use WGAD Assistant".
        $this->actingAs($this->scorer)->postJson(route('scoring.ai.run', $proposal), ['target' => 'all'])->assertSuccessful();

        $run = $this->aiRun($proposal);
        $this->assertSame('completed', $run['status']);
        $this->assertCount(17, $run['items']);
        $this->assertSame(17, collect($run['items'])->where('status', 'scored')->count());
        $this->assertSame($this->leafQuestions()->pluck('item_code')->all(), $this->ai->calls, 'one call per criterion, in checklist order');

        // The document reached the AI as numbered sections.
        $this->assertStringContainsString('[Section 2] Gender Analysis', $this->ai->lastDocument);

        // AI results are suggestions: nothing counts toward the total until the evaluator accepts it.
        $this->assertSame(0, $proposal->scores()->whereNotNull('score')->count());

        // Assignment + "AI scoring finished".
        $this->assertCount(2, $this->scorer->notifications);
    }

    public function test_evaluator_can_accept_override_and_reset_ai_scores()
    {
        $proposal = $this->gradedWithAi();
        [$first, $second] = $this->leafQuestions()->take(2)->all();

        // Accept item 1: the AI score becomes the final score.
        $this->actingAs($this->scorer)->postJson(route('scoring.ai.accept', [$proposal, $first]))->assertSuccessful();
        $this->assertSame(1.0, $proposal->scores()->where('question_id', $first->id)->value('score'));

        // Override item 2 with a different score and a comment.
        $this->actingAs($this->scorer)
            ->putJson(route('scoring.scores.save', [$proposal, $second]), ['score' => 2, 'comment' => 'Clear sex-disaggregated baseline.'])
            ->assertSuccessful();

        $this->actingAs($this->scorer)->getJson(route('proposals.results', $proposal))
            ->assertOk()
            ->assertJsonPath('rows.0.ai_score', 1)
            ->assertJsonPath('rows.0.final_score', 1)
            ->assertJsonPath('rows.0.is_overridden', false)
            ->assertJsonPath('rows.1.ai_score', 1)
            ->assertJsonPath('rows.1.final_score', 2)
            ->assertJsonPath('rows.1.is_overridden', true)
            ->assertJsonPath('rows.1.comment', 'Clear sex-disaggregated baseline.')
            ->assertJsonPath('rows.1.ai_recommendation', 'Recommendation for item 2.');

        // Reset item 2: back to the AI score, comment removed.
        $this->actingAs($this->scorer)->postJson(route('scoring.scores.reset', [$proposal, $second]))->assertSuccessful();
        $row = $proposal->scores()->where('question_id', $second->id)->first();
        $this->assertSame(1.0, $row->score);
        $this->assertNull($row->comment);
    }

    public function test_accept_all_then_return_uses_ai_recommendations_where_the_scorer_wrote_nothing()
    {
        $proposal = $this->gradedWithAi();
        $first = $this->leafQuestions()->first();

        $this->actingAs($this->scorer)
            ->putJson(route('scoring.scores.save', [$proposal, $first]), ['score' => 2, 'comment' => 'Women were consulted.'])
            ->assertSuccessful();

        $this->actingAs($this->scorer)->postJson(route('scoring.ai.accept-all', $proposal))->assertSuccessful();
        $this->assertSame(17, $proposal->scores()->whereNotNull('score')->count());
        $this->assertSame(2.0, $proposal->scores()->where('question_id', $first->id)->value('score'), 'accept-all leaves reviewed items alone');

        $this->actingAs($this->scorer)->postJson(route('scoring.finalize', $proposal))->assertOk();

        $proposal->refresh();
        $this->assertSame(ProposalStatus::Finished, $proposal->status);
        $comments = $this->excelComments(Storage::disk('local')->path($proposal->graded_excel_path));
        $this->assertSame('Women were consulted.', $comments[9]);
        $this->assertSame('Recommendation for item 2.', $comments[10]);
    }

    public function test_invalid_answers_are_retried_then_the_item_is_marked_failed_and_can_be_rerun()
    {
        $proposal = Proposal::factory()->grading($this->scorer)->create($this->docxAttributes());
        $this->ai->behavior = function (Question $q) {
            if ($q->item_code === '2') {
                throw new AiScoringException(AiScoringException::RETRYABLE, 'The AI answer was incomplete.');
            }

            return null;
        };

        $this->actingAs($this->scorer)->postJson(route('scoring.ai.run', $proposal), ['target' => 'all'])->assertSuccessful();

        $run = $this->aiRun($proposal);
        $item2 = $run['items'][$this->question('2')->id];
        $this->assertSame('failed', $item2['status']);
        $this->assertSame(3, $item2['attempts']);
        $this->assertSame(3, collect($this->ai->calls)->filter(fn ($c) => $c === '2')->count());
        $this->assertSame(16, collect($run['items'])->where('status', 'scored')->count(), 'the run carries on past a failed item');
        $this->assertSame('completed', $run['status']);
        $this->assertStringContainsString('1 item(s) could not be scored', $run['message']);

        // The service recovers; re-running only touches the unscored item.
        $this->ai->behavior = null;
        $this->ai->calls = [];
        $this->actingAs($this->scorer)->postJson(route('scoring.ai.run', $proposal), ['target' => 'unscored'])->assertSuccessful();

        $this->assertSame(['2'], $this->ai->calls);
        $this->assertSame(17, collect($this->aiRun($proposal)['items'])->where('status', 'scored')->count());
    }

    public function test_hitting_the_usage_limit_pauses_the_run_and_keeps_saved_results()
    {
        $proposal = Proposal::factory()->grading($this->scorer)->create($this->docxAttributes());
        $this->ai->behavior = function (Question $q) {
            if ($q->item_code === '3.1') {
                throw new AiScoringException(AiScoringException::RATE_LIMITED, 'The AI service usage limit was reached.');
            }

            return null;
        };

        $this->actingAs($this->scorer)->postJson(route('scoring.ai.run', $proposal), ['target' => 'all'])->assertSuccessful();

        $run = $this->aiRun($proposal);
        $this->assertSame('paused', $run['status']);
        $this->assertSame(['1', '2', '3.1', '3.1', '3.1'], $this->ai->calls, 'stops at the limited item after its retries');
        $this->assertSame(2, collect($run['items'])->where('status', 'scored')->count());
        $this->assertSame(15, collect($run['items'])->where('status', 'pending')->count());

        // Resume later.
        $this->ai->behavior = null;
        $this->actingAs($this->scorer)->postJson(route('scoring.ai.run', $proposal), ['target' => 'unscored'])->assertSuccessful();
        $this->assertSame('completed', $this->aiRun($proposal)['status']);
        $this->assertSame(17, collect($this->aiRun($proposal)['items'])->where('status', 'scored')->count());
    }

    public function test_a_configuration_error_stops_the_whole_run()
    {
        $proposal = Proposal::factory()->grading($this->scorer)->create($this->docxAttributes());
        $this->ai->behavior = fn () => throw new AiScoringException(AiScoringException::FATAL, 'The AI service rejected the API key. Check ANTHROPIC_API_KEY.');

        $this->actingAs($this->scorer)->postJson(route('scoring.ai.run', $proposal), ['target' => 'all'])->assertSuccessful();

        $run = $this->aiRun($proposal);
        $this->assertSame('failed', $run['status']);
        $this->assertCount(1, $this->ai->calls);
        $this->assertSame(17, collect($run['items'])->where('status', 'failed')->count());
        $this->assertStringContainsString('ANTHROPIC_API_KEY', $run['message']);
    }

    public function test_ai_scoring_needs_a_docx_file_and_an_api_key()
    {
        $pdf = Proposal::factory()->grading($this->scorer)->create();
        $this->actingAs($this->scorer)->postJson(route('scoring.ai.run', $pdf), ['target' => 'all'])->assertJsonValidationErrors('ai');

        config(['services.anthropic.key' => null]);
        $docx = Proposal::factory()->grading($this->scorer)->create($this->docxAttributes());
        $this->actingAs($this->scorer)->postJson(route('scoring.ai.run', $docx), ['target' => 'all'])->assertJsonValidationErrors('ai');

        // Assigning without a key still works; the AI just doesn't run.
        $pending = $this->docxProposal();
        $this->actingAs($this->admin)
            ->patchJson(route('admin.proposals.assign', $pending), ['scorer_id' => $this->scorer->id])
            ->assertSuccessful();
        $this->assertNull(app(AiRunStore::class)->get($pending->id));
        $this->assertSame([], $this->ai->calls);
    }

    public function test_only_the_assigned_scorer_can_run_or_accept_ai_scores()
    {
        $proposal = $this->gradedWithAi();
        $other = User::factory()->scorer()->create();

        $this->actingAs($other)->postJson(route('scoring.ai.run', $proposal), ['target' => 'all'])->assertForbidden();
        $this->actingAs($other)->postJson(route('scoring.ai.accept', [$proposal, $this->leafQuestions()->first()]))->assertForbidden();
        $this->actingAs($other)->postJson(route('scoring.ai.accept-all', $proposal))->assertForbidden();
    }

    public function test_senders_see_results_only_after_the_proposal_is_returned()
    {
        $proposal = $this->gradedWithAi();

        $this->actingAs($this->sender)->getJson(route('proposals.results', $proposal))->assertForbidden();
        $this->actingAs($this->scorer)->getJson(route('proposals.results', $proposal))->assertOk();

        $proposal->update(['status' => ProposalStatus::Finished]);
        $this->actingAs($this->sender)->getJson(route('proposals.results', $proposal))->assertOk();
        $this->actingAs(User::factory()->sender()->create())->getJson(route('proposals.results', $proposal))->assertForbidden();
    }

    public function test_scoring_page_includes_ai_results_and_document_sections()
    {
        $proposal = $this->gradedWithAi();
        $first = $this->leafQuestions()->first();

        $this->actingAs($this->scorer)->getJson(route('scoring.show', $proposal))
            ->assertOk()
            ->assertJsonPath('ai.status', 'completed')
            ->assertJsonPath('ai.configured', true)
            ->assertJsonPath("ai.items.{$first->id}.status", 'scored')
            ->assertJsonPath("ai.items.{$first->id}.analysis", 'Analysis for item 1.')
            ->assertJsonCount(3, 'sections')
            ->assertJsonPath('sections.1.title', 'Gender Analysis');

        // The light-weight endpoint the page polls while the AI works.
        $this->actingAs($this->scorer)->getJson(route('scoring.status', $proposal))
            ->assertOk()
            ->assertJsonStructure(['scores', 'summary', 'ai'])
            ->assertJsonMissingPath('sections');
    }

    public function test_docx_sections_detect_headings_and_table_rows()
    {
        $path = Storage::disk('local')->path($this->docxAttributes()['file_path']);
        $sections = (new DocxSections)->parse($path);

        $this->assertSame(['Project Background', 'Gender Analysis', 'BUDGET'], array_column($sections, 'title'));
        $this->assertSame(['The project trains farmers in Bongabong.'], $sections[0]['lines']);
        $this->assertSame(['Women make up 40% of farm workers but 10% of trainees.', 'Group | Share', 'Women | 40%'], $sections[1]['lines']);
        $this->assertSame(1, $sections[2]['line_count']);
    }

    private function docxProposal(): Proposal
    {
        return Proposal::factory()->create(['sender_id' => $this->sender->id, ...$this->docxAttributes()]);
    }

    private function gradedWithAi(): Proposal
    {
        $proposal = Proposal::factory()->grading($this->scorer)->create(['sender_id' => $this->sender->id, ...$this->docxAttributes()]);
        $this->actingAs($this->scorer)->postJson(route('scoring.ai.run', $proposal), ['target' => 'all'])->assertSuccessful();
        $this->ai->calls = [];

        return $proposal;
    }

    /**
     * A real .docx on the fake disk: a heading-styled section, a bold section with a table, and an ALL-CAPS section.
     *
     * @return array<string, mixed>
     */
    private function docxAttributes(): array
    {
        $path = 'proposals/test/'.uniqid().'.docx';
        $p = fn (string $text, string $props = '', string $runProps = '') => "<w:p>{$props}<w:r>{$runProps}<w:t xml:space=\"preserve\">{$text}</w:t></w:r></w:p>";
        $cell = fn (string $text) => "<w:tc>{$p($text)}</w:tc>";

        $body = $p('Project Background', '<w:pPr><w:pStyle w:val="Heading1"/></w:pPr>')
            .$p('The project trains farmers in Bongabong.')
            .'<w:p/>'
            .$p('Gender Analysis', '', '<w:rPr><w:b/></w:rPr>')
            .$p('Women make up 40% of farm workers but 10% of trainees.')
            .'<w:tbl><w:tr>'.$cell('Group').$cell('Share').'</w:tr><w:tr>'.$cell('Women').$cell('40%').'</w:tr></w:tbl>'
            .$p('BUDGET')
            .$p('PHP 50,000 for gender sensitivity training.');

        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body.'</w:body></w:document>';

        $full = Storage::disk('local')->path($path);
        @mkdir(dirname($full), 0777, true);
        $zip = new ZipArchive;
        $zip->open($full, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', $xml);
        $zip->close();

        return [
            'file_path' => $path,
            'original_filename' => 'proposal.docx',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function aiRun(Proposal $proposal): array
    {
        return app(AiRunStore::class)->get($proposal->id);
    }

    private function question(string $code): Question
    {
        return Question::where('item_code', $code)->firstOrFail();
    }

    /**
     * @return Collection<int, Question>
     */
    private function leafQuestions(): Collection
    {
        $questions = Question::active()->get();
        $parents = $questions->pluck('parent_code')->filter()->unique();

        return $questions->reject(fn ($q) => $q->parent_code === null && $parents->contains($q->item_code))->values();
    }

    /**
     * @return array<int, string> row => comment column (G) text
     */
    private function excelComments(string $path): array
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->close();

        $out = [];
        foreach ($xml->sheetData->row as $row) {
            foreach ($row->c as $c) {
                if (preg_match('/^G(\d+)$/', (string) $c['r'], $m)) {
                    $out[(int) $m[1]] = isset($c->is) ? (string) $c->is->t : (string) $c->v;
                }
            }
        }

        return $out;
    }
}

/**
 * Stands in for Claude: gives every item its middle allowed score unless $behavior says otherwise.
 */
class FakeCriterionScorer implements CriterionScorer
{
    /** @var list<string> item codes, in call order */
    public array $calls = [];

    public string $lastDocument = '';

    /** @var (Closure(Question): (array<string, mixed>|null))|null return a result, null for the default, or throw */
    public ?Closure $behavior = null;

    public function score(Question $question, string $proposalTitle, string $documentText): array
    {
        $this->calls[] = $question->item_code;
        $this->lastDocument = $documentText;

        return ($this->behavior ? ($this->behavior)($question) : null) ?? [
            'score' => (float) $question->allowed_scores[1],
            'analysis' => "Analysis for item {$question->item_code}.",
            'recommendation' => "Recommendation for item {$question->item_code}.",
            'evidence_sections' => [1],
            'model' => 'fake-model',
        ];
    }
}
