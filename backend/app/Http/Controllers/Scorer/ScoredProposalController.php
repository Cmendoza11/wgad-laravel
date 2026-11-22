<?php

namespace App\Http\Controllers\Scorer;

use App\Enums\GadRating;
use App\Enums\ProposalStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Office;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * "Scored proposals": every evaluation the scorer returned, the current round of a proposal and its earlier
 * revisions alike, as one list that is filtered, sorted and paginated in the database.
 */
class ScoredProposalController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $filters = array_filter($request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'office_id' => ['nullable', 'integer'],
            'rating' => ['nullable', Rule::enum(GadRating::class)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]), fn ($value) => $value !== null && $value !== '');

        $all = DB::query()->fromSub($this->evaluations($user), 'h');

        $filtered = (clone $all)
            ->when($filters['search'] ?? null, fn (Builder $q, string $search) => $q->where(fn (Builder $q) => $q
                ->where('title', 'like', "%{$search}%")
                ->orWhereIn('sender_id', User::withTrashed()->where('name', 'like', "%{$search}%")->select('id'))))
            ->when($filters['office_id'] ?? null, fn (Builder $q, $office) => $q->where('office_id', $office))
            ->when($filters['rating'] ?? null, fn (Builder $q, $rating) => $q->where('rating', $rating))
            ->when($filters['from'] ?? null, fn (Builder $q, $from) => $q->where('returned_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $q, $to) => $q->where('returned_at', '<=', Carbon::parse($to)->endOfDay()));

        $page = $filtered
            ->orderByDesc('returned_at')
            ->orderByDesc('record_id')
            ->paginate(15)
            ->withQueryString();

        $rows = collect($page->items());
        $people = User::withTrashed()->whereIn('id', $rows->pluck('sender_id')->merge($rows->pluck('scorer_id'))->filter()->unique())->pluck('name', 'id');
        $offices = Office::query()->whereIn('id', $rows->pluck('office_id')->filter()->unique())->get(['id', 'name', 'code'])->keyBy('id');

        $page->through(function (object $row) use ($people, $offices, $user) {
            $rating = $row->rating !== null ? GadRating::tryFrom($row->rating) : null;
            $total = $row->total_score !== null ? (float) $row->total_score : null;

            return [
                'kind' => $row->kind,
                'id' => (int) $row->record_id,
                'proposal_id' => (int) $row->proposal_id,
                'title' => $row->title,
                'revision' => (int) $row->revision,
                'proponent' => $people[$row->sender_id] ?? null,
                'office' => $offices->get($row->office_id),
                'scorer' => $people[$row->scorer_id] ?? null,
                'total_score' => $total,
                'rating' => $rating?->value,
                'gad_remark' => $rating && $total !== null ? $rating->remark($total) : null,
                'returned_at' => $row->returned_at ? Carbon::parse($row->returned_at)->toIso8601String() : null,
                'has_graded_excel' => (bool) $row->has_graded_excel,
                'has_reviewed_document' => (bool) $row->has_reviewed_document,
                'rescore_reason' => $row->rescore_reason,
                // Only the latest evaluation of a proposal can be reopened, by the scorer who returned it.
                'can_rescore' => $row->kind === 'current' && (int) $row->scorer_id === $user->id && $user->role === Role::Scorer,
            ];
        });

        return response()->json([
            'records' => $page,
            'filters' => (object) $filters,
            'stats' => [
                'count' => (clone $all)->count(),
                'average' => ($average = (clone $all)->avg('total_score')) !== null ? round((float) $average, 2) : null,
            ],
            'offices' => Office::query()->orderBy('name')->get(['id', 'name', 'code']),
        ]);
    }

    /**
     * Returned rounds the user scored (admins: all of them): proposals finished now, plus earlier revisions.
     */
    private function evaluations(User $user): Builder
    {
        $current = DB::table('proposals')
            ->whereNull('deleted_at')
            ->where('status', ProposalStatus::Finished->value)
            ->when(! $user->isAdmin(), fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('assigned_scorer_id', $user->id)->orWhere('helper_scorer_id', $user->id)))
            ->selectRaw("'current' as kind, id as record_id, id as proposal_id, title, revision, total_score, rating, returned_at, office_id, sender_id, assigned_scorer_id as scorer_id, (case when graded_excel_path is null then 0 else 1 end) as has_graded_excel, (case when reviewed_docx_path is null then 0 else 1 end) as has_reviewed_document, null as rescore_reason");

        $earlier = DB::table('proposal_revisions as r')
            ->join('proposals as p', 'p.id', '=', 'r.proposal_id')
            ->whereNull('p.deleted_at')
            ->whereNotNull('r.returned_at')
            // A round the scorer rejected was never scored.
            ->whereNotNull('r.total_score')
            ->when(! $user->isAdmin(), fn (Builder $q) => $q->where('r.scorer_id', $user->id))
            // "rescore" rows: the evaluation as it was before the scorer reopened it to score again.
            ->selectRaw("(case when r.kind = 'rescore' then 'rescore' else 'revision' end) as kind, r.id as record_id, r.proposal_id, r.title, r.revision, r.total_score, r.rating, r.returned_at, p.office_id, p.sender_id, r.scorer_id, (case when r.graded_excel_path is null then 0 else 1 end) as has_graded_excel, (case when r.reviewed_docx_path is null then 0 else 1 end) as has_reviewed_document, r.reason as rescore_reason");

        return $current->unionAll($earlier);
    }
}
