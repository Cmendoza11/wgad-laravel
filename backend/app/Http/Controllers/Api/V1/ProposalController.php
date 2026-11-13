<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\V1\ProposalResource;
use App\Models\Proposal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Version 1 of the proposals API (/api/v1/proposals), for API clients such as Postman or a mobile app.
 * The React app keeps using its own session-based routes in routes/api.php.
 */
class ProposalController extends APIController
{
    /**
     * Relationships a client may load with ?include=... (the API name => the model relationship).
     */
    private const INCLUDES = ['proponent' => 'sender', 'office' => 'office', 'scorer' => 'scorer'];

    /**
     * GET /api/v1/proposals: the proposals the signed-in user may see, 15 per page (?page=2 for the next page).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        return ProposalResource::collection(
            Proposal::visibleTo($request->user())->with($this->requestedIncludes())->latest('id')->paginate()
        );
    }

    /**
     * GET /api/v1/proposals/{proposal}: one proposal. Route model binding answers 404 for an unknown id, and the
     * policy answers 403 for someone else's proposal (knowing an id is not permission to read it).
     */
    public function show(Proposal $proposal): ProposalResource
    {
        Gate::authorize('view', $proposal);

        return new ProposalResource($proposal->load($this->requestedIncludes()));
    }

    /**
     * Eager load in one extra query per relationship, instead of one query per proposal (the N+1 problem).
     *
     * @return list<string>
     */
    private function requestedIncludes(): array
    {
        return array_values(array_filter(self::INCLUDES, fn (string $name) => $this->include($name), ARRAY_FILTER_USE_KEY));
    }
}
