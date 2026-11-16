<?php

namespace App\Services\Gad;

use App\Enums\ProposalStatus;
use App\Enums\Role;
use App\Models\Proposal;
use App\Models\User;
use App\Notifications\WorkflowNotification;
use App\Support\Audit;
use App\Support\Settings;

/**
 * Handing a proposal to a GAD scorer and the scorer's answer:
 *  - a submitted proposal is offered to a scorer automatically (Admin → Settings) and waits in their "Proposals"
 *    list as pending until they accept it (it moves to "To score") or reject it with a reason;
 *  - an administrator can also assign a proposal directly, which skips the acceptance step.
 */
class ScorerAssignment
{
    /** Ready-made reasons for turning a proposal away, so the scorer does not have to write one each time. */
    public const REJECTION_REASONS = [
        'wrong_document' => 'The uploaded file is not a project proposal, or it is the wrong document.',
        'incomplete' => 'The proposal is incomplete: required parts (objectives, activities, budget or monitoring plan) are missing.',
        'no_gender_content' => 'The proposal has no gender analysis or sex-disaggregated data to evaluate.',
        'unreadable' => 'The document cannot be read properly (corrupted, scanned image or bad formatting).',
        'wrong_details' => 'The title, college/office or budget entered does not match the document.',
        'duplicate' => 'This is a duplicate of a proposal that was already submitted.',
        'other' => 'Other (see the note).',
    ];

    /**
     * An administrator's direct assignment: straight into the scorer's "To score" list.
     */
    public function assign(Proposal $proposal, User $scorer, ?User $actor): void
    {
        $proposal->update([
            'assigned_scorer_id' => $scorer->id,
            'status' => ProposalStatus::NowGrading,
            'assigned_at' => now(),
            'accepted_at' => now(),
        ]);

        Audit::log('scorer_assigned', 'Assigned to '.$scorer->name, $proposal);

        $scorer->notify(new WorkflowNotification(
            'New proposal to score',
            "You have been assigned '{$proposal->title}'.",
            $proposal,
            "/scoring/{$proposal->id}",
        ));
    }

    /**
     * Offer a newly submitted (or revised) proposal to a scorer, when the setting is on and a scorer is active.
     * $preferred (the scorer of the previous round) gets it back if still active; otherwise the active scorer with
     * the fewest proposals in their hands. It stays pending until the scorer accepts or rejects it.
     * Returns the scorer, or null when it stays in the admin's queue.
     */
    public function autoAssign(Proposal $proposal, ?User $actor, ?int $preferredScorerId = null): ?User
    {
        if (! Settings::get('auto_assign_scorer')) {
            return null;
        }

        $scorers = User::query()
            ->where('role', Role::Scorer)
            ->where('is_active', true)
            ->withCount(['assignedProposals as open_count' => fn ($q) => $q->whereIn('status', [ProposalStatus::Pending, ProposalStatus::NowGrading])])
            ->orderBy('open_count')
            ->orderBy('id')
            ->get();

        // With a main scorer, every proposal goes to them first; they pass proposals on to other scorers themselves.
        $scorer = self::mainScorer() ?? $scorers->firstWhere('id', $preferredScorerId) ?? $scorers->first();
        if ($scorer === null) {
            return null;
        }

        $proposal->update([
            'assigned_scorer_id' => $scorer->id,
            'assigned_at' => now(),
            'accepted_at' => null,
        ]);

        Audit::log('scorer_assigned', "Automatically assigned to {$scorer->name}, waiting for acceptance", $proposal);

        $scorer->notify(new WorkflowNotification(
            'New proposal to review',
            "'{$proposal->title}' was submitted and assigned to you. Accept it to start scoring, or reject it with a reason.",
            $proposal,
            '/scoring/proposals?stage=pending',
        ));

        return $scorer;
    }

    /**
     * The scorer takes the proposal: it moves to "To score". The AI only runs when the scorer asks for it there
     * ("Use WGAD Assistant").
     */
    public function accept(Proposal $proposal, User $scorer): void
    {
        $proposal->update([
            'assigned_scorer_id' => $proposal->assigned_scorer_id ?? $scorer->id,
            'status' => ProposalStatus::NowGrading,
            'accepted_at' => now(),
        ]);

        Audit::log('proposal_accepted', "Accepted for scoring by {$scorer->name}", $proposal);

        $proposal->sender?->notify(new WorkflowNotification(
            'Your proposal was accepted',
            "'{$proposal->title}' was accepted by the GAD scorer and is now being scored.",
            $proposal,
            '/sender',
        ));
    }

    /**
     * The scorer turns the proposal away without scoring it; the proponent is told why and can submit a revision.
     */
    public function reject(Proposal $proposal, User $scorer, string $reason, ?string $note): void
    {
        $proposal->update([
            'status' => ProposalStatus::Rejected,
            'rejection_reason' => $reason,
            'rejection_note' => $note,
            'rejected_at' => now(),
            'rejected_by' => $scorer->id,
        ]);

        $why = self::reasonText($reason, $note);
        Audit::log('proposal_rejected', "Rejected by {$scorer->name}: {$why}", $proposal);

        $proposal->sender?->notify(new WorkflowNotification(
            'Your proposal needs changes',
            "'{$proposal->title}' was not accepted for scoring. {$why} Fix it and submit a revision.",
            $proposal,
            '/sender',
        ));
    }

    /**
     * The main scorer chosen in Admin → Settings, when that account is an active scorer.
     */
    public static function mainScorer(): ?User
    {
        $memo = Settings::memo();
        if (! $memo->offsetExists('main_scorer')) {
            $id = (int) Settings::get('main_scorer_id');
            $memo['main_scorer'] = $id > 0 ? User::query()->where('role', Role::Scorer)->where('is_active', true)->find($id) : null;
        }

        return $memo['main_scorer'];
    }

    public static function reasonText(?string $reason, ?string $note): string
    {
        $text = self::REJECTION_REASONS[$reason] ?? '';
        if ($reason === 'other') {
            $text = '';
        }

        return trim($text.($note ? ' '.trim($note) : ''));
    }
}
