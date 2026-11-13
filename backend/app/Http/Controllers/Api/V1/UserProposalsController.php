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
 * @group User Proposals
 *
 * The proposals of one proponent, as a nested resource. Same rules as /api/v1/proposals.
 *
 * The proposals of one proponent as a nested resource: /api/v1/users/{user}/proposals reads as "the proposals that
 * belong to user {user}". Every ProposalFilter parameter works here, and every write asks the same
 * V1\ProposalPolicy as /api/v1/proposals, so the rules are identical on both URLs.
 */
class UserProposalsController extends APIController
{
    public function __construct(private ProposalController $proposals) {}

    /**
     * List a user's proposals
     *
     * GET /api/v1/users/{user}/proposals: only the ones the signed-in user may see; a proponent outside that set
     * is reported as not found.
     *
     * @queryParam status string Filter by status: pending, now_grading or finished. Use a comma for several. Example: pending,finished
     * @queryParam rating string Filter by GAD rating: invisible, conditional_pass, gender_sensitive or gender_responsive. Example: gender_responsive
     * @queryParam title string Filter by title. Use `*` as a wildcard. Example: *women*
     * @queryParam officeId string One or more office ids, comma separated. Example: 4
     * @queryParam budget string A minimum budget, or a range as from,to. Example: 10000,500000
     * @queryParam submittedAt string A date, or a range as from,to. Example: 2026-01-01,2026-12-31
     * @queryParam createdAt string A date, or a range as from,to. No-example
     * @queryParam updatedAt string A date, or a range as from,to. No-example
     * @queryParam sort string Sort by title, status, budget, revision, totalScore, submittedAt, returnedAt, createdAt or updatedAt. Prefix with - for descending. Example: -submittedAt
     * @queryParam include string Related data to add: proponent, office, scorer. Example: proponent,office
     * @queryParam page integer The page number (15 per page). Example: 1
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
     * Submit a proposal for a user
     *
     * POST /api/v1/users/{user}/proposals: submit a proposal for {user} (StoreProposalRequest takes the proponent
     * from the URL, so a proponent may only post to their own URL).
     */
    public function store(StoreProposalRequest $request, User $user, ProposalSubmission $submission): ProposalResource|JsonResponse
    {
        return $this->proposals->store($request, $submission);
    }

    /**
     * Replace a user's proposal
     *
     * PUT /api/v1/users/{user}/proposals/{proposal}
     */
    public function replace(ReplaceProposalRequest $request, User $user, Proposal $proposal, ProposalSubmission $submission): ProposalResource|JsonResponse
    {
        $this->ensureBelongsTo($proposal, $user);

        return $this->proposals->replace($request, $proposal, $submission);
    }

    /**
     * Update a user's proposal
     *
     * PATCH /api/v1/users/{user}/proposals/{proposal}
     */
    public function update(UpdateProposalRequest $request, User $user, Proposal $proposal, ProposalSubmission $submission): ProposalResource|JsonResponse
    {
        $this->ensureBelongsTo($proposal, $user);

        return $this->proposals->update($request, $proposal, $submission);
    }

    /**
     * Delete a user's proposal
     *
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
