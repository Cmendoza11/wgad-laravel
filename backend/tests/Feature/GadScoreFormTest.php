<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Models\Proposal;
use App\Models\Question;
use App\Models\User;
use App\Services\Gad\Ai\AiRunStore;
use App\Services\Gad\QuestionSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesDocxFiles;
use Tests\TestCase;
use ZipArchive;

/**
 * Returning a proposal fills in the GAD Score Form the way the GAD office does by hand, and writes the
 * evaluator's comment into the proposal's "Reviewed and Checked by" block.
 */
class GadScoreFormTest extends TestCase
{
    use CreatesDocxFiles, RefreshDatabase;

    /**
     * The IT Day 2026 evaluation: 13.5, gender-sensitive.
     *
     * @var array<string, float>
     */
    private const IT_DAY_SCORES = [
        '1' => 2, '2' => 0, '3.1' => 0.5, '3.2' => 1, '4.1' => 1, '4.2' => 1, '5' => 2,
        '6.1' => 0.67, '6.2' => 0.67, '6.3' => 0.67, '7' => 0, '8' => 0, '9.1' => 1, '9.2' => 1,
        '10.1' => 0.67, '10.2' => 0.67, '10.3' => 0.67,
    ];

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

    public function test_returned_proposal_gets_a_filled_score_form_and_a_reviewed_document()
    {
        $proposal = $this->gradingProposal([
            'PROJECT TITLE: IT DAY 2026',
            'PROPONENT: MINDORO STATE UNIVERSITY - BONGABONG CAMPUS',
            'CONTACT PERSON: MS. HANNAH JOY Y. PAZ',
            'President, ITS',
            'MR. CHRISTIAN I. CABRERA, MSIT',
            'Adviser, ITS',
            'TOTAL PROJECT COST : Php. 25,000.00',
            'Gender and Development (GAD) Office: Provide guidance on gender-responsive planning.',
            'Prepared by:',
            'HANNAH JOY Y. PAZ',
            'ITS, President',
            'Reviewed and Checked by:',
            'JAMAEL G. BANTOG',
            'Deputy Director for Gender and Development (GAD) - Bongabong Campus',
            'Comment: old remark from an earlier evaluation',
            'KAYCEE H. NUESTRO, MBM',
            'Focal Person, Planning, Monitoring and Evaluation (PME) Office - Bongabong Campus',
            'Comment:',
        ]);
        $this->scoreAndReturn($proposal, ['1' => 'Women and men were consulted in planning.', '3.1' => 'Gaps are partly stated.', '3.2' => 'Opportunities are recognised.']);

        $proposal->refresh();
        $this->assertSame(13.5, $proposal->total_score);
        $remark = 'Proposed project is gender-sensitive with 13.5 GAD Score (Project passes the GAD test).';
        $this->assertSame($remark, $proposal->gad_remark);

        $cells = $this->sheetCells(Storage::disk('local')->path($proposal->graded_excel_path));

        // Header details.
        $this->assertSame('PROJECT TITLE: IT Day 2026', $cells['A2']['value']);
        $this->assertSame('DEPARTMENT/COLLEGE/UNIT/OFFICE: College of Computer Studies', $cells['D2']['value']);
        $this->assertSame('PROPONENT(S): MS. HANNAH JOY Y. PAZ / MR. CHRISTIAN I. CABRERA, MSIT', $cells['A3']['value']);
        $this->assertSame('POSITION/DESIGNATION: President, ITS / Adviser, ITS', $cells['D3']['value']);

        // Col. 2: the score sits under No / Partly yes / Yes; elements with sub-items sum them per column.
        $this->assertSame('2', $cells['E9']['value']);
        $this->assertSame('0', $cells['C10']['value']);
        $this->assertSame('0.5', $cells['D11']['value']);
        $this->assertSame('1', $cells['E11']['value']);
        $this->assertSame('0.5', $cells['D12']['value']);
        $this->assertSame('1', $cells['E13']['value']);
        $this->assertSame('2', $cells['E28']['value'], '3 × 0.67 is capped at the element maximum');

        // Col. 3: element scores only, so the template's SUM(F9:F28) total stays right.
        $this->assertSame('1.5', $cells['F11']['value']);
        $this->assertArrayNotHasKey('F12', array_filter($cells, fn ($c) => $c['value'] !== ''));
        $this->assertSame('13.5', $cells['F32']['value']);
        $this->assertSame('SUM(F9:F28)', $cells['F32']['formula']);
        $this->assertSame('SUM(C12:C13)', $cells['C11']['formula'], "the GAD office's own formulas are kept");

        // The whole GAD office workbook comes back, including its PIMME (Box P2) sheet.
        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($proposal->graded_excel_path));
        $this->assertStringContainsString('name="PIMME"', (string) $zip->getFromName('xl/workbook.xml'));
        $zip->close();

