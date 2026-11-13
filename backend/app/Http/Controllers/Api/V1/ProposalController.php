<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Filters\V1\ProposalFilter;
use App\Http\Requests\Api\V1\ReplaceProposalRequest;
use App\Http\Requests\Api\V1\StoreProposalRequest;
use App\Http\Requests\Api\V1\UpdateProposalRequest;
use App\Http\Resources\V1\ProposalResource;
use App\Models\Proposal;
use App\Services\Gad\ProposalSubmission;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/**
 * Version 1 of the proposals API (/api/v1/proposals), for API clients such as Postman or a mobile app.
 * The React app keeps using its own session-based routes in routes/api.php.
 */
class ProposalController extends APIController
{
    /**
     * GET /api/v1/proposals: the proposals the signed-in user may see, 15 per page (?page=2 for the next page),
     * narrowed by the filters in the URL (?status=finished&title=*women*&include=proponent ...).
     */
    public function index(Request $request, ProposalFilter $filters): AnonymousResourceCollection
    {
        return ProposalResource::collection(
            Proposal::visibleTo($request->user())->filter($filters)->latest('id')->paginate()
        );
    }

    /**
     * GET /api/v1/proposals/{proposal}: one proposal. Route model binding answers 404 for an unknown id, and the
     * policy answers 403 for someone else's proposal (knowing an id is not permission to read it).
     */
    public function show(Proposal $proposal): ProposalResource
    {
        Gate::authorize('view', $proposal);

        $includes = array_filter(ProposalFilter::INCLUDES, fn (string $name) => $this->include($name), ARRAY_FILTER_USE_KEY);

        return new ProposalResource($proposal->load(array_values($includes)));
    }

    /**
     * POST /api/v1/proposals: validated by StoreProposalRequest, then submitted like a web submission (stored on the
     * private disk, audited, administrators notified). Answers 201 Created with the new proposal.
     */
    public function store(StoreProposalRequest $request, ProposalSubmission $submission): ProposalResource|JsonResponse
    {
        $proponent = $request->proponent();
        if (! $this->isAble('store', [Proposal::class, $proponent])) {
            return $this->notAuthorized('You are not authorized to create that resource.');
        }

        $proposal = $submission->submit($proponent, $request->mappedAttributes(), $request->file('file'), $request->user());

        return new ProposalResource($proposal);
    }

    /**
     * PUT /api/v1/proposals/{proposal}: replaces the whole proposal, document included (ReplaceProposalRequest).
     * The replaced document is removed from storage; it was never graded.
     */
    public function replace(ReplaceProposalRequest $request, Proposal $proposal, ProposalSubmission $submission): ProposalResource|JsonResponse
    {
        if (! $this->isAble('replace', $proposal)) {
            return $this->notAuthorized('You are not authorized to replace that resource.');
        }

        $previousFile = $proposal->file_path;

        $proposal->update([...$request->mappedAttributes(), ...$submission->storeDocument($request->file('file'))]);
        Storage::disk('local')->delete($previousFile);
        Audit::log('proposal_replaced', "Proposal '{$proposal->title}' replaced through the API", $proposal);

        return new ProposalResource($proposal);
    }

    /**
     * PATCH /api/v1/proposals/{proposal}: changes only the fields that were sent (UpdateProposalRequest).
     */
    public function update(UpdateProposalRequest $request, Proposal $proposal, ProposalSubmission $submission): ProposalResource|JsonResponse
    {
        if (! $this->isAble('update', $proposal)) {
            return $this->notAuthorized('You are not authorized to update that resource.');
        }

        $previousFile = $proposal->file_path;
        $changes = $request->mappedAttributes();
        if ($request->hasFile('file')) {
            $changes += $submission->storeDocument($request->file('file'));
        }

        $proposal->update($changes);
        if ($proposal->wasChanged('file_path')) {
            Storage::disk('local')->delete($previousFile);
        }
        Audit::log('proposal_updated', "Proposal '{$proposal->title}' updated through the API (".implode(', ', array_keys($changes)).')', $proposal);

        return new ProposalResource($proposal);
    }

    /**
     * DELETE /api/v1/proposals/{proposal}: an administrator archives any proposal; a proponent may withdraw their own
     * until a scorer is assigned. It is a soft delete, so the audit trail keeps its link. A second DELETE finds
     * nothing and answers 404 (DELETE is idempotent).
     */
    public function destroy(Proposal $proposal): JsonResponse
    {
        if (! $this->isAble('delete', $proposal)) {
            return $this->notAuthorized('You are not authorized to delete that resource.');
        }

        $proposal->delete();
        Audit::log('proposal_archived', "Proposal '{$proposal->title}' deleted through the API", $proposal);

        return $this->ok('Proposal successfully deleted');
    }
}
