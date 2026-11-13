<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Question;
use App\Services\Gad\ChecklistTemplate;
use App\Services\Gad\QuestionSync;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QuestionController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'questions' => Question::with('editor:id,name')->orderBy('sort_order')->get(),
        ]);
    }

    public function update(Request $request, Question $question): JsonResponse
    {
        $validated = $request->validate([
            'question_text' => ['required', 'string', 'max:5000'],
            'max_score' => ['required', 'numeric', 'min:0.01', 'max:20'],
        ]);

        $max = round((float) $validated['max_score'], 2);
        $question->update([
            'question_text' => $validated['question_text'],
            'max_score' => $max,
            'allowed_scores' => ChecklistTemplate::extractAllowedScores($validated['question_text'], $max),
            'updated_by' => $request->user()->id,
        ]);

        Audit::log('question_updated', "Updated item {$question->item_code}");

        return response()->json(['message' => "Item {$question->item_code} updated."]);
    }

    public function sync(Request $request, QuestionSync $sync): JsonResponse
    {
        $count = $sync->sync(userId: $request->user()->id);
        Audit::log('questions_synced', "Reloaded {$count} items from the Excel template");

        return response()->json(['message' => "Reloaded {$count} items from the Excel template."]);
    }
}
