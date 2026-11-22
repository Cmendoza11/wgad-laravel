<?php

namespace App\Services\Gad;

use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Models\ProposalRevision;
use App\Models\User;
use App\Notifications\WorkflowNotification;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Re-scoring a returned proposal. The evaluation as it was returned is saved into the proposal's history first (with
 * the reason and who reopened it), so the earlier score, item scores, note and files stay available everywhere. The
 * proposal then goes back to "now scoring" with its item scores kept, so the scorer only changes what needs changing,
 * and returning it again produces a new GAD Score Form and reviewed document.
 */
class ProposalRescorer
{
    public function __construct(private EvaluationArchive $archive) {}

    public function reopen(Proposal $proposal, User $scorer, string $reason): ProposalRevision
    {
        $previous = DB::transaction(function () use ($proposal, $scorer, $reason) {
            $previous = $this->archive->snapshot($proposal, [
                'kind' => ProposalRevision::KIND_RESCORE,
                'reason' => $reason,
                'reopened_by' => $scorer->id,
                'reopened_at' => now(),
            ]);

            $proposal->update([
                'status' => ProposalStatus::NowGrading,
                'total_score' => null,
                'rating' => null,
                'gad_attribution_percent' => null,
                'scoring_notes' => null,
                'graded_excel_path' => null,
                'reviewed_docx_path' => null,
                'returned_at' => null,
                'helper_submitted_at' => null,
            ]);

            return $previous;
        });

        Audit::log(
            'proposal_rescore_started',
            "Reopened for re-scoring (was {$previous->total_score} / 20, {$previous->rating?->label()}). Reason: ".Str::limit($reason, 300),
            $proposal,
        );

        $proposal->sender?->notify(new WorkflowNotification(
            'Your proposal is being re-scored',
            "The GAD scorer reopened '{$proposal->title}' to score it again. Reason: ".Str::limit($reason, 300)
                .' Your earlier result stays in the revision history until the new one is returned.',
            $proposal,
            '/sender/proposals',
        ));

        return $previous;
    }

    /**
     * The evaluation saved when the proposal was last reopened, while that re-score is still in progress.
     */
    public function inProgress(Proposal $proposal): ?ProposalRevision
    {
        if ($proposal->status !== ProposalStatus::NowGrading) {
            return null;
        }

        return $proposal->revisions()
            ->where('kind', ProposalRevision::KIND_RESCORE)
            ->where('revision', $proposal->revision)
            ->latest('id')
            ->first();
    }
}
