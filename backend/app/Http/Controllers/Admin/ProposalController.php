<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ProposalStatus;
use App\Http\Controllers\Controller;
use App\Models\Office;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Gad\ProposalGrader;
use App\Services\Gad\ProposalProgress;
use App\Services\Gad\ProposalRescorer;
use App\Services\Gad\ProposalStatistics;
use App\Services\Gad\ScorerAssignment;
use App\Support\Audit;
use App\Support\Csv;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProposalController extends Controller
{
    public function __construct(private ProposalStatistics $statistics) {}

    public function index(Request $request, ProposalGrader $grader, ProposalProgress $progress): JsonResponse
    {
        $filters = $this->filters($request);
        $leafCount = $grader->leafCount();

        $proposals = $this->query($filters)
            ->with(['sender:id,name,email', 'scorer:id,name', 'office:id,name,code', 'latestRevision.scorer:id,name'])
            ->withCount(['scores as scored_items' => fn ($q) => $q->whereNotNull('score')])
            ->orderByRaw('CASE status WHEN ? THEN 0 WHEN ? THEN 1 ELSE 2 END', [ProposalStatus::Pending->value, ProposalStatus::NowGrading->value])
            ->latest('submitted_at')
            ->latest('id')
            ->paginate(15)
            ->withQueryString()
            // The same progress line the proponent sees: where each proposal is in the review.
            ->through(fn (Proposal $p) => $p->setAttribute('progress', $progress->steps($p, (int) $p->scored_items, $leafCount)));

        return response()->json([
            'proposals' => $proposals,
            'filters' => (object) $filters,
            // The current workload helps the GAD office spread new proposals evenly across scorers.
            'scorers' => User::activeScorers()
                ->withCount(['assignedProposals as grading_count' => fn (Builder $q) => $q->where('status', ProposalStatus::NowGrading)])
                ->orderBy('name')
                ->get(['id', 'name']),
            'offices' => Office::query()->orderBy('name')->get(['id', 'name', 'code']),
        ]);
    }

    /**
     * The filtered proposal list as a spreadsheet (CSV), e.g. for the GAD Plan and Budget or the accomplishment report.
     */
    public function export(Request $request): StreamedResponse
    {
        $filters = $this->filters($request);
        $query = $this->query($filters)->with(['sender:id,name,email', 'scorer:id,name', 'office:id,name,code']);

        Audit::log('proposals_exported', 'Exported proposals to CSV'.($filters ? ' ('.http_build_query($filters).')' : ''));

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            // A byte-order mark makes Excel read the file as UTF-8 (ñ, en dashes, ...).
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'ID', 'Title', 'Proponent', 'Proponent email', 'Office', 'Budget (PHP)', 'Status', 'Revision', 'Scorer',
                'Total score', 'Rating', 'GAD attribution (%)', 'GAD budget (PHP)', 'First submitted', 'Latest submission', 'Returned',
            ], ',', '"', '');

            $query->lazyById(200)->each(function (Proposal $p) use ($out) {
                fputcsv($out, array_map(Csv::cell(...), [
                    $p->id,
                    $p->title,
                    $p->sender?->name,
                    $p->sender?->email,
                    $p->office?->name,
                    $p->budget !== null ? number_format($p->budget, 2, '.', '') : null,
                    $p->status->label(),
                    $p->revision,
                    $p->scorer?->name,
                    $p->total_score,
                    $p->rating?->label(),
                    $p->gad_attribution_percent,
                    $p->gad_budget !== null ? number_format($p->gad_budget, 2, '.', '') : null,
                    $p->created_at?->format('Y-m-d H:i'),
                    $p->submitted_at?->format('Y-m-d H:i'),
                    $p->returned_at?->format('Y-m-d H:i'),
                ]), ',', '"', '');
            });

            fclose($out);
        }, 'gad-proposals-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function assign(Request $request, Proposal $proposal, ScorerAssignment $assignment): JsonResponse
    {
        $validated = $request->validate([
            'scorer_id' => ['required', Rule::exists('users', 'id')->where('role', 'scorer')->where('is_active', true)],
        ]);

        if ($proposal->status === ProposalStatus::Finished) {
            throw ValidationException::withMessages(['scorer_id' => 'This proposal has already been returned. Reopen it first.']);
        }

        $scorer = User::findOrFail($validated['scorer_id']);
        $assignment->assign($proposal, $scorer, $request->user());

        return response()->json(['message' => "'{$proposal->title}' assigned to {$scorer->name}."]);
    }

    /**
     * Reopen a returned proposal for re-scoring (its result is kept in the history first, with the reason), or send a
     * proposal being scored back to the unassigned queue.
     */
    public function updateStatus(Request $request, Proposal $proposal, ProposalRescorer $rescorer): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in([ProposalStatus::Pending->value, ProposalStatus::NowGrading->value])],
            'reason' => [Rule::requiredIf($proposal->status === ProposalStatus::Finished && $request->input('status') === ProposalStatus::NowGrading->value), 'nullable', 'string', 'min:5', 'max:1000'],
        ], [
            'reason.required' => 'Give a short reason for re-scoring.',
            'reason.min' => 'Give a short reason for re-scoring (at least 5 characters).',
        ]);

        $status = ProposalStatus::from($validated['status']);

        // Only two moves are allowed here: returned -> scoring again, and scoring -> unassigned. Anything else would
        // leave a returned result next to a status that no longer matches it.
        $allowed = match ($status) {
            ProposalStatus::NowGrading => $proposal->status === ProposalStatus::Finished,
            ProposalStatus::Pending => $proposal->status === ProposalStatus::NowGrading,
        };
        if (! $allowed) {
            throw ValidationException::withMessages(['status' => "A proposal that is {$proposal->status->label()} cannot be set to {$status->label()} here."]);
        }

        if ($status === ProposalStatus::NowGrading) {
            if (! $proposal->assigned_scorer_id) {
                throw ValidationException::withMessages(['status' => 'Assign a scorer before moving this proposal to grading.']);
            }
            $rescorer->reopen($proposal, $request->user(), $validated['reason']);

            return response()->json(['message' => "'{$proposal->title}' is open for re-scoring. The earlier result is kept in its history."]);
        }

        $proposal->update(['status' => $status, 'assigned_scorer_id' => null, 'assigned_at' => null]);
        Audit::log('proposal_status_changed', "Status set to {$status->label()}", $proposal);

        return response()->json(['message' => "'{$proposal->title}' is now {$status->label()}."]);
    }

    public function destroy(Proposal $proposal): JsonResponse
    {
        $proposal->delete();
        Audit::log('proposal_archived', "Proposal '{$proposal->title}' archived", $proposal);

        return response()->json(['message' => "'{$proposal->title}' archived."]);
    }

    /**
     * @return array<string, string>
     */
    private function filters(Request $request): array
    {
        return array_filter($request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(ProposalStatus::class)],
            'office_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]), fn ($value) => $value !== null && $value !== '');
    }

    /**
     * @param  array<string, string>  $filters
     * @return Builder<Proposal>
     */
    private function query(array $filters): Builder
    {
        return $this->statistics->scope(Proposal::query(), $filters)
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q
                ->where('title', 'like', "%{$s}%")
                ->orWhereHas('sender', fn ($q) => $q->where('name', 'like', "%{$s}%")->orWhere('email', 'like', "%{$s}%"))))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s));
    }
}
