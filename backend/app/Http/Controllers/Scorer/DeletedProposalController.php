<?php

namespace App\Http\Controllers\Scorer;

use App\Http\Controllers\Controller;
use App\Models\Proposal;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * A scorer's "Recently deleted": proposals they removed from their lists, kept (soft-deleted, with a copy in the
 * admin's Recycle Bin) so they can be brought back exactly as they were.
 */
class DeletedProposalController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $filters = array_filter($request->validate(['search' => ['nullable', 'string', 'max:100']]), fn ($value) => $value !== null && $value !== '');

        $proposals = Proposal::onlyTrashed()
            ->with(['sender:id,name,email', 'scorer:id,name', 'office:id,name,code'])
            ->when(! $user->isAdmin(), fn ($q) => $q->where('assigned_scorer_id', $user->id))
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where(fn ($q) => $q
                ->where('title', 'like', "%{$search}%")
                ->orWhereHas('sender', fn ($q) => $q->where('name', 'like', "%{$search}%"))))
            ->latest('deleted_at')
            ->latest('id')
            ->paginate(10)
            ->withQueryString();

        return response()->json(['proposals' => $proposals, 'filters' => (object) $filters]);
    }

    public function destroy(Proposal $proposal): JsonResponse
    {
        Gate::authorize('discard', $proposal);

        $proposal->delete();
        Audit::log('proposal_deleted', "Proposal '{$proposal->title}' moved to Recently deleted by its scorer", $proposal);

        return response()->json(['message' => "'{$proposal->title}' was moved to Recently deleted. You can restore it from there."]);
    }

    public function restore(Proposal $proposal): JsonResponse
    {
        Gate::authorize('restoreDiscarded', $proposal);

        $proposal->restore();
        Audit::log('proposal_restored', "Proposal '{$proposal->title}' restored from Recently deleted", $proposal);

        return response()->json(['message' => "'{$proposal->title}' was restored."]);
    }
}
