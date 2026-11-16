<?php

namespace App\Http\Controllers\Scorer;

use App\Enums\ProposalStage;
use App\Enums\ProposalStatus;
use App\Http\Controllers\Controller;
use App\Models\Proposal;
use App\Services\Gad\ProposalGrader;
use App\Services\Gad\ScorerAssignment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The main scorer's "Team review": proposals other scorers scored and submitted back (to validate and return),
 * and the proposals still with helpers, with their progress.
 */
class TeamReviewController extends Controller
{
    public function index(Request $request, ProposalGrader $grader): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isAdmin() || ScorerAssignment::mainScorer()?->is($user), 403, 'Only the main scorer manages the team.');

        $leafCount = $grader->leafCount();
        $relations = ['sender:id,name,email', 'office:id,name,code', 'scorer:id,name', 'helper:id,name'];
        $scored = ['scores as scored_items' => fn ($q) => $q->whereNotNull('score')];

        $toReview = Proposal::query()
            ->with($relations)
            ->withCount($scored)
            ->where('status', ProposalStatus::NowGrading)
            ->whereNotNull('helper_submitted_at')
            ->whereNull('delegated_by')
            ->when(! $user->isAdmin(), fn ($q) => $q->where('assigned_scorer_id', $user->id))
            ->latest('helper_submitted_at')
            ->paginate(10, ['*'], 'review_page')
            ->withQueryString();

        $withHelpers = Proposal::query()
            ->with($relations)
            ->withCount($scored)
            ->whereIn('status', [ProposalStatus::Pending, ProposalStatus::NowGrading])
            ->when($user->isAdmin(), fn ($q) => $q->whereNotNull('delegated_by'), fn ($q) => $q->where('delegated_by', $user->id))
            ->latest('assigned_at')
            ->paginate(10, ['*'], 'helpers_page')
            ->withQueryString();

        foreach ([$toReview, $withHelpers] as $page) {
            $page->getCollection()->each(fn (Proposal $p) => $p->setAttribute('stage', ProposalStage::of($p, (int) $p->scored_items, $leafCount)->value));
        }

        return response()->json([
            'toReview' => $toReview,
            'withHelpers' => $withHelpers,
            'leafCount' => $leafCount,
        ]);
    }
}
