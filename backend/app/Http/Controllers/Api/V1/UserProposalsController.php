<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Filters\V1\ProposalFilter;
use App\Http\Resources\V1\ProposalResource;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The proposals of one proponent as a nested resource: /api/v1/users/{user}/proposals reads as "the proposals that
 * belong to user {user}". Every ProposalFilter parameter works here too.
 */
class UserProposalsController extends APIController
{
    /**
     * GET /api/v1/users/{user}/proposals: only the ones the signed-in user may see; a proponent outside that set
     * is reported as not found.
     */
    public function index(Request $request, int $user, ProposalFilter $filters): AnonymousResourceCollection
    {
        $viewer = $request->user();
        $proponent = User::proponentsVisibleTo($viewer)->findOrFail($user);

        return ProposalResource::collection(
            Proposal::where('sender_id', $proponent->id)->visibleTo($viewer)->filter($filters)->latest('id')->paginate()
        );
    }
}
