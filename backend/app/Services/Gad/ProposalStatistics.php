<?php

namespace App\Services\Gad;

use App\Enums\GadRating;
use App\Enums\ProposalStatus;
use App\Enums\Role;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Figures for the admin dashboard and the printable report, optionally limited to proposals submitted in a period
 * and to one office. Budget figures only count returned (finished) proposals, whose GAD attribution is fixed.
 */
class ProposalStatistics
{
    /**
     * @param  array{from?: ?string, to?: ?string, office_id?: int|string|null}  $filters
     * @return array{kpis: array<string, int|float|null>, ratings: list<array{value: string, label: string, count: int}>, workload: mixed, offices: list<array<string, mixed>>}
     */
    public function summary(array $filters = []): array
    {
        $scoped = fn (): Builder => $this->scope(Proposal::query(), $filters);
        $finished = ProposalStatus::Finished->value;

        $byStatus = $scoped()
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $byRating = $scoped()
            ->whereNotNull('rating')
            ->select('rating', DB::raw('COUNT(*) as total'))
            ->groupBy('rating')
            ->pluck('total', 'rating');

        $budgets = $scoped()
            ->where('status', $finished)
            ->toBase()
            ->selectRaw('COALESCE(SUM(budget), 0) as total_budget, COALESCE(SUM(budget * gad_attribution_percent / 100.0), 0) as gad_budget')
            ->first();

        $averageScore = $scoped()->whereNotNull('total_score')->avg('total_score');

        $turnaroundHours = $scoped()
            ->where('status', $finished)
            ->whereNotNull('submitted_at')
            ->whereNotNull('returned_at')
            ->get(['submitted_at', 'returned_at'])
            ->avg(fn (Proposal $p) => abs($p->submitted_at->diffInHours($p->returned_at)));

        $workload = User::query()
            ->where('role', Role::Scorer)
            ->where('is_active', true)
            ->withCount([
                'assignedProposals as in_progress' => fn (Builder $q) => $this->scope($q->where('status', ProposalStatus::NowGrading), $filters),
                'assignedProposals as finished' => fn (Builder $q) => $this->scope($q->where('status', ProposalStatus::Finished), $filters),
            ])
            ->withAvg(['assignedProposals as average_score' => fn (Builder $q) => $this->scope($q->where('status', ProposalStatus::Finished), $filters)], 'total_score')
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        $offices = $scoped()
            ->leftJoin('offices', 'offices.id', '=', 'proposals.office_id')
            ->toBase()
            // Values go in as bindings (?), never into the SQL text.
            ->selectRaw(
                'proposals.office_id, offices.name as office_name, offices.code as office_code, COUNT(*) as total,
                 SUM(CASE WHEN proposals.status = ? THEN 1 ELSE 0 END) as finished,
                 AVG(CASE WHEN proposals.status = ? THEN proposals.total_score END) as average_score,
                 COALESCE(SUM(CASE WHEN proposals.status = ? THEN proposals.budget END), 0) as total_budget,
                 COALESCE(SUM(CASE WHEN proposals.status = ? THEN proposals.budget * proposals.gad_attribution_percent / 100.0 END), 0) as gad_budget',
                array_fill(0, 4, $finished),
            )
            ->groupBy('proposals.office_id', 'offices.name', 'offices.code')
            ->orderByRaw('offices.name IS NULL, offices.name')
            ->get()
            ->map(fn (object $row) => [
                'office_id' => $row->office_id !== null ? (int) $row->office_id : null,
                'name' => $row->office_name ?? 'No office',
                'code' => $row->office_code,
                'total' => (int) $row->total,
                'finished' => (int) $row->finished,
                'average_score' => $row->average_score !== null ? round((float) $row->average_score, 2) : null,
                'budget' => round((float) $row->total_budget, 2),
                'gad_budget' => round((float) $row->gad_budget, 2),
            ])
            ->values()
            ->all();

        return [
            'kpis' => [
                'users' => User::count(),
                'pendingUsers' => User::where('is_active', false)->count(),
                'proposals' => (int) $byStatus->sum(),
                'pending' => (int) ($byStatus[ProposalStatus::Pending->value] ?? 0),
                'grading' => (int) ($byStatus[ProposalStatus::NowGrading->value] ?? 0),
                'finished' => (int) ($byStatus[$finished] ?? 0),
                'averageScore' => $averageScore !== null ? round((float) $averageScore, 2) : null,
                'totalBudget' => round((float) $budgets->total_budget, 2),
                'gadBudget' => round((float) $budgets->gad_budget, 2),
                'averageTurnaroundDays' => $turnaroundHours !== null ? round($turnaroundHours / 24, 1) : null,
            ],
            'ratings' => collect(GadRating::cases())->map(fn (GadRating $r) => [
                'value' => $r->value,
                'label' => $r->label(),
                'count' => (int) ($byRating[$r->value] ?? 0),
            ])->all(),
            'workload' => $workload,
            'offices' => $offices,
        ];
    }

    /**
     * Limit a proposal query to a submission period (inclusive dates) and an office.
     *
     * @template TQuery of Builder
     *
     * @param  TQuery  $query
     * @param  array{from?: ?string, to?: ?string, office_id?: int|string|null}  $filters
     * @return TQuery
     */
    public function scope(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['from'] ?? null, fn (Builder $q, string $date) => $q->where('proposals.submitted_at', '>=', Carbon::parse($date)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $q, string $date) => $q->where('proposals.submitted_at', '<', Carbon::parse($date)->addDay()->startOfDay()))
            ->when($filters['office_id'] ?? null, fn (Builder $q, int|string $officeId) => $q->where('proposals.office_id', (int) $officeId));
    }
}
