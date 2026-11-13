<?php

namespace App\Http\Controllers\Scorer;

use App\Enums\ProposalStatus;
use App\Http\Controllers\Controller;
use App\Models\Proposal;
use App\Models\Question;
use App\Services\Gad\Ai\AiScoringService;
use App\Services\Gad\ProposalGrader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ScoringController extends Controller
{
    public function __construct(
        private ProposalGrader $grader,
        private AiScoringService $ai,
    ) {}

    /**
     * Scorer inbox: proposals assigned to the current scorer (admins see everything in grading).
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $proposals = Proposal::query()
            ->with(['sender:id,name,email', 'scorer:id,name', 'office:id,name,code'])
            ->withCount(['scores as scored_items' => fn ($q) => $q->whereNotNull('score')])
            ->when(! $user->isAdmin(), fn ($q) => $q->where('assigned_scorer_id', $user->id))
            ->whereIn('status', [ProposalStatus::NowGrading, ProposalStatus::Finished])
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [ProposalStatus::NowGrading->value])
            ->latest('assigned_at')
            ->get();

        return response()->json([
            'proposals' => $proposals,
            'leafCount' => $this->grader->leafCount(),
        ]);
    }

    public function show(Proposal $proposal): JsonResponse
    {
        Gate::authorize('view', $proposal);

        $questions = $this->grader->questions();
        $parentCodes = $questions->pluck('parent_code')->filter()->unique()->values()->all();

        return response()->json([
            'proposal' => $proposal->load('sender:id,name,email', 'scorer:id,name', 'office:id,name,code'),
            'questions' => $questions->map(fn (Question $q) => [
                'id' => $q->id,
                'item_code' => $q->item_code,
                'parent_code' => $q->parent_code,
                'category' => $q->category,
                'question_text' => $q->question_text,
                'max_score' => $q->max_score,
                'allowed_scores' => $q->allowed_scores,
                'is_leaf' => $q->parent_code !== null || ! in_array($q->item_code, $parentCodes, true),
            ]),
            'sections' => $this->ai->sections($proposal),
            'canScore' => Gate::allows('score', $proposal),
            ...$this->state($proposal),
        ]);
    }

    /**
     * The parts of the scoring page that change while scoring: polled while the AI works.
     */
    public function status(Proposal $proposal): JsonResponse
    {
        Gate::authorize('view', $proposal);

        return response()->json($this->state($proposal));
    }

    public function saveScore(Request $request, Proposal $proposal, Question $question): JsonResponse
    {
        Gate::authorize('score', $proposal);

        $validated = $request->validate([
            'score' => ['nullable', 'numeric', 'min:0'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->grader->saveScore(
            $proposal,
            $question,
            isset($validated['score']) ? (float) $validated['score'] : null,
            $validated['comment'] ?? null,
            $request->user(),
        );

        return response()->json($this->state($proposal));
    }

    public function resetScore(Request $request, Proposal $proposal, Question $question): JsonResponse
    {
        Gate::authorize('score', $proposal);

        $this->ai->reset($proposal, $question, $request->user());

        return response()->json($this->state($proposal));
    }

    /**
     * Queue AI scoring: every item, only the items without an AI score yet, or a single item.
     */
    public function runAi(Request $request, Proposal $proposal): JsonResponse
    {
        Gate::authorize('score', $proposal);

        $validated = $request->validate([
            'target' => ['required', Rule::in(['all', 'unscored', 'question'])],
            'question_id' => ['required_if:target,question', 'nullable', 'integer'],
        ]);

        $target = $validated['target'] === 'question' ? (int) $validated['question_id'] : $validated['target'];
        $this->ai->start($proposal, $request->user(), $target);

        return response()->json([
            'message' => 'AI scoring started. Results appear item by item as they come in.',
            ...$this->state($proposal),
        ]);
    }

    public function acceptAi(Request $request, Proposal $proposal, Question $question): JsonResponse
    {
        Gate::authorize('score', $proposal);

        $this->ai->accept($proposal, $question, $request->user());

        return response()->json($this->state($proposal));
    }

    public function acceptAllAi(Request $request, Proposal $proposal): JsonResponse
    {
        Gate::authorize('score', $proposal);

        $count = $this->ai->acceptAll($proposal, $request->user());

        return response()->json([
            'message' => $count ? "Accepted {$count} AI score(s)." : 'No AI scores were waiting to be accepted.',
            ...$this->state($proposal),
        ]);
    }

    public function finalize(Request $request, Proposal $proposal): JsonResponse
    {
        Gate::authorize('score', $proposal);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $this->grader->finalize($proposal, $validated['notes'] ?? null, $request->user(), $this->ai->recommendations($proposal));

        return response()->json(['message' => "'{$proposal->title}' was scored and returned to the proponent."]);
    }

    /**
     * Printable evaluation results: total, rating and every item's AI score, final score and recommendation.
     */
    public function results(Proposal $proposal): JsonResponse
    {
        Gate::authorize('viewResults', $proposal);

        $questions = $this->grader->questions();
        $summary = $this->grader->summary($proposal, $questions);
        $saved = $this->grader->savedScores($proposal);
        $items = $this->ai->items($proposal);

        return response()->json([
            'proposal' => $proposal->load('sender:id,name,email', 'scorer:id,name', 'office:id,name,code'),
            'rows' => $questions->map(function (Question $q) use ($summary, $saved, $items) {
                $item = $items[$q->id] ?? null;
                $aiScore = ($item['status'] ?? null) === 'scored' ? (float) $item['ai_score'] : null;
                $final = $summary['itemScores'][$q->id] ?? null;
                $isLeaf = $this->grader->isLeaf($q);

                return [
                    'id' => $q->id,
                    'item_code' => $q->item_code,
                    'parent_code' => $q->parent_code,
                    'question_text' => $q->question_text,
                    'max_score' => $q->max_score,
                    'is_leaf' => $isLeaf,
                    'ai_score' => $aiScore,
                    'final_score' => $final,
                    'is_overridden' => $isLeaf && $aiScore !== null && $final !== null && abs($aiScore - $final) > 0.001,
                    'comment' => $saved[$q->id]['comment'] ?? null,
                    'ai_analysis' => $aiScore !== null ? $item['analysis'] : null,
                    'ai_recommendation' => $aiScore !== null ? $item['recommendation'] : null,
                ];
            }),
            'summary' => [
                'total' => $summary['total'],
                'maxTotal' => $summary['maxTotal'],
                'leafCount' => $summary['leafCount'],
                'scoredCount' => $summary['scoredCount'],
                'complete' => $summary['complete'],
                'rating' => ['label' => $summary['rating']->label(), 'value' => $summary['rating']->value, 'description' => $summary['rating']->description()],
                'attributionPercent' => $summary['attributionPercent'],
            ],
            'aiModel' => collect($items)->pluck('model')->filter()->first(),
            'generatedAt' => now()->toIso8601String(),
        ]);
    }

    /**
     * Saved scores, running totals and the AI run of a proposal.
     *
     * @return array{scores: object, summary: array<string, mixed>, ai: array<string, mixed>}
     */
    private function state(Proposal $proposal): array
    {
        $summary = $this->grader->summary($proposal);

        return [
            'scores' => (object) $this->grader->savedScores($proposal),
            'summary' => [
                'itemScores' => (object) $summary['itemScores'],
                'total' => $summary['total'],
                'maxTotal' => $summary['maxTotal'],
                'leafCount' => $summary['leafCount'],
                'scoredCount' => $summary['scoredCount'],
                'complete' => $summary['complete'],
                'rating' => ['label' => $summary['rating']->label(), 'value' => $summary['rating']->value, 'description' => $summary['rating']->description()],
                'attributionPercent' => $summary['attributionPercent'],
            ],
            'ai' => $this->ai->payload($proposal),
        ];
    }
}
