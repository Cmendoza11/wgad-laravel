<?php

namespace Tests\Unit\Services;

use App\Services\Gad\ProposalGrader;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Shortening an AI recommendation for the printed GAD Score Form (runs made before the AI wrote a short comment).
 */
class ProposalGraderBriefTest extends TestCase
{
    #[TestWith(['Add the data source.', 'Add the data source.'])]
    #[TestWith(['explicitly describe the consultations.', 'Explicitly describe the consultations.'])]
    #[TestWith(['Add the data source. Then report it every quarter.', 'Add the data source.'])]
    #[TestWith(['', ''])]
    public function test_short_text_keeps_its_first_sentence_with_a_capital_letter(string $text, string $expected)
    {
        $this->assertSame($expected, ProposalGrader::brief($text));
    }

    public function test_a_long_sentence_ends_at_its_last_clause_break()
    {
        $brief = ProposalGrader::brief('Allocate a specific portion of the budget for GAD-related information materials, awards, or consultative activities with women.');

        $this->assertSame('Allocate a specific portion of the budget for GAD-related information materials, awards.', $brief);
    }

    public function test_a_long_sentence_is_never_cut_inside_brackets()
    {
        $brief = ProposalGrader::brief('Include an analysis of potential constraints faced by female students in the program (such as stereotypes, schedules or safety).');

        $this->assertSame('Include an analysis of potential constraints faced by female students in the program…', $brief);
    }

    public function test_a_long_sentence_without_a_clause_break_ends_at_a_word()
    {
        $brief = ProposalGrader::brief(str_repeat('word ', 30));

        // 100 characters hold exactly 20 words; the first gets a capital letter.
        $this->assertSame('Word word word word word word word word word word word word word word word word word word word word…', $brief);
        $this->assertLessThanOrEqual(ProposalGrader::BRIEF_COMMENT_CHARS + 1, mb_strlen($brief));
    }
}
