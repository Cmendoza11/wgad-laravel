<?php

namespace App\Services\Gad;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Proposal;
use App\Models\User;

/**
 * The history of one proposal, read from the audit log: who did what and when, from submission to the returned
 * result and any revision or re-score after it. The proponent sees the steps of their proposal; the GAD office
 * (scorers and administrators) also sees the internal work: assignment, passing to another scorer, AI runs and every
 * score change.
 */
class ProposalHistory
{
    /**
     * Every action that belongs in a proposal's history, with its title. Others tied to a proposal (a refused
     * request, a ZIP download) are not part of its story.
     *
     * @var array<string, string>
     */
    private const TITLES = [
        'proposal_submitted' => 'Submitted',
        'proposal_revised' => 'Revision submitted',
        'proposal_replaced' => 'Document replaced',
        'proposal_updated' => 'Details updated',
        'scorer_assigned' => 'Assigned to a scorer',
        'proposal_accepted' => 'Accepted for scoring',
        'proposal_rejected' => 'Returned for changes',
        'proposal_transferred' => 'Passed to another scorer',
        'ai_scoring_started' => 'AI scoring started',
        'ai_scoring_finished' => 'AI scoring finished',
        'ai_scoring_failed' => 'AI scoring failed',
        'score_changed' => 'Score changed',
        'proposal_submitted_to_main' => 'Submitted to the main scorer',
        'proposal_returned' => 'Scored and returned',
        'proposal_rescore_started' => 'Reopened for re-scoring',
        'proposal_status_changed' => 'Status changed',
        'proposal_withdrawn' => 'Withdrawn',
        'proposal_deleted' => 'Moved to Recently deleted',
        'proposal_restored' => 'Restored',
        'proposal_archived' => 'Archived',
    ];

    /**
     * What the proponent sees: the steps of their proposal. true = with the entry's details, false = title only
     * (the details are the GAD office's internal notes).
     *
     * @var array<string, bool>
     */
    private const PROPONENT = [
        'proposal_submitted' => false,
        'proposal_revised' => true,
        'proposal_replaced' => false,
        'proposal_updated' => false,
        'proposal_accepted' => false,
        'proposal_rejected' => true,
        'proposal_returned' => true,
        'proposal_rescore_started' => false,
        'proposal_status_changed' => true,
        'proposal_withdrawn' => false,
    ];

    /**
     * @return list<array{id: int, action: string, title: string, details: ?string, at: string, by: ?array{name: string, role: ?string}}>
     */
    public function for(Proposal $proposal, User $viewer): array
    {
        $proponentView = $viewer->role === Role::Sender;
        $actions = $proponentView ? array_keys(self::PROPONENT) : array_keys(self::TITLES);

        return AuditLog::query()
            ->with('user:id,name,role')
            ->where('proposal_id', $proposal->id)
            ->whereIn('action', $actions)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(500)
            ->get()
            ->map(fn (AuditLog $entry) => [
                'id' => $entry->id,
                'action' => $entry->action,
                'title' => self::TITLES[$entry->action],
                'details' => $proponentView && ! self::PROPONENT[$entry->action] ? null : $entry->details,
                'at' => $entry->created_at->toIso8601String(),
                'by' => $entry->user ? ['name' => $entry->user->name, 'role' => $entry->user->role?->value] : null,
            ])
            ->values()
            ->all();
    }

    /** Checklist item numbers as the GAD Score Form prints them: "1.0" … "10.0", sub-items "3.1". */
    public static function itemLabel(string $code): string
    {
        return ctype_digit($code) ? "{$code}.0" : $code;
    }
}
