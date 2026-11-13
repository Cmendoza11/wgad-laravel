<?php

namespace App\Enums;

enum ProposalStatus: string
{
    case Pending = 'pending';
    case NowGrading = 'now_grading';
    case Finished = 'finished';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::NowGrading => 'Now Grading',
            self::Finished => 'Finished',
        };
    }
}
