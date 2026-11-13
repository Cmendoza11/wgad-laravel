<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Filters\V1\UserFilter;
use App\Http\Resources\V1\UserResource;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Read-only view of proponents: users who submitted at least one proposal the signed-in user may see.
 * Separate from user management (admins only), so public proponent data and account data stay apart.
 */
class ProponentsController extends APIController
{
    /**
     * GET /api/v1/proponents, 15 per page, with the filters and sorting from the URL (?name=*cruz*&sort=name).
     */
    public function index(Request $request, UserFilter $filters): AnonymousResourceCollection
    {
        return UserResource::collection($this->proponents($request->user())->filter($filters)->paginate());
    }

    /**
     * GET /api/v1/proponents/{proponent}. A user outside the visible set is reported as not found.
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
