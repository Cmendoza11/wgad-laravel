<?php

namespace App\Services\Gad;

use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Models\User;
use App\Notifications\WorkflowNotification;
use App\Support\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The main scorer shares out the work: they pass proposals (one or many at once) to other scorers, who score them
 * and submit them back. The main scorer reviews the scores and returns the proposal to the proponent, so the
 * final score always comes from them.
 */
class ProposalDistribution
{
    public function __construct(private ProposalGrader $grader) {}

    /**
     * Pass proposals to $target. Passing one back to the main scorer takes it back from the helper.
     *
     * @param  Collection<int, Proposal>  $proposals
     */
    public function transfer(Collection $proposals, User $target, User $by, ?string $note = null): void
    {
        $toMain = $target->is($by) || $target->id === (int) (ScorerAssignment::mainScorer()?->id);

        DB::transaction(function () use ($proposals, $target, $by, $toMain) {
            foreach ($proposals as $proposal) {
                $proposal->update([
                    'assigned_scorer_id' => $target->id,
                    'assigned_at' => now(),
                    'delegated_by' => $toMain ? null : $by->id,
                    'helper_scorer_id' => $toMain ? $proposal->helper_scorer_id : $target->id,
                    'helper_submitted_at' => null,
                ]);

                Audit::log(
                    'proposal_transferred',
                    $toMain ? "Taken back by {$target->name}" : "Passed by {$by->name} to {$target->name} for help with scoring",
                    $proposal,
                );
            }
        });

        if ($toMain && $target->is($by)) {
            return;
        }

        $note = $note !== null && trim($note) !== '' ? ' Note: '.trim($note) : '';
        $first = $proposals->first();
        $target->notify($proposals->count() === 1
            ? new WorkflowNotification(
                'Proposal passed to you',
                "{$by->name} passed '{$first->title}' to you to score.{$note}",
                $first,
                '/scoring/proposals',
            )
            : new WorkflowNotification(
                'Proposals passed to you',
                "{$by->name} passed {$proposals->count()} proposals to you to score.{$note}",
                null,
                '/scoring/proposals',
            ));
    }

    /**
     * The helper is done: every criterion has a score. The proposal goes back to the main scorer to review and return.
     */
    public function submitToMain(Proposal $proposal, User $helper): void
    {
        $summary = $this->grader->summary($proposal);
        if (! $summary['complete']) {
            throw ValidationException::withMessages([
                'scores' => "Score every item before submitting it ({$summary['scoredCount']} of {$summary['leafCount']} done).",
            ]);
        }

        $main = $proposal->delegator;
        $proposal->update([
            'assigned_scorer_id' => $proposal->delegated_by,
            'delegated_by' => null,
            'helper_scorer_id' => $helper->id,
            'helper_submitted_at' => now(),
            'status' => ProposalStatus::NowGrading,
        ]);

        Audit::log('proposal_submitted_to_main', "{$helper->name} finished scoring ({$summary['total']} / {$summary['maxTotal']}) and submitted it to {$main?->name}", $proposal);

        $main?->notify(new WorkflowNotification(
            'Scored proposal to review',
            "{$helper->name} finished scoring '{$proposal->title}' ({$summary['total']} / {$summary['maxTotal']}). Review the scores and return it to the proponent.",
            $proposal,
            "/scoring/{$proposal->id}",
        ));
    }
}