        // Col. 4: one comment block per merged comment cell, and the interpretation beside the total.
        $this->assertSame('Women and men were consulted in planning.', $cells['G9']['value']);
        $this->assertSame("3.1 – Gaps are partly stated.\n3.2 – Opportunities are recognised.", $cells['G11']['value']);
        $this->assertSame('Proposed project is gender-sensitive (Project passes the GAD test).', $cells['G32']['value']);

        // The proposal itself carries the GAD comment, replacing the old one; the PME comment line is untouched.
        $paragraphs = $this->docxParagraphs(Storage::disk('local')->path($proposal->reviewed_docx_path));
        $this->assertContains("Comment: {$remark}", $paragraphs);
        $this->assertNotContains('Comment: old remark from an earlier evaluation', $paragraphs);
        $this->assertSame('Comment:', end($paragraphs));

        $this->actingAs($this->sender)->get(route('proposals.reviewed', $proposal))
            ->assertOk()
            ->assertDownload('proposal-GAD-reviewed-rev1.docx');
        $this->actingAs(User::factory()->sender()->create())->get(route('proposals.reviewed', $proposal))->assertForbidden();

        // The proponent gets back their proposal with the comment and the filled score form; other proponents get neither.
        $this->actingAs($this->sender)->get(route('proposals.graded', $proposal))->assertOk();
        $this->actingAs($this->scorer)->get(route('proposals.graded', $proposal))->assertOk();
        $this->actingAs(User::factory()->sender()->create())->get(route('proposals.graded', $proposal))->assertForbidden();
    }

    public function test_the_score_form_keeps_ai_comments_short_and_only_where_points_were_lost()
    {
        $proposal = $this->gradingProposal(['PROJECT TITLE: IT DAY 2026', 'Prepared by:']);
        $ids = Question::whereIn('item_code', ['1', '2', '7'])->pluck('id', 'item_code');
        app(AiRunStore::class)->update($proposal->id, fn () => ['status' => 'finished', 'items' => [
            // Full marks: nothing to fix, so no comment on the form.
            $ids['1'] => ['status' => 'scored', 'recommendation' => 'Keep documenting the consultations with women and men.', 'form_comment' => 'Women and men were consulted.'],
            // Points lost: the AI's short form comment.
            $ids['2'] => ['status' => 'scored', 'recommendation' => 'A long recommendation the form does not need in full.', 'form_comment' => 'Add sex-disaggregated data on the participants.'],
            // A run from before the short comment existed: the recommendation cut at a clause break.
            $ids['7'] => ['status' => 'scored', 'recommendation' => 'Establish explicit targets for the share of female finalists, and track them in the monitoring plan across all three days of the event. Report them.'],
        ]]);

        $this->scoreAndReturn($proposal, ['8' => 'The scorer wrote this one, and it is kept exactly as written, however long it is.']);

        $cells = $this->sheetCells(Storage::disk('local')->path($proposal->fresh()->graded_excel_path));
        $this->assertSame('', $cells['G9']['value'] ?? '');
        $this->assertSame('Add sex-disaggregated data on the participants.', $cells['G10']['value']);
        $this->assertStringContainsString('7 – Establish explicit targets for the share of female finalists.', $cells['G15']['value']);
        $this->assertStringContainsString('8 – The scorer wrote this one, and it is kept exactly as written, however long it is.', $cells['G15']['value']);
    }

    public function test_a_document_without_a_gad_comment_line_is_still_returned_without_a_reviewed_copy()
    {
        $proposal = $this->gradingProposal(['PROJECT TITLE: IT DAY 2026', 'Prepared by:', 'HANNAH JOY Y. PAZ', 'ITS, President']);
        $this->scoreAndReturn($proposal);

        $proposal->refresh();
        $this->assertNotNull($proposal->graded_excel_path);
        $this->assertNull($proposal->reviewed_docx_path);
        $this->assertFalse($proposal->has_reviewed_document);
        $this->assertNotNull($proposal->gad_remark);

        $cells = $this->sheetCells(Storage::disk('local')->path($proposal->graded_excel_path));
        $this->assertSame('PROPONENT(S): HANNAH JOY Y. PAZ', $cells['A3']['value']);
        $this->assertSame('POSITION/DESIGNATION: ITS, President', $cells['D3']['value']);

        $this->actingAs($this->sender)->get(route('proposals.reviewed', $proposal))->assertForbidden();
    }

    public function test_the_scorer_can_save_the_score_form_as_excel_while_grading_and_after_returning()
    {
        $proposal = $this->gradingProposal(['PROJECT TITLE: IT DAY 2026', 'Prepared by:', 'HANNAH JOY Y. PAZ', 'ITS, President']);
        $this->actingAs($this->scorer)
            ->putJson(route('scoring.scores.save', [$proposal, Question::where('item_code', '1')->firstOrFail()]), ['score' => 2])
            ->assertSuccessful();

        // While grading: a copy with the scores saved so far; nothing is stored or locked.
        $draft = $this->actingAs($this->scorer)->get(route('proposals.score-form', $proposal))
            ->assertOk()
            ->assertDownload('GAD-Score-Form-it-day-2026-rev1-draft.xlsx');
        $cells = $this->sheetCells($draft->baseResponse->getFile()->getPathname());
        $this->assertSame('2', $cells['E9']['value']);
        $this->assertSame('2', $cells['F32']['value']);
        $this->assertNull($proposal->fresh()->graded_excel_path);

        $this->actingAs($this->sender)->get(route('proposals.score-form', $proposal))->assertForbidden();

        // Once returned: the form that was locked in.
        $this->scoreAndReturn($proposal);
        $this->actingAs($this->scorer)->get(route('proposals.score-form', $proposal))
            ->assertOk()
            ->assertDownload('GAD-Score-Form-it-day-2026-rev1.xlsx');
    }

    /**
     * @param  list<string>  $paragraphs
     */
    private function gradingProposal(array $paragraphs): Proposal
    {
        $path = 'proposals/test/it-day.docx';
        Storage::disk('local')->put($path, $this->docxBytes($paragraphs));

        return Proposal::factory()->grading($this->scorer)->create([
            'title' => 'IT Day 2026',
            'sender_id' => $this->sender->id,
            'office_id' => Office::factory()->create(['name' => 'College of Computer Studies'])->id,
            'file_path' => $path,
            'original_filename' => 'proposal.docx',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ]);
    }

    /**
     * @param  array<string, string>  $comments  item code => comment
     */
    private function scoreAndReturn(Proposal $proposal, array $comments = []): void
    {
        foreach (self::IT_DAY_SCORES as $code => $score) {
            $question = Question::where('item_code', $code)->firstOrFail();
            $this->actingAs($this->scorer)
                ->putJson(route('scoring.scores.save', [$proposal, $question]), ['score' => $score, 'comment' => $comments[$code] ?? null])
                ->assertSuccessful();
        }

        $this->actingAs($this->scorer)->postJson(route('scoring.finalize', $proposal))->assertOk();
    }

    /**
     * @return array<string, array{value: string, formula: ?string}>
     */
    private function sheetCells(string $path): array
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = simplexml_load_string((string) $zip->getFromName('xl/worksheets/sheet1.xml'));
        $shared = [];
        $strings = $zip->getFromName('xl/sharedStrings.xml');
        if ($strings !== false) {
            foreach (simplexml_load_string($strings)->si as $si) {
                $shared[] = trim(implode('', array_map('strval', $si->xpath('.//*[local-name()="t"]'))));
            }
        }
        $zip->close();

        $cells = [];
        foreach ($xml->sheetData->row as $row) {
            foreach ($row->c as $c) {
                $value = match ((string) $c['t']) {
                    'inlineStr' => (string) $c->is->t,
                    's' => $shared[(int) $c->v] ?? '',
                    default => (string) $c->v,
                };
                $cells[(string) $c['r']] = ['value' => $value, 'formula' => isset($c->f) ? (string) $c->f : null];
            }
        }

        return $cells;
    }

    /**
     * @return list<string>
     */
    private function docxParagraphs(string $path): array
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = simplexml_load_string((string) $zip->getFromName('word/document.xml'));
        $zip->close();

        return array_map(
            fn ($p) => implode('', array_map('strval', $p->xpath('.//*[local-name()="t"]'))),
            $xml->xpath('//*[local-name()="body"]/*[local-name()="p"]'),
        );
    }
}
