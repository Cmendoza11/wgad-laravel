<?php

namespace App\Enums;

enum ProposalStatus: string
{
    case Pending = 'pending';
    case NowGrading = 'now_grading';
    case Finished = 'finished';
    /** Turned away by the scorer before scoring, with a reason for the proponent. */
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::NowGrading => 'Now Grading',
            self::Finished => 'Finished',
            self::Rejected => 'Rejected',
        };
    }
}
