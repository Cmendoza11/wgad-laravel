<?php

namespace App\Services\Gad;

use App\Enums\ProposalStatus;
use App\Enums\Role;
use App\Models\Proposal;
use App\Models\Question;
use App\Models\User;
use App\Notifications\WorkflowNotification;
use App\Services\Gad\Ai\AiRunStore;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Starts another evaluation round for a returned proposal: the returned evaluation (document, scores, rating,
 * graded workbook) is kept as a revision, the revised document takes its place, and the proposal goes back
 * to its scorer (automatic assignment) or to the admin's queue to be assigned.
 */
class ProposalReviser
{
    public function __construct(
        private ProposalGrader $grader,
        private AiRunStore $aiRuns,
        private ScorerAssignment $assignment,
    ) {}

    /**
     * @param  array{file_path: string, original_filename: string, mime_type: string, file_size: int}  $file  the stored revised document
     * @param  array{title?: string, budget?: float|int|string}  $changes
     */
    public function resubmit(Proposal $proposal, array $file, array $changes, User $proponent): Proposal
    {
        $previousScorerId = $proposal->assigned_scorer_id;
        $saved = $this->grader->savedScores($proposal);
        $itemScores = Question::query()->orderBy('sort_order')->get()
            ->filter(fn (Question $q) => isset($saved[$q->id]))
            ->map(fn (Question $q) => ['item_code' => $q->item_code, 'score' => $saved[$q->id]['score'], 'comment' => $saved[$q->id]['comment']])
            ->values()
            ->all();

        DB::transaction(function () use ($proposal, $file, $changes, $itemScores) {
            $proposal->revisions()->create([
                'revision' => $proposal->revision,
                'title' => $proposal->title,
                'file_path' => $proposal->file_path,
                'original_filename' => $proposal->original_filename,
                'mime_type' => $proposal->mime_type,
                'file_size' => $proposal->file_size,
                'budget' => $proposal->budget,
                'scorer_id' => $proposal->assigned_scorer_id,
                'total_score' => $proposal->total_score,
                'rating' => $proposal->rating,
                'gad_attribution_percent' => $proposal->gad_attribution_percent,
                // A rejected round keeps the scorer's reason as its note.
                'scoring_notes' => $proposal->status === ProposalStatus::Rejected
                    ? 'Rejected: '.ScorerAssignment::reasonText($proposal->rejection_reason, $proposal->rejection_note)
                    : $proposal->scoring_notes,
                'graded_excel_path' => $proposal->graded_excel_path,
                'reviewed_docx_path' => $proposal->reviewed_docx_path,
                'item_scores' => $itemScores,
                'submitted_at' => $proposal->submitted_at ?? $proposal->created_at,
                'returned_at' => $proposal->returned_at ?? $proposal->rejected_at,
            ]);

            $proposal->scores()->delete();

            $proposal->update([
                ...$file,
                'title' => $changes['title'] ?? $proposal->title,
                'budget' => isset($changes['budget']) ? round((float) $changes['budget'], 2) : $proposal->budget,
                'revision' => $proposal->revision + 1,
                'status' => ProposalStatus::Pending,
                'assigned_scorer_id' => null,
                'assigned_at' => null,
                'accepted_at' => null,
                'delegated_by' => null,
                'helper_scorer_id' => null,
                'helper_submitted_at' => null,
                'rejection_reason' => null,
                'rejection_note' => null,
                'rejected_at' => null,
                'rejected_by' => null,
                'total_score' => null,
                'rating' => null,
                'gad_attribution_percent' => null,
                'scoring_notes' => null,
                'graded_excel_path' => null,
                'reviewed_docx_path' => null,
                'returned_at' => null,
                'submitted_at' => now(),
            ]);
        });

        // The AI suggestions belonged to the previous document.
        $this->aiRuns->forget($proposal->id);

        Audit::log('proposal_revised', "Revision {$proposal->revision} of '{$proposal->title}' submitted", $proposal);

        // The scorer of the previous round knows the proposal best, so it goes back to them when possible.
        $scorer = $this->assignment->autoAssign($proposal, $proponent, $previousScorerId);

        Notification::send(
            User::where('role', Role::Admin)->where('is_active', true)->get(),
            new WorkflowNotification(
                'Revised proposal submitted',
                $scorer
                    ? "{$proponent->name} submitted revision {$proposal->revision} of '{$proposal->title}'. It was sent to {$scorer->name} to accept or reject."
                    : "{$proponent->name} submitted revision {$proposal->revision} of '{$proposal->title}'. Assign a scorer to evaluate it again.",
                $proposal,
                '/admin/proposals?status=pending',
            ),
        );

        return $proposal;
    }
}
