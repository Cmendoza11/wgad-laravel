<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Filters\V1\UserFilter;
use App\Http\Requests\Api\V1\ReplaceUserRequest;
use App\Http\Requests\Api\V1\StoreUserRequest;
use App\Http\Requests\Api\V1\UpdateUserRequest;
use App\Http\Resources\V1\UserResource;
use App\Models\User;
use App\Services\Gad\AccountChanges;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Account management for administrators: list, create, show, replace, update and delete accounts. Separate from
 * the read-only proponents view. Every change goes through AccountChanges, the same rules as the web admin page.
 */
class UserController extends APIController
{
    public function __construct(private AccountChanges $accounts) {}

    /**
     * GET /api/v1/users: every account, with the filters and sorting from the URL (?role=scorer&isActive=0&sort=name).
     */
    public function index(UserFilter $filters): AnonymousResourceCollection|JsonResponse
    {
        if (! $this->isAble('viewAny', User::class)) {
            return $this->notAuthorized('You are not authorized to list accounts.');
        }

        return UserResource::collection(User::filter($filters)->latest('id')->paginate());
    }

    /**
     * POST /api/v1/users: an account created by an administrator is active unless isActive is false.
     */
    public function store(StoreUserRequest $request): UserResource|JsonResponse
    {
        if (! $this->isAble('store', User::class)) {
            return $this->notAuthorized('You are not authorized to create that resource.');
        }

        $user = $this->accounts->apply(new User, $request->mappedAttributes() + ['is_active' => true], $request->user());

        return new UserResource($user);
    }

    /**
     * GET /api/v1/users/{user}: ?include=proposals adds the proposals the account submitted.
     */
    public function show(Request $request, User $user): UserResource|JsonResponse
    {
        if (! $this->isAble('view', $user)) {
            return $this->notAuthorized('You are not authorized to view that resource.');
        }

        if ($this->include('proposals')) {
            $user->load(['submittedProposals' => fn ($q) => $q->visibleTo($request->user())->latest('id')]);
        }

        return new UserResource($user);
    }

    /**
     * PATCH /api/v1/users/{user}: only the fields that were sent change.
     */
    public function update(UpdateUserRequest $request, User $user): UserResource|JsonResponse
    {
        if (! $this->isAble('update', $user)) {
            return $this->notAuthorized('You are not authorized to update that resource.');
        }

        return new UserResource($this->accounts->apply($user, $request->mappedAttributes(), $request->user()));
    }

    /**
     * PUT /api/v1/users/{user}: replaces the whole account; every field is required.
     */
    public function replace(ReplaceUserRequest $request, User $user): UserResource|JsonResponse
    {
        if (! $this->isAble('replace', $user)) {
            return $this->notAuthorized('You are not authorized to replace that resource.');
        }

        return new UserResource($this->accounts->apply($user, $request->mappedAttributes(), $request->user()));
    }

    /**
     * DELETE /api/v1/users/{user}: only an account with no proposals behind it (for example a rejected
     * registration). Deleting a proponent would delete their proposals, so those accounts are deactivated instead.
     */
    public function destroy(User $user): JsonResponse
    {
        if (! $this->isAble('delete', $user)) {
            return $this->notAuthorized('You are not authorized to delete that resource.');
        }

        $hasHistory = $user->submittedProposals()->withTrashed()->exists() || $user->assignedProposals()->withTrashed()->exists();
        if ($hasHistory) {
            return $this->error('This account has proposals on record. Deactivate it (isActive: false) instead of deleting it.', 409);
        }

        $user->delete();
        Audit::log('user_deleted', "User {$user->email} deleted through the API");

        return $this->ok('User successfully deleted');
    }
}
