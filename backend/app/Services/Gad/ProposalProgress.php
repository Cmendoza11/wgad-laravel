<?php

namespace App\Services\Gad;

use App\Enums\ProposalStatus;
use App\Models\Proposal;

/**
 * The progress line of a proposal, the same for the proponent and the administrator:
 * Submitted → Received by a GAD scorer → Accepted → Scoring → Results returned.
 * A rejected proposal stops at "Accepted", shown as not accepted. Built from the proposal's own timestamps,
 * so it always matches its status.
 */
class ProposalProgress
{
    public const DONE = 'done';

    public const CURRENT = 'current';

    public const UPCOMING = 'upcoming';

    public const FAILED = 'failed';

    /**
     * @param  int  $scoredItems  checklist items with a score (withCount 'scored_items')
     * @param  int  $leafCount  items that are scored directly (17 for the HGDG Project Design checklist)
     * @return list<array{key: string, label: string, state: string, at: ?string, detail: ?string}>
     */
    public function steps(Proposal $proposal, int $scoredItems, int $leafCount): array
    {
        $status = $proposal->status;
        $rejected = $status === ProposalStatus::Rejected;
        $finished = $status === ProposalStatus::Finished;
        $grading = $status === ProposalStatus::NowGrading;
        $hasScorer = $proposal->assigned_scorer_id !== null;

        $steps = [
            $this->step('submitted', 'Submitted', self::DONE, $proposal->submitted_at ?? $proposal->created_at,
                $proposal->revision > 1 ? "Revision {$proposal->revision}" : null),
        ];

        $steps[] = $hasScorer
            ? $this->step('received', 'Received by a GAD scorer', self::DONE, $proposal->assigned_at, $proposal->scorer?->name)
            : $this->step('received', 'Received by a GAD scorer', $rejected ? self::UPCOMING : self::CURRENT, null, 'Waiting for a GAD scorer');

        $steps[] = match (true) {
            $rejected => $this->step('accepted', 'Not accepted', self::FAILED, $proposal->rejected_at, 'Revise it and submit again'),
            $grading || $finished => $this->step('accepted', 'Accepted for scoring', self::DONE, $proposal->accepted_at, null),
            $hasScorer => $this->step('accepted', 'Accepted for scoring', self::CURRENT, null, 'Waiting for the scorer to accept'),
            default => $this->step('accepted', 'Accepted for scoring', self::UPCOMING, null, null),
        };

        $allScored = $leafCount > 0 && $scoredItems >= $leafCount;
        $steps[] = match (true) {
            $finished => $this->step('scoring', 'Scoring', self::DONE, null, "{$leafCount} of {$leafCount} items scored"),
            $grading && $allScored => $this->step('scoring', 'Scoring', self::DONE, $proposal->helper_submitted_at, "All {$leafCount} items scored, being reviewed"),
            $grading => $this->step('scoring', 'Scoring', self::CURRENT, null, "{$scoredItems} of {$leafCount} items scored"),
            default => $this->step('scoring', 'Scoring', self::UPCOMING, null, null),
        };

        $steps[] = match (true) {
            $finished => $this->step('returned', 'Results returned', self::DONE, $proposal->returned_at,
                $proposal->total_score !== null ? rtrim(rtrim(number_format($proposal->total_score, 2), '0'), '.').' / 20 · '.$proposal->rating?->label() : null),
            $grading && $allScored => $this->step('returned', 'Results returned', self::CURRENT, null, 'Waiting to be returned'),
            default => $this->step('returned', 'Results returned', self::UPCOMING, null, null),
        };

        return $steps;
    }

    /**
     * @return array{key: string, label: string, state: string, at: ?string, detail: ?string}
     */
    private function step(string $key, string $label, string $state, mixed $at, ?string $detail): array
    {
        return ['key' => $key, 'label' => $label, 'state' => $state, 'at' => $at?->toIso8601String(), 'detail' => $detail];
    }
}
