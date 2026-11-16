<?php

namespace App\Http\Controllers\Scorer;

use App\Enums\ProposalStage;
use App\Enums\ProposalStatus;
use App\Http\Controllers\Controller;
use App\Models\Office;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Gad\ProposalDistribution;
use App\Services\Gad\ProposalGrader;
use App\Services\Gad\ScorerAssignment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The scorer's "Proposals": everything sent to them, newest activity first, with the stage of each
 * (pending, accepted, now scoring, scored, finished, rejected). New proposals wait here to be accepted
 * (they then move to "To score") or rejected with a reason for the proponent.
 */
class ProposalInboxController extends Controller
{
    public function __construct(private ProposalGrader $grader) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $filters = $this->filters($request, [
            'stage' => ['nullable', Rule::enum(ProposalStage::class)],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:50'],
        ]);
        $leafCount = $this->grader->leafCount();

        $proposals = $this->listQuery($user, $filters, $leafCount)
            ->when($filters['stage'] ?? null, fn ($q, $stage) => $this->whereStage($q, ProposalStage::from($stage), $leafCount))
            ->paginate((int) ($filters['per_page'] ?? 15))
            ->withQueryString();
        $this->decorate($proposals, $user, $leafCount);

        return response()->json([
            'proposals' => $proposals,
            'filters' => (object) $filters,
            ...$this->meta($user, $leafCount),
        ]);
    }

    /**
     * The whole "Proposals" page in one request: a small page of every stage, the counts and the lookups.
     * Query: search, office_id, sort, per_page (per stage) and pages[stage]=n.
     */
    public function board(Request $request): JsonResponse
    {
        $user = $request->user();
        $filters = $this->filters($request, [
            'per_page' => ['nullable', 'integer', 'min:5', 'max:50'],
            'pages' => ['nullable', 'array'],
            'pages.*' => ['integer', 'min:1'],
        ]);
        $leafCount = $this->grader->leafCount();
        $pages = $filters['pages'] ?? [];

        $groups = [];
        foreach (ProposalStage::cases() as $stage) {
            $page = $this->listQuery($user, $filters, $leafCount)
                ->tap(fn ($q) => $this->whereStage($q, $stage, $leafCount))
                ->paginate((int) ($filters['per_page'] ?? 5), ['*'], 'page', (int) ($pages[$stage->value] ?? 1));
            $this->decorate($page, $user, $leafCount);
            $groups[$stage->value] = $page;
        }

        return response()->json([
            'groups' => $groups,
            'filters' => (object) Arr::except($filters, 'pages'),
            ...$this->meta($user, $leafCount),
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra  rules for the endpoint's own parameters
     * @return array<string, mixed>
     */
    private function filters(Request $request, array $extra): array
    {
        return array_filter($request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'office_id' => ['nullable', 'integer'],
            'sort' => ['nullable', Rule::in(['recent', 'oldest', 'title'])],
            ...$extra,
        ]), fn ($value) => $value !== null && $value !== '' && $value !== []);
    }

    /**
     * Proposals sent to the user (or passed on by them), filtered and sorted, with what the list shows.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Proposal>
     */
    private function listQuery(User $user, array $filters, int $leafCount): Builder
    {
        return Proposal::query()
            ->with(['sender:id,name,email', 'scorer:id,name', 'office:id,name,code', 'helper:id,name'])
            ->withCount(['scores as scored_items' => fn ($q) => $q->whereNotNull('score')])
            ->tap(fn (Builder $q) => $this->mine($q, $user))
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where(fn ($q) => $q
                ->where('title', 'like', "%{$search}%")
                ->orWhereHas('sender', fn ($q) => $q->where('name', 'like', "%{$search}%"))))
            ->when($filters['office_id'] ?? null, fn ($q, $office) => $q->where('office_id', $office))
            ->when(($filters['sort'] ?? 'recent') === 'recent', fn ($q) => $q->latest('updated_at'))
            ->when(($filters['sort'] ?? null) === 'oldest', fn ($q) => $q->oldest('submitted_at'))
            ->when(($filters['sort'] ?? null) === 'title', fn ($q) => $q->orderBy('title'))
            ->orderByDesc('id');
    }

    /**
     * @param  Builder<Proposal>  $query
     */
    private function mine(Builder $query, User $user): void
    {
        $query->when(! $user->isAdmin(), fn ($q) => $q->where(fn ($q) => $q->where('assigned_scorer_id', $user->id)->orWhere('delegated_by', $user->id)))
            ->when($user->isAdmin(), fn ($q) => $q->whereNotNull('assigned_scorer_id'));
    }

    /**
     * @param  LengthAwarePaginator<int, Proposal>  $page
     */
    private function decorate(LengthAwarePaginator $page, User $user, int $leafCount): void
    {
        $page->getCollection()->each(function (Proposal $p) use ($leafCount, $user) {
            $p->setAttribute('stage', ProposalStage::of($p, (int) $p->scored_items, $leafCount)->value);
            // Passed to a helper by this (main) scorer: shown with the helper's name.
            $p->setAttribute('with_helper', $p->delegated_by === $user->id && $p->assigned_scorer_id !== $user->id);
            $p->setAttribute('can_transfer', $user->can('transfer', $p));
            $p->setAttribute('rejection_text', $p->status === ProposalStatus::Rejected
                ? ScorerAssignment::reasonText($p->rejection_reason, $p->rejection_note)
                : null);
        });
    }

    /**
     * Counts per stage and the lookups the page needs (offices, scorers to pass work to, rejection reasons).
     *
     * @return array<string, mixed>
     */
    private function meta(User $user, int $leafCount): array
    {
        $canDistribute = $user->isAdmin() || (bool) ScorerAssignment::mainScorer()?->is($user);

        return [
            'counts' => $this->counts(fn (Builder $q) => $this->mine($q, $user), $leafCount),
            'leafCount' => $leafCount,
            'offices' => Office::query()->orderBy('name')->get(['id', 'name', 'code']),
            // The main scorer (and admins) share proposals out to the other active scorers.
            'canDistribute' => $canDistribute,
            'scorers' => $canDistribute
                ? User::activeScorers()
                    ->withCount(['assignedProposals as open_count' => fn ($q) => $q->whereIn('status', [ProposalStatus::Pending, ProposalStatus::NowGrading])])
                    ->orderBy('name')
                    ->get(['id', 'name'])
                : [],
            'mainScorerId' => ScorerAssignment::mainScorer()?->id,
            'reasons' => collect(ScorerAssignment::REJECTION_REASONS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
        ];
    }

    public function accept(Proposal $proposal, Request $request, ScorerAssignment $assignment): JsonResponse
    {
        Gate::authorize('respond', $proposal);

        $assignment->accept($proposal, $request->user());

        return response()->json(['message' => "'{$proposal->title}' was accepted and moved to To score."]);
    }

    public function reject(Proposal $proposal, Request $request, ScorerAssignment $assignment): JsonResponse
    {
        Gate::authorize('respond', $proposal);

        $validated = $request->validate([
            'reason' => ['required', Rule::in(array_keys(ScorerAssignment::REJECTION_REASONS))],
            'note' => ['nullable', 'string', 'max:1000', 'required_if:reason,other'],
        ], ['note.required_if' => 'Explain the problem in the note when the reason is "Other".']);

        $assignment->reject($proposal, $request->user(), $validated['reason'], $validated['note'] ?? null);

        return response()->json(['message' => "'{$proposal->title}' was rejected. The proponent has been notified."]);
    }

    /**
     * Pass one or more proposals to another scorer (the main scorer shares out the work; passing them to themselves
     * takes them back).
     */
    public function transfer(Request $request, ProposalDistribution $distribution): JsonResponse
    {
        $validated = $request->validate([
            'proposal_ids' => ['required', 'array', 'min:1', 'max:100'],
            'proposal_ids.*' => ['integer', 'distinct'],
            'scorer_id' => ['required', Rule::exists('users', 'id')->where('role', 'scorer')->where('is_active', true)->whereNull('deleted_at')],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['scorer_id.exists' => 'Pick an active GAD scorer.']);

        $proposals = Proposal::query()->whereKey($validated['proposal_ids'])->get();
        if ($proposals->count() !== count($validated['proposal_ids'])) {
            abort(404);
        }
        foreach ($proposals as $proposal) {
            Gate::authorize('transfer', $proposal);
        }

        $target = User::findOrFail($validated['scorer_id']);
        $moving = $proposals->reject(fn (Proposal $p) => $p->assigned_scorer_id === $target->id)->values();
        if ($moving->isEmpty()) {
            throw ValidationException::withMessages(['scorer_id' => "{$target->name} already has the selected proposal(s)."]);
        }

        $distribution->transfer($moving, $target, $request->user(), $validated['note'] ?? null);

        return response()->json([
            'message' => $moving->count() === 1
                ? "'{$moving->first()->title}' was passed to {$target->name}."
                : "{$moving->count()} proposals were passed to {$target->name}.",
        ]);
    }

    /**
     * @param  Builder<Proposal>  $query
     */
    private function whereStage(Builder $query, ProposalStage $stage, int $leafCount): void
    {
        $scored = fn ($q) => $q->whereNotNull('score');

        match ($stage) {
            ProposalStage::Pending => $query->where('status', ProposalStatus::Pending),
            ProposalStage::Finished => $query->where('status', ProposalStatus::Finished),
            ProposalStage::Rejected => $query->where('status', ProposalStatus::Rejected),
            ProposalStage::Accepted => $query->where('status', ProposalStatus::NowGrading)->whereDoesntHave('scores', $scored),
            ProposalStage::NowScoring => $query->where('status', ProposalStatus::NowGrading)->whereHas('scores', $scored)->whereHas('scores', $scored, '<', $leafCount),
            ProposalStage::Scored => $query->where('status', ProposalStatus::NowGrading)->whereHas('scores', $scored, '>=', $leafCount),
        };
    }

    /**
     * How many proposals are in each stage, for the tabs.
     *
     * @return array<string, int>
     */
    private function counts(callable $mine, int $leafCount): array
    {
        $counts = array_fill_keys(array_column(ProposalStage::cases(), 'value'), 0);

        $byStatus = Proposal::query()->tap($mine)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $counts['pending'] = (int) ($byStatus[ProposalStatus::Pending->value] ?? 0);
        $counts['finished'] = (int) ($byStatus[ProposalStatus::Finished->value] ?? 0);
        $counts['rejected'] = (int) ($byStatus[ProposalStatus::Rejected->value] ?? 0);

        // Accepted / now scoring / scored: count the scored criteria per proposal in the database, then bucket.
        $perProposal = DB::table('proposal_scores')
            ->selectRaw('proposal_id, count(*) as scored')
            ->whereNotNull('score')
            ->groupBy('proposal_id');
        $grading = Proposal::query()->tap($mine)->where('status', ProposalStatus::NowGrading)
            ->leftJoinSub($perProposal, 'ps', 'ps.proposal_id', '=', 'proposals.id')
            ->selectRaw('sum(case when coalesce(ps.scored, 0) = 0 then 1 else 0 end) as accepted')
            ->selectRaw('sum(case when coalesce(ps.scored, 0) > 0 and ps.scored < ? then 1 else 0 end) as now_scoring', [$leafCount])
            ->selectRaw('sum(case when ps.scored >= ? then 1 else 0 end) as scored', [$leafCount])
            ->toBase()
            ->first();
        $counts['accepted'] = (int) ($grading->accepted ?? 0);
        $counts['now_scoring'] = (int) ($grading->now_scoring ?? 0);
        $counts['scored'] = (int) ($grading->scored ?? 0);

        $counts['all'] = array_sum($counts);

        return $counts;
    }
}
