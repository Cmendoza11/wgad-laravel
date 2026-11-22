<?php

namespace App\Policies;

use App\Enums\ProposalStatus;
use App\Enums\Role;
use App\Models\Proposal;
use App\Models\ProposalRevision;
use App\Models\User;
use App\Services\Gad\ScorerAssignment;

class ProposalPolicy
{
    /**
     * Who may open the proposal file: its sender, its assigned scorer, or an admin.
     */
    public function view(User $user, Proposal $proposal): bool
    {
        return $user->isAdmin()
            || $proposal->sender_id === $user->id
            || $proposal->assigned_scorer_id === $user->id
            || $proposal->delegated_by === $user->id;
    }

    /**
     * The filled GAD Score Form: the GAD office (its scorer and admins) at any time, and the proponent once the
     * proposal is returned to them, together with their proposal with the GAD comment written in (downloadReviewed).
     */
    public function downloadGraded(User $user, Proposal $proposal): bool
    {
        return $proposal->graded_excel_path !== null && ($this->isGadOffice($user, $proposal)
            || ($proposal->sender_id === $user->id && $proposal->status === ProposalStatus::Finished));
    }

    /**
     * An Excel copy of the GAD Score Form with the scores saved so far, for the GAD office, at any stage of grading.
     */
    public function downloadScoreForm(User $user, Proposal $proposal): bool
    {
        return $proposal->status !== ProposalStatus::Pending && $this->isGadOffice($user, $proposal);
    }

    /**
     * The files of an earlier evaluation: whoever may see the proposal, and the scorer who evaluated that revision.
     */
    public function viewRevision(User $user, Proposal $proposal, ProposalRevision $revision): bool
    {
        return $this->view($user, $proposal) || $revision->scorer_id === $user->id;
    }

    /**
     * The GAD Score Form of an earlier evaluation: admins, the proposal's current scorer, whoever scored that revision,
     * and the proponent (an earlier evaluation was already returned to them).
     */
    public function downloadRevisionGraded(User $user, Proposal $proposal, ProposalRevision $revision): bool
    {
        return $revision->graded_excel_path !== null
            && ($this->isGadOffice($user, $proposal) || $revision->scorer_id === $user->id || $proposal->sender_id === $user->id);
    }

    /**
     * The proposal with the GAD evaluator's comment written in: what goes back to the proponent once it is returned.
     */
    public function downloadReviewed(User $user, Proposal $proposal): bool
    {
        return $proposal->reviewed_docx_path !== null && $this->view($user, $proposal);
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
     * Scoring is open while the proposal is being graded, to its assigned scorer only. Administrators monitor and
     * manage; they do not score.
     */
    public function score(User $user, Proposal $proposal): bool
    {
        return $proposal->status === ProposalStatus::NowGrading && $proposal->assigned_scorer_id === $user->id;
    }

    /**
     * Re-scoring a returned proposal: the scorer who returned it, while it is still the latest evaluation (once the
     * proponent sends a revision, the new document is scored instead). The earlier evaluation is kept in the history.
     */
    public function rescore(User $user, Proposal $proposal): bool
    {
        return $proposal->status === ProposalStatus::Finished
            && $user->role === Role::Scorer
            && $proposal->assigned_scorer_id === $user->id;
    }

    /**
     * Returning to the proponent: its scorer, unless they only help the main scorer with it (then they submit it to
     * the main scorer instead).
     */
    public function returnToProponent(User $user, Proposal $proposal): bool
    {
        return $this->score($user, $proposal) && ! $this->isHelper($user, $proposal);
    }

    /**
     * A helper hands a proposal they scored back to the main scorer who passed it to them.
     */
    public function submitToMain(User $user, Proposal $proposal): bool
    {
        return $proposal->status === ProposalStatus::NowGrading && $proposal->assigned_scorer_id === $user->id && $this->isHelper($user, $proposal);
    }

    /**
     * Passing proposals to other scorers: the main scorer, for proposals they hold or passed on, while the proposal
     * is still open (pending or being scored). Administrators assign scorers from Admin → Proposals instead.
     */
    public function transfer(User $user, Proposal $proposal): bool
    {
        if (! in_array($proposal->status, [ProposalStatus::Pending, ProposalStatus::NowGrading], true)) {
            return false;
        }

        return (bool) ScorerAssignment::mainScorer()?->is($user)
            && ($proposal->assigned_scorer_id === $user->id || $proposal->delegated_by === $user->id);
    }

    /**
     * Its scorer (or an admin) may move a proposal to Recently deleted; it can be restored from there.
     */
    public function discard(User $user, Proposal $proposal): bool
    {
        return ! $proposal->trashed() && $this->isGadOffice($user, $proposal);
    }

    public function restoreDiscarded(User $user, Proposal $proposal): bool
    {
        return $proposal->trashed() && $this->isGadOffice($user, $proposal);
    }

    /**
     * The proponent may take a proposal back until a scorer has been assigned to it.
     */
    public function withdraw(User $user, Proposal $proposal): bool
    {
        return $proposal->sender_id === $user->id && $proposal->status === ProposalStatus::Pending;
    }

    /**
     * Once returned, or rejected by the scorer, the proponent may submit a revised document for another evaluation.
     */
    public function revise(User $user, Proposal $proposal): bool
    {
        return $proposal->sender_id === $user->id && in_array($proposal->status, [ProposalStatus::Finished, ProposalStatus::Rejected], true);
    }

    /**
     * A proposal offered to a scorer waits for them to accept it (it moves to "To score") or reject it: their
     * decision (or the main scorer's, for one they passed on), not an administrator's.
     */
    public function respond(User $user, Proposal $proposal): bool
    {
        return $proposal->status === ProposalStatus::Pending
            && $proposal->assigned_scorer_id !== null
            && ($proposal->assigned_scorer_id === $user->id || $proposal->delegated_by === $user->id);
    }

    /**
     * The GAD office side of a proposal: admins and its assigned scorer.
     */
    private function isGadOffice(User $user, Proposal $proposal): bool
    {
        return $user->isAdmin() || $proposal->assigned_scorer_id === $user->id || $proposal->delegated_by === $user->id;
    }

    private function isHelper(User $user, Proposal $proposal): bool
    {
        return $proposal->delegated_by !== null && $proposal->delegated_by !== $user->id && ! $user->isAdmin();
    }
}
