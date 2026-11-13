<?php

namespace App\Policies;

use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Models\User;

class ProposalPolicy
{
    /**
     * Who may open the proposal file: its sender, its assigned scorer, or an admin.
     */
    public function view(User $user, Proposal $proposal): bool
    {
        return $user->isAdmin()
            || $proposal->sender_id === $user->id
            || $proposal->assigned_scorer_id === $user->id;
    }

    /**
     * The graded workbook is only released once the proposal is returned.
     */
    public function downloadGraded(User $user, Proposal $proposal): bool
    {
        return $proposal->graded_excel_path !== null && $this->view($user, $proposal);
    }

    /**
     * Evaluation results: the scorer side may follow along while grading; the sender sees them once returned.
     */
    public function viewResults(User $user, Proposal $proposal): bool
    {
        if (! $this->view($user, $proposal)) {
            return false;
        }

        return $proposal->status === ProposalStatus::Finished || $user->isAdmin() || $proposal->assigned_scorer_id === $user->id;
    }

    /**
     * Scoring is open while the proposal is being graded, to its assigned scorer (admins may step in).
     */
    public function score(User $user, Proposal $proposal): bool
    {
        return $proposal->status === ProposalStatus::NowGrading
            && ($proposal->assigned_scorer_id === $user->id || $user->isAdmin());
    }

    /**
     * The proponent may take a proposal back until a scorer has been assigned to it.
     */
    public function withdraw(User $user, Proposal $proposal): bool
    {
        return $proposal->sender_id === $user->id && $proposal->status === ProposalStatus::Pending;
    }

    /**
     * Once returned, the proponent may submit a revised document for another evaluation.
     */
    public function revise(User $user, Proposal $proposal): bool
    {
        return $proposal->sender_id === $user->id && $proposal->status === ProposalStatus::Finished;
    }
}
