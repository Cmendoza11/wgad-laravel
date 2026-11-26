<?php

namespace App\Http\Controllers;

use App\Models\Proposal;
use App\Services\Gad\ProposalHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * GET /proposals/{proposal}/history: the proposal's history for whoever may open the proposal (its proponent,
 * its scorers, administrators). What each of them sees is decided by ProposalHistory.
 */
class ProposalHistoryController extends Controller
{
    public function __invoke(Request $request, Proposal $proposal, ProposalHistory $history): JsonResponse
    {
        Gate::authorize('view', $proposal);

        return response()->json(['events' => $history->for($proposal, $request->user())]);
    }
}
