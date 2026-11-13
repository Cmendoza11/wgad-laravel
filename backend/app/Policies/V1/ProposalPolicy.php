<?php

namespace App\Policies\V1;

use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Models\User;
use App\Permissions\V1\Abilities;
use App\Policies\ProposalPolicy as BaseProposalPolicy;

/**
 * Authorization rules for proposals in API version 1. It extends the web app's policy, so view, score, withdraw and
 * the other workflow rules stay the same, and adds the rules of the REST write operations. They read the abilities
 * stored in the user's JWT (Abilities): a broad ability acts on any proposal, an "own" ability on the user's own.
 */
class ProposalPolicy extends BaseProposalPolicy
{
    /**
     * May this user submit a proposal owned by $proponent?
     */
    public function store(User $user, User $proponent): bool
    {
        if ($user->tokenCan(Abilities::CreateProposal)) {
            return true;
        }

        return $user->tokenCan(Abilities::CreateOwnProposal) && $user->is($proponent);
    }

    /**
     * May this user change this proposal (PATCH)? Only while it waits for a scorer.
     */
    public function update(User $user, Proposal $proposal): bool
    {
        return $this->isPending($proposal) && $this->can($user, $proposal, Abilities::UpdateProposal, Abilities::UpdateOwnProposal);
    }

    /**
     * May this user replace this proposal (PUT)? Only while it waits for a scorer.
     */
    public function replace(User $user, Proposal $proposal): bool
    {
        return $this->isPending($proposal) && $this->can($user, $proposal, Abilities::ReplaceProposal, Abilities::ReplaceOwnProposal);
    }

    /**
     * May this user delete this proposal? The broad ability archives any; a proponent withdraws their own while pending.
     */
    public function delete(User $user, Proposal $proposal): bool
    {
        if ($user->tokenCan(Abilities::DeleteProposal)) {
            return true;
        }

        return $user->tokenCan(Abilities::DeleteOwnProposal) && $this->withdraw($user, $proposal);
    }

    /**
     * The broad ability allows any proposal; the "own" ability only one the user submitted.
     */
    private function can(User $user, Proposal $proposal, string $anyAbility, string $ownAbility): bool
    {
        if ($user->tokenCan($anyAbility)) {
            return true;
        }

        return $user->tokenCan($ownAbility) && $proposal->sender_id === $user->id;
    }

    private function isPending(Proposal $proposal): bool
    {
        return $proposal->status === ProposalStatus::Pending;
    }
}
