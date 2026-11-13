<?php

namespace App\Jobs;

use App\Services\Gad\Ai\AiScoringService;
use App\Services\Gad\Ai\CriterionScorer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One AI call for one checklist item. Each job scores the first of its question ids and dispatches the next job,
 * so criteria are processed one at a time and every job stays well inside the queue's retry_after window.
 * Retries are re-dispatches with $attempt + 1 (see AiScoringService::step), not queue-level retries.
 */
class ScoreCriterion implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * @param  list<int>  $questionIds  question ids still to score, head first
     */
    public function __construct(
        public int $proposalId,
        public string $runId,
        public array $questionIds,
        public int $attempt = 1,
    ) {}

    public function handle(AiScoringService $service, CriterionScorer $scorer): void
    {
        $service->step($this->proposalId, $this->runId, $this->questionIds, $this->attempt, $scorer);
    }
}
