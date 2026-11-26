<?php

namespace App\Services\Gad;

use App\Enums\GadRating;
use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Models\ProposalRevision;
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

        $previous = $proposal->scores()->where('question_id', $question->id)->value('score');

        $proposal->scores()->updateOrCreate(
            ['question_id' => $question->id],
            ['score' => $score, 'comment' => $comment, 'scorer_id' => $scorer->id],
        );

        // The proposal's history shows every score change (saving only a comment is not one).
        $old = $previous === null ? null : (float) $previous;
        if ($old !== $score) {
            Audit::log(
                'score_changed',
                'Item '.ProposalHistory::itemLabel($question->item_code).': '.self::scoreText($old).' → '.self::scoreText($score),
                $proposal,
                $scorer->id,
            );
        }
    }

    private static function scoreText(?float $score): string
    {
        return $score === null ? 'not scored' : rtrim(rtrim(number_format($score, 2, '.', ''), '0'), '.');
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
                $score = $summary['itemScores'][$q->id] ?? null;
                // The scorer's own comment is kept as written. Without one, the AI's recommendation is only worth
                // printing where points were lost, and only as one short line: several items share one comment cell.
                $lostPoints = $score === null || $score < (float) $q->max_score - 0.001;
                $rows[$q->excel_row] = [
                    'code' => $q->item_code,
                    'score' => $score,
                    'max' => $q->max_score,
                    'comment' => ($saved[$q->id]['comment'] ?? null) ?: ($lostPoints ? self::brief($fallbackComments[$q->id] ?? '') : ''),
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
        // Unique per return: a proposal re-scored and returned again within the same second must never overwrite the
        // files of the evaluation it replaced (those stay in its history).
        $suffix = "proposal_{$proposal->id}_".now()->format('Ymd_His').'_'.Str::lower(Str::random(6));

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

        // Re-scored: the proposal was reopened after it had been returned (the earlier evaluation is in its history).
        $rescored = $proposal->revisions()->where('kind', ProposalRevision::KIND_RESCORE)->where('revision', $proposal->revision)->exists();

        Audit::log(
            'proposal_returned',
            ($rescored ? 'Re-scored and returned' : 'Returned')." to the proponent with total {$summary['total']} / {$summary['maxTotal']} ({$summary['rating']->label()}, {$summary['attributionPercent']}% GAD budget attribution)",
            $proposal,
        );

        $proposal->sender->notify(new WorkflowNotification(
            $rescored ? 'Your proposal has been re-scored' : 'Your proposal has been scored',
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

    /** The longest an AI recommendation may be in the form's comment column. */
    public const BRIEF_COMMENT_CHARS = 100;

    /**
     * An AI recommendation cut down to its main point for the printed form: the first sentence, and if that is still
     * long, up to the last clause break (comma, semicolon, colon, dash) outside brackets, or else at a word with "…".
     * The full recommendation stays on the scoring page and the results page.
     */
    public static function brief(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '') {
            return '';
        }

        $sentence = trim(preg_split('/(?<=[.!?])\s+/u', $text)[0] ?? $text);
        if (mb_strlen($sentence) > self::BRIEF_COMMENT_CHARS) {
            $cut = mb_substr($sentence, 0, self::BRIEF_COMMENT_CHARS);
            // The cut ends on a whole word when the next character is a space.
            $wholeWord = mb_substr($sentence, self::BRIEF_COMMENT_CHARS, 1) === ' ';
            // Never inside brackets: "(such as stereotypes" would print an unclosed bracket.
            $open = mb_strrpos($cut, '(');
            if ($open !== false && mb_strrpos($cut, ')') < $open) {
                $cut = rtrim(mb_substr($cut, 0, $open));
                $wholeWord = true;
            }
            $break = 0;
            foreach ([', ', '; ', ': ', ' – ', ' — '] as $separator) {
                $position = mb_strrpos($cut, $separator);
                if ($position !== false && $position > $break) {
                    $break = $position;
                }
            }

            $sentence = $break >= self::BRIEF_COMMENT_CHARS / 2
                ? rtrim(mb_substr($sentence, 0, $break), ' ,;:–—').'.'
                : rtrim($wholeWord ? $cut : mb_substr($cut, 0, (int) mb_strrpos($cut, ' ')), ' ,;:–—').'…';
        }

        return Str::ucfirst($sentence);
    }
}
