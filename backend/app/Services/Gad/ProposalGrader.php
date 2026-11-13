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
use Illuminate\Validation\ValidationException;

class ProposalGrader
{
    public function __construct(
        private ScoreCalculator $calculator,
        private ChecklistTemplate $template,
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

        $saved = $this->savedScores($proposal);
        $cells = [];
        foreach ($questions as $q) {
            if ($q->excel_row) {
                $cells[$q->excel_row] = [
                    'score' => $summary['itemScores'][$q->id] ?? null,
                    'comment' => ($saved[$q->id]['comment'] ?? null) ?: ($fallbackComments[$q->id] ?? ''),
                ];
            }
        }

        $relative = 'graded/'.now()->format('Y/m')."/proposal_{$proposal->id}_".now()->format('Ymd_His').'.xlsx';
        Storage::disk('local')->makeDirectory(dirname($relative));
        $this->template->export(ChecklistTemplate::defaultPath(), Storage::disk('local')->path($relative), $cells, $summary['total']);

        DB::transaction(function () use ($proposal, $summary, $notes, $relative) {
            $proposal->update([
                'status' => ProposalStatus::Finished,
                'total_score' => $summary['total'],
                'rating' => $summary['rating'],
                'gad_attribution_percent' => $summary['attributionPercent'],
                'scoring_notes' => $notes,
                'graded_excel_path' => $relative,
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
                ."{$summary['attributionPercent']}% of its budget may be attributed to GAD.",
            $proposal,
            '/sender',
        ));

        return $proposal;
    }
}
