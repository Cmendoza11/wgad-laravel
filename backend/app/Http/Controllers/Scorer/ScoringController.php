<?php

namespace App\Http\Controllers\Scorer;

use App\Enums\ProposalStatus;
use App\Http\Controllers\Controller;
use App\Models\Office;
use App\Models\Proposal;
use App\Models\Question;
use App\Services\Gad\Ai\AiScoringService;
use App\Services\Gad\ProposalDistribution;
use App\Services\Gad\ProposalGrader;
use App\Services\Gad\ProposalRescorer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ScoringController extends Controller
{
    public function __construct(
        private ProposalGrader $grader,
        private AiScoringService $ai,
        private ProposalRescorer $rescorer,
    ) {}

    /**
     * "To score": the proposals in grading assigned to the current scorer (admins see all of them), a page at a time.
     * Filters: search (title or proponent), office_id, progress (not_started, in_progress, ready) and sort.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $filters = array_filter($request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'office_id' => ['nullable', 'integer'],
            'progress' => ['nullable', Rule::in(['not_started', 'in_progress', 'ready'])],
            'sort' => ['nullable', Rule::in(['newest', 'oldest', 'title'])],
        ]), fn ($value) => $value !== null && $value !== '');

        $leafCount = $this->grader->leafCount();
        $scored = fn ($q) => $q->whereNotNull('score');

        $proposals = Proposal::query()
            ->with(['sender:id,name,email', 'scorer:id,name', 'office:id,name,code'])
            ->withCount(['scores as scored_items' => $scored])
            ->when(! $user->isAdmin(), fn ($q) => $q->where('assigned_scorer_id', $user->id))
            ->where('status', ProposalStatus::NowGrading)
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where(fn ($q) => $q
                ->where('title', 'like', "%{$search}%")
                ->orWhereHas('sender', fn ($q) => $q->where('name', 'like', "%{$search}%"))))
            ->when($filters['office_id'] ?? null, fn ($q, $office) => $q->where('office_id', $office))
            ->when(($filters['progress'] ?? null) === 'not_started', fn ($q) => $q->whereDoesntHave('scores', $scored))
            ->when(($filters['progress'] ?? null) === 'in_progress', fn ($q) => $q->whereHas('scores', $scored)->whereHas('scores', $scored, '<', $leafCount))
            ->when(($filters['progress'] ?? null) === 'ready', fn ($q) => $q->whereHas('scores', $scored, '>=', $leafCount))
            ->when(($filters['sort'] ?? 'newest') === 'newest', fn ($q) => $q->latest('assigned_at'))
            ->when(($filters['sort'] ?? null) === 'oldest', fn ($q) => $q->oldest('assigned_at'))
            ->when(($filters['sort'] ?? null) === 'title', fn ($q) => $q->orderBy('title'))
            ->orderBy('id')
            ->paginate(9)
            ->withQueryString();

        return response()->json([
            'proposals' => $proposals,
            'filters' => (object) $filters,
            'leafCount' => $leafCount,
            'offices' => Office::query()->orderBy('name')->get(['id', 'name', 'code']),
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
            'canReturn' => Gate::allows('returnToProponent', $proposal),
            'canSubmitToMain' => Gate::allows('submitToMain', $proposal),
            'canRescore' => Gate::allows('rescore', $proposal),
            // While a re-score is in progress: the evaluation it replaces, for comparison.
            'rescore' => $this->rescorer->inProgress($proposal)?->only(['total_score', 'rating', 'gad_attribution_percent', 'scoring_notes', 'reason', 'reopened_at', 'returned_at', 'id']),
            'delegation' => [
                'main_scorer' => $proposal->delegator?->only(['id', 'name']),
                'helper' => $proposal->helper?->only(['id', 'name']),
                'helper_submitted_at' => $proposal->helper_submitted_at?->toIso8601String(),
            ],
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
        Gate::authorize('returnToProponent', $proposal);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $this->grader->finalize($proposal, $validated['notes'] ?? null, $request->user(), $this->ai->recommendations($proposal));

        return response()->json(['message' => "'{$proposal->title}' was scored and returned to the proponent."]);
    }

    /**
     * Reopen a returned proposal to score it again. The evaluation as returned is kept in its history first.
     */
    public function rescore(Request $request, Proposal $proposal): JsonResponse
    {
        Gate::authorize('rescore', $proposal);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ], ['reason.min' => 'Give a short reason for re-scoring (at least 5 characters).']);

        $this->rescorer->reopen($proposal, $request->user(), trim($validated['reason']));

        return response()->json(['message' => "'{$proposal->title}' is open for re-scoring. The earlier result is kept in its history."]);
    }

    /**
     * A helper scorer is done: the proposal goes back to the main scorer, who reviews the scores and returns it.
     */
    public function submitToMain(Request $request, Proposal $proposal, ProposalDistribution $distribution): JsonResponse
    {
        Gate::authorize('submitToMain', $proposal);

        $distribution->submitToMain($proposal, $request->user());

        return response()->json(['message' => "'{$proposal->title}' was submitted to the main scorer for review."]);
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
                'remark' => $summary['rating']->remark($summary['total']),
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
                'remark' => $summary['rating']->remark($summary['total']),
            ],
            'ai' => $this->ai->payload($proposal),
        ];
    }
}
