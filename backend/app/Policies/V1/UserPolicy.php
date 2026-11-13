<?php

namespace App\Policies\V1;

use App\Models\User;
use App\Permissions\V1\Abilities;

/**
 * Authorization rules for managing accounts through the API: only tokens holding the user:* abilities
 * (administrators) pass. $user is the signed-in user asking; $model is the account being managed.
 */
class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->tokenCan(Abilities::ViewUsers);
    }

    public function view(User $user, User $model): bool
    {
        return $user->tokenCan(Abilities::ViewUsers);
    }

    public function store(User $user): bool
    {
        return $user->tokenCan(Abilities::CreateUser);
    }

    public function update(User $user, User $model): bool
    {
        return $user->tokenCan(Abilities::UpdateUser);
    }

    public function replace(User $user, User $model): bool
    {
        return $user->tokenCan(Abilities::ReplaceUser);
    }

    /**
     * Never your own account: an administrator cannot lock themselves out.
     */
    public function delete(User $user, User $model): bool
    {
        return $user->tokenCan(Abilities::DeleteUser) && $user->isNot($model);
    }
}
