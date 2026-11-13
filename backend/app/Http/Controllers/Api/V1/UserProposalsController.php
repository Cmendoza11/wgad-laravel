<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Filters\V1\ProposalFilter;
use App\Http\Requests\Api\V1\ReplaceProposalRequest;
use App\Http\Requests\Api\V1\StoreProposalRequest;
use App\Http\Requests\Api\V1\UpdateProposalRequest;
use App\Http\Resources\V1\ProposalResource;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Gad\ProposalSubmission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The proposals of one proponent as a nested resource: /api/v1/users/{user}/proposals reads as "the proposals that
 * belong to user {user}". Every ProposalFilter parameter works here, and every write asks the same
 * V1\ProposalPolicy as /api/v1/proposals, so the rules are identical on both URLs.
 */
class UserProposalsController extends APIController
{
    public function __construct(private ProposalController $proposals) {}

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

    /**
     * POST /api/v1/users/{user}/proposals: submit a proposal for {user} (StoreProposalRequest takes the proponent
     * from the URL, so a proponent may only post to their own URL).
     */
    public function store(StoreProposalRequest $request, User $user, ProposalSubmission $submission): ProposalResource|JsonResponse
    {
        return $this->proposals->store($request, $submission);
    }

    /**
     * PUT /api/v1/users/{user}/proposals/{proposal}
     */
    public function replace(ReplaceProposalRequest $request, User $user, Proposal $proposal, ProposalSubmission $submission): ProposalResource|JsonResponse
    {
        $this->ensureBelongsTo($proposal, $user);

        return $this->proposals->replace($request, $proposal, $submission);
    }

    /**
     * PATCH /api/v1/users/{user}/proposals/{proposal}
     */
    public function update(UpdateProposalRequest $request, User $user, Proposal $proposal, ProposalSubmission $submission): ProposalResource|JsonResponse
    {
        $this->ensureBelongsTo($proposal, $user);

        return $this->proposals->update($request, $proposal, $submission);
    }

    /**
     * DELETE /api/v1/users/{user}/proposals/{proposal}
     */
    public function destroy(User $user, Proposal $proposal): JsonResponse
    {
        $this->ensureBelongsTo($proposal, $user);

        return $this->proposals->destroy($proposal);
    }

    /**
     * /users/5/proposals/9 only names proposal 9 when user 5 submitted it; otherwise it does not exist (404).
     */
    private function ensureBelongsTo(Proposal $proposal, User $user): void
    {
        abort_unless($proposal->sender_id === $user->id, 404);
    }
}
