<?php

namespace App\Services\Gad;

use App\Enums\GadRating;
use App\Models\Question;
use Illuminate\Support\Collection;

/**
 * HGDG scoring rules:
 *  - "Leaf" items are scored by hand: sub-items (3.1, 6.2, ...) and main items without sub-items.
 *  - A main item that has sub-items scores the sum of its sub-items, capped at its own maximum.
 *  - The total GAD score is the sum of the main items (max 20).
 *  - The total decides the rating and the share of the budget attributable to GAD (config wgad.budget_attribution).
 */
class ScoreCalculator
{
    /**
     * @param  Collection<int, Question>  $questions  active questions
     * @param  array<int, ?float>  $scores  question_id => score (leaf items only)
     * @return array{
     *     itemScores: array<int, ?float>,
     *     total: float,
     *     maxTotal: float,
     *     leafCount: int,
     *     scoredCount: int,
     *     complete: bool,
     *     rating: GadRating,
     *     attributionPercent: int
     * }
     */
    public function calculate(Collection $questions, array $scores): array
    {
        $parentCodes = $questions->pluck('parent_code')->filter()->unique()->all();
        $children = $questions->whereNotNull('parent_code')->groupBy('parent_code');

        $itemScores = [];
        $leafCount = 0;
        $scoredCount = 0;

        foreach ($questions as $q) {
            if ($this->isLeaf($q, $parentCodes)) {
                $leafCount++;
                $score = $scores[$q->id] ?? null;
                $itemScores[$q->id] = $score;
                if ($score !== null) {
                    $scoredCount++;
                }
            }
        }

        $total = 0.0;
        $maxTotal = 0.0;
        foreach ($questions->whereNull('parent_code') as $main) {
            $maxTotal += $main->max_score;

            if (in_array($main->item_code, $parentCodes, true)) {
                $subScores = $children->get($main->item_code, collect())->map(fn ($c) => $itemScores[$c->id] ?? null);
                $sum = $subScores->filter(fn ($s) => $s !== null)->sum();
                $itemScores[$main->id] = $subScores->contains(fn ($s) => $s !== null)
                    ? round(min($sum, $main->max_score), 2)
                    : null;
            }

            $total += $itemScores[$main->id] ?? 0;
        }

        $total = round(min($total, $maxTotal), 2);

        return [
            'itemScores' => $itemScores,
            'total' => $total,
            'maxTotal' => round($maxTotal, 2),
            'leafCount' => $leafCount,
            'scoredCount' => $scoredCount,
            'complete' => $leafCount > 0 && $scoredCount === $leafCount,
            'rating' => GadRating::fromScore($total),
            'attributionPercent' => $this->attributionPercent($total),
        ];
    }

    /**
     * Share (%) of a project's budget that may be counted toward the GAD budget for this total score.
     */
    public function attributionPercent(float $total): int
    {
        $bands = collect(config('wgad.budget_attribution'))->sortByDesc('min');

        foreach ($bands as $band) {
            if ($total + 0.0001 >= (float) $band['min']) {
                return (int) $band['percent'];
            }
        }

        return 0;
    }

    /**
     * @param  list<string>  $parentCodes
     */
    public function isLeaf(Question $question, array $parentCodes): bool
    {
        return $question->parent_code !== null || ! in_array($question->item_code, $parentCodes, true);
    }
}
