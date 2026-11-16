<?php

namespace App\Enums;

/**
 * HGDG interpretation bands for the total GAD score (0–20).
 */
enum GadRating: string
{
    case Invisible = 'invisible';
    case ConditionalPass = 'conditional_pass';
    case GenderSensitive = 'gender_sensitive';
    case GenderResponsive = 'gender_responsive';

    public static function fromScore(float $total): self
    {
        return match (true) {
            $total < 4 => self::Invisible,
            $total < 8 => self::ConditionalPass,
            $total < 15 => self::GenderSensitive,
            default => self::GenderResponsive,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Invisible => 'GAD is invisible',
            self::ConditionalPass => 'Conditional Pass',
            self::GenderSensitive => 'Gender-Sensitive',
            self::GenderResponsive => 'Gender-Responsive',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Invisible => 'GAD is invisible in the project (needs GAD technical assistance).',
            self::ConditionalPass => 'Proposed project has promising GAD prospects (conditional pass, pending identification of gender issues and strategies to address them, and inclusion of sex-disaggregated data in the M&E plan).',
            self::GenderSensitive => 'Proposed project is gender-sensitive (passes the GAD test).',
            self::GenderResponsive => 'Proposed project is gender-responsive (the proponent is to be commended).',
        };
    }

    /**
     * The GAD evaluator's comment for the proposal's signature block, worded after the GAD Score Form interpretation,
     * e.g. "Proposed project is gender-sensitive with 13.5 GAD Score (Project passes the GAD test)."
     */
    public function remark(float $total): string
    {
        $score = self::formatScore($total);

        return match ($this) {
            self::Invisible => "GAD is invisible in the project with {$score} GAD Score (needs GAD technical assistance).",
            self::ConditionalPass => "Proposed project has promising GAD prospects with {$score} GAD Score (proposal earning a \"conditional pass\").",
            self::GenderSensitive => "Proposed project is gender-sensitive with {$score} GAD Score (Project passes the GAD test).",
            self::GenderResponsive => "Proposed project is gender-responsive with {$score} GAD Score (the Proponent to be commended).",
        };
    }

    /**
     * 13.5 => "13.5", 14.0 => "14", 3.67 => "3.67".
     */
    public static function formatScore(float $score): string
    {
        return rtrim(rtrim(number_format(round($score, 2), 2, '.', ''), '0'), '.');
    }
}
