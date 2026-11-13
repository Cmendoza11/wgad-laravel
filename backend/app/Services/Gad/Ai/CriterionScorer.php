<?php

namespace App\Services\Gad\Ai;

use App\Models\Question;

interface CriterionScorer
{
    /**
     * Score one checklist item against the proposal.
     *
     * @param  string  $documentText  the proposal as "[Section n] Title" blocks (see DocxSections::toText)
     * @return array{score: float, analysis: string, recommendation: string, evidence_sections: list<int>, model: string}
     *
     * @throws AiScoringException
     */
    public function score(Question $question, string $proposalTitle, string $documentText): array;
}
