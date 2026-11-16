<?php

namespace App\Enums;

use App\Models\Proposal;

/**
 * Where a proposal is in the review, as the scorer and the proponent see it. Finer than ProposalStatus:
 * a proposal in grading is "accepted" until the first score, "now scoring" while criteria are being scored,
 * and "scored" once every criterion has a score but it has not been returned yet.
 */
enum ProposalStage: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case NowScoring = 'now_scoring';
    case Scored = 'scored';
    case Finished = 'finished';
    case Rejected = 'rejected';

    /**
     * @param  int  $scoredItems  criteria with a score (withCount 'scored_items')
     */
    public static function of(Proposal $proposal, int $scoredItems, int $leafCount): self
    {
        return match ($proposal->status) {
            ProposalStatus::Pending => self::Pending,
            ProposalStatus::Finished => self::Finished,
            ProposalStatus::Rejected => self::Rejected,
            ProposalStatus::NowGrading => match (true) {
                $scoredItems === 0 => self::Accepted,
                $leafCount > 0 && $scoredItems >= $leafCount => self::Scored,
                default => self::NowScoring,
            },
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Accepted => 'Accepted',
            self::NowScoring => 'Now scoring',
            self::Scored => 'Scored',
            self::Finished => 'Finished',
            self::Rejected => 'Rejected',
        };
    }
}
