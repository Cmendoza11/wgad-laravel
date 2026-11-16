<?php

namespace App\Services\Gad\Ai;

use App\Models\Question;
use Illuminate\Support\Collection;

/**
 * A provider fast and large enough to score the whole checklist in one request. The scoring run tries this first
 * and scores any item it gets no usable answer for one at a time (CriterionScorer::score).
 */
interface BatchCriterionScorer extends CriterionScorer
{
    /**
     * Results keyed by question id; null where that item's answer was missing or unusable.
     *
     * @param  Collection<int, Question>  $questions
     * @return array<int, array{score: float, analysis: string, recommendation: string, evidence_sections: list<int>, model: string}|null>
     *
     * @throws AiScoringException when the request itself failed
     */
    public function scoreMany(Collection $questions, string $proposalTitle, string $documentText): array;
}
