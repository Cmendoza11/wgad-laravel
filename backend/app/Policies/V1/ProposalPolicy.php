<?php

namespace App\Policies\V1;

use App\Enums\ProposalStatus;
use App\Enums\Role;
use App\Models\Proposal;
use App\Models\User;
use App\Policies\ProposalPolicy as BaseProposalPolicy;

/**
 * Authorization rules for proposals in API version 1. It extends the web app's policy, so view, score, withdraw and
 * the other workflow rules stay the same, and adds the rules of the REST write operations. Each method answers one
 * question with true (allowed) or false (denied).
 */
class ProposalPolicy extends BaseProposalPolicy
{
    /**
     * May this user submit a proposal owned by $proponent? Proponents only for themselves; administrators for anyone.
     */
    public function store(User $user, User $proponent): bool
    {
        return $user->isAdmin() || ($user->hasRole(Role::Sender) && $user->is($proponent));
    }

    /**
     * May this user change this proposal (PATCH)? Only while it waits for a scorer: its owner, or an administrator.
     */
    public function update(User $user, Proposal $proposal): bool
    {
        return $proposal->status === ProposalStatus::Pending
            && ($user->isAdmin() || $proposal->sender_id === $user->id);
    }

    /**
     * May this user replace this proposal (PUT)? The same rule as a partial update.
     */
    public function replace(User $user, Proposal $proposal): bool
    {
        return $this->update($user, $proposal);
    }

    /**
     * May this user delete this proposal? Administrators archive any; a proponent may withdraw their own while pending.
     */
    public function delete(User $user, Proposal $proposal): bool
    {
        return $user->isAdmin() || $this->withdraw($user, $proposal);
    }
}
