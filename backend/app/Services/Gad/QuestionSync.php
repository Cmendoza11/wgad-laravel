<?php

namespace App\Services\Gad;

use App\Models\Question;
use Illuminate\Support\Facades\DB;

/**
 * Loads the question bank from the checklist template, keyed by item code.
 * Existing questions keep their IDs (so saved scores survive); items missing from the template are deactivated.
 */
class QuestionSync
{
    public function __construct(private ChecklistTemplate $template) {}

    public function sync(?string $templatePath = null, ?int $userId = null): int
    {
        $parsed = $this->template->parse($templatePath ?? ChecklistTemplate::defaultPath());
        $category = $parsed['meta']['sheetName'];

        DB::transaction(function () use ($parsed, $category, $userId) {
            $codes = [];
            foreach ($parsed['items'] as $index => $item) {
                $codes[] = $item['item_code'];
                Question::updateOrCreate(
                    ['item_code' => $item['item_code']],
                    [
                        'parent_code' => $item['parent_code'],
                        'category' => $category,
                        'question_text' => $item['question_text'],
                        'max_score' => $item['max_score'],
                        'allowed_scores' => $item['allowed_scores'],
                        'sort_order' => $index,
                        'is_active' => true,
                        'excel_row' => $item['excel_row'],
                        'updated_by' => $userId,
                    ],
                );
            }

            Question::whereNotIn('item_code', $codes)->update(['is_active' => false]);
        });

        return count($parsed['items']);
    }
}
