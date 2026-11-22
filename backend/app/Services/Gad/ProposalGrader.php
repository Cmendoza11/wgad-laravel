<?php

namespace App\Services\Gad;

use App\Enums\GadRating;
use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Models\Question;
use App\Models\User;
use App\Notifications\WorkflowNotification;
use App\Support\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ProposalGrader
{
    public function __construct(
        private ScoreCalculator $calculator,
        private ChecklistTemplate $template,
        private ProposalDocument $document,
    ) {}

    /**
     * @return Collection<int, Question>
     */
    public function questions(): Collection
    {
        return Question::active()->get();
    }

    /**
     * @return array<int, array{score: ?float, comment: ?string}> keyed by question_id
     */
    public function savedScores(Proposal $proposal): array
    {
        return $proposal->scores()->get()
            ->mapWithKeys(fn ($s) => [$s->question_id => ['score' => $s->score, 'comment' => $s->comment]])
            ->all();
    }

    /**
     * @param  Collection<int, Question>|null  $questions
     * @return array{itemScores: array<int, ?float>, total: float, maxTotal: float, leafCount: int, scoredCount: int, complete: bool, rating: GadRating, attributionPercent: int}
     */
    public function summary(Proposal $proposal, ?Collection $questions = null): array
    {
        $scores = collect($this->savedScores($proposal))->map(fn ($s) => $s['score'])->all();

        return $this->calculator->calculate($questions ?? $this->questions(), $scores);
    }

    /**
     * Number of items a scorer has to fill in.
     */
    public function leafCount(): int
    {
        return $this->calculator->calculate($this->questions(), [])['leafCount'];
    }

    public function isLeaf(Question $question, ?Collection $questions = null): bool
    {
        $parentCodes = ($questions ?? $this->questions())->pluck('parent_code')->filter()->unique()->all();

        return $this->calculator->isLeaf($question, $parentCodes);
    }

    public function saveScore(Proposal $proposal, Question $question, ?float $score, ?string $comment, User $scorer): void
    {
        if (! $question->is_active || ! $this->isLeaf($question)) {
            throw ValidationException::withMessages(['score' => 'This item is computed from its sub-items and cannot be scored directly.']);
        }

        if ($score !== null && ! $question->allowsScore($score)) {
            throw ValidationException::withMessages([
                'score' => 'Allowed scores for item '.$question->item_code.': '.implode(', ', $question->allowed_scores).'.',
            ]);
        }

        $proposal->scores()->updateOrCreate(
            ['question_id' => $question->id],
            ['score' => $score, 'comment' => $comment, 'scorer_id' => $scorer->id],
        );
    }

    /**
     * Fill the GAD Score Form with the proposal's saved scores and comments and write it to $outputPath.
     * Used when the proposal is returned, and for a copy of the scores at any time while grading.
     *
     * @param  array<int, string>  $fallbackComments  question_id => text used where the scorer left no comment (AI recommendations)
     * @param  Collection<int, Question>|null  $questions
     * @param  array{itemScores: array<int, ?float>, total: float}|null  $summary
     */
    public function writeScoreForm(Proposal $proposal, string $outputPath, array $fallbackComments = [], ?Collection $questions = null, ?array $summary = null): void
    {
        $questions ??= $this->questions();
        $summary ??= $this->summary($proposal, $questions);
        $saved = $this->savedScores($proposal);
        $rowByCode = $questions->pluck('excel_row', 'item_code');

        $rows = [];
        foreach ($questions as $q) {
            if ($q->excel_row) {
                $rows[$q->excel_row] = [
                    'code' => $q->item_code,
                    'score' => $summary['itemScores'][$q->id] ?? null,
                    'max' => $q->max_score,
                    'comment' => ($saved[$q->id]['comment'] ?? null) ?: self::excerpt($fallbackComments[$q->id] ?? ''),
                    'parent_row' => $q->parent_code !== null ? ($rowByCode[$q->parent_code] ?? null) : null,
                ];
            }
        }

        $document = $this->documentDetails(Storage::disk('local')->path($proposal->file_path));
        $proposal->loadMissing('office', 'sender');

        $this->template->export(ChecklistTemplate::defaultPath(), $outputPath, $rows, $summary['total'], [
            'program_title' => $document['program_title'],
            'project_title' => $proposal->title,
            'office' => $proposal->office?->name,
            'proponents' => $document['proponents'] ?? $proposal->sender?->name,
            'positions' => $document['positions'],
        ]);
    }

    /**
     * Lock in the score, write the graded workbook and hand the proposal back to its sender.
     *
     * @param  array<int, string>  $fallbackComments  question_id => text used where the scorer left no comment (AI recommendations)
     */
    public function finalize(Proposal $proposal, ?string $notes, User $scorer, array $fallbackComments = []): Proposal
    {
        $questions = $this->questions();
        $summary = $this->summary($proposal, $questions);

        if (! $summary['complete']) {
            throw ValidationException::withMessages([
                'scores' => "Score every item before returning the proposal ({$summary['scoredCount']} of {$summary['leafCount']} done).",
            ]);
        }

        $disk = Storage::disk('local');
        $stamp = now()->format('Y/m');
        $suffix = "proposal_{$proposal->id}_".now()->format('Ymd_His');

        $relative = "graded/{$stamp}/{$suffix}.xlsx";
        $disk->makeDirectory(dirname($relative));
        $this->writeScoreForm($proposal, $disk->path($relative), $fallbackComments, $questions, $summary);

        $reviewed = $this->writeReviewedDocument($disk->path($proposal->file_path), "reviewed/{$stamp}/{$suffix}_reviewed.docx", $summary['rating']->remark($summary['total']));

        DB::transaction(function () use ($proposal, $summary, $notes, $relative, $reviewed) {
            $proposal->update([
                'status' => ProposalStatus::Finished,
                'total_score' => $summary['total'],
                'rating' => $summary['rating'],
                'gad_attribution_percent' => $summary['attributionPercent'],
                'scoring_notes' => $notes,
                'graded_excel_path' => $relative,
                'reviewed_docx_path' => $reviewed,
                'returned_at' => now(),
            ]);
        });

        Audit::log(
            'proposal_returned',
            "Returned to the proponent with total {$summary['total']} / {$summary['maxTotal']} ({$summary['rating']->label()}, {$summary['attributionPercent']}% GAD budget attribution)",
            $proposal,
        );

        $proposal->sender->notify(new WorkflowNotification(
            'Your proposal has been scored',
            "'{$proposal->title}' scored {$summary['total']} / {$summary['maxTotal']}: {$summary['rating']->label()}. "
                ."{$summary['attributionPercent']}% of its budget may be attributed to GAD. "
                .'Your proposal with the GAD comment and the GAD Score Form (Excel) are ready to download.',
            $proposal,
            '/sender',
        ));

        return $proposal;
    }

    /**
     * Program title and proponents as written in the proposal; empty when the document cannot be read.
     *
     * @return array{program_title: ?string, proponents: ?string, positions: ?string}
     */
    private function documentDetails(string $docxPath): array
    {
        try {
            return $this->document->details($docxPath);
        } catch (RuntimeException) {
            return ['program_title' => null, 'proponents' => null, 'positions' => null];
        }
    }

    /**
     * The proposal with the GAD evaluator's comment written in; null when the document has no GAD "Comment:" line.
     */
    private function writeReviewedDocument(string $sourcePath, string $relative, string $remark): ?string
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory(dirname($relative));

        try {
            return $this->document->writeGadComment($sourcePath, $disk->path($relative), $remark) ? $relative : null;
        } catch (RuntimeException) {
            $disk->delete($relative);

            return null;
        }
    }

    /**
     * A comment short enough for the form's comment column: whole sentences up to about 240 characters.
     */
    private static function excerpt(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if (mb_strlen($text) <= 240) {
            return $text;
        }

        $excerpt = '';
        foreach (preg_split('/(?<=[.!?])\s+/u', $text) ?: [] as $sentence) {
            if ($excerpt !== '' && mb_strlen($excerpt.' '.$sentence) > 240) {
                break;
            }
            $excerpt = trim($excerpt.' '.$sentence);
        }

        return mb_strlen($excerpt) > 240 ? Str::limit($excerpt, 237) : $excerpt;
    }
}
