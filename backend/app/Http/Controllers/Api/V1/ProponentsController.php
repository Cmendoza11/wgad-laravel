<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Filters\V1\UserFilter;
use App\Http\Resources\V1\UserResource;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @group Proponents
 *
 * Read-only view of the proponents behind the proposals you may see.
 *
 * Read-only view of proponents: users who submitted at least one proposal the signed-in user may see.
 * Separate from user management (admins only), so public proponent data and account data stay apart.
 */
class ProponentsController extends APIController
{
    /**
     * List proponents
     *
     * GET /api/v1/proponents, 15 per page, with the filters and sorting from the URL (`?name=*cruz*&sort=name`).
     *
     * @queryParam name string Filter by name. Use `*` as a wildcard. Example: *cruz*
     * @queryParam email string Filter by e-mail. Use `*` as a wildcard. No-example
     * @queryParam id string One or more user ids, comma separated. No-example
     * @queryParam officeId string One or more office ids, comma separated. No-example
     * @queryParam createdAt string A date, or a range as from,to. No-example
     * @queryParam sort string Sort by name, email, createdAt or updatedAt. Prefix with - for descending. Example: name
     * @queryParam page integer The page number (15 per page). Example: 1
     * @queryParam include string Add each proponent's proposals (only those you may see). Example: proposals
     */
    public function index(Request $request, UserFilter $filters): AnonymousResourceCollection
    {
        return UserResource::collection($this->proponents($request->user())->filter($filters)->paginate());
    }

    /**
     * Show a proponent
     *
     * GET /api/v1/proponents/{proponent}. A user outside the visible set is reported as not found.
     *
     * @queryParam include string Add the proponent's proposals (only those you may see). Example: proposals
     */
    public function show(Request $request, int $proponent): UserResource
    {
        return new UserResource($this->proponents($request->user())->findOrFail($proponent));
    }

    /**
     * ?include=proposals adds each proponent's proposals, limited to the ones the viewer may see.
     *
     * @return Builder<User>
     */
    private function proponents(User $viewer): Builder
    {
        return User::proponentsVisibleTo($viewer)
            ->when($this->include('proposals'), fn (Builder $q) => $q->with([
                'submittedProposals' => fn ($proposals) => $proposals->visibleTo($viewer)->latest('id'),
            ]));
    }
}
