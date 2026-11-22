<?php

namespace App\Services\Gad;

use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Models\ProposalRevision;
use App\Models\Question;

/**
 * Saves a proposal's evaluation as it stands into its history (proposal_revisions) before it changes: when the
 * proponent sends a revised document, and when a scorer reopens a returned proposal to re-score it. The row keeps
 * the document, score, rating, budget share, note, every item's score and comment, and the generated files, so
 * nothing of an earlier evaluation is lost; the File Manager, the scorer's Scored proposals and the proponent's
 * revision history all read it from there.
 */
class EvaluationArchive
{
    public function __construct(private ProposalGrader $grader) {}

    /**
     * @param  array<string, mixed>  $extra  e.g. kind, reason, reopened_by, reopened_at
     */
    public function snapshot(Proposal $proposal, array $extra = []): ProposalRevision
    {
        $saved = $this->grader->savedScores($proposal);
        $itemScores = Question::query()->orderBy('sort_order')->get()
            ->filter(fn (Question $q) => isset($saved[$q->id]))
            ->map(fn (Question $q) => ['item_code' => $q->item_code, 'score' => $saved[$q->id]['score'], 'comment' => $saved[$q->id]['comment']])
            ->values()
            ->all();

        return $proposal->revisions()->create([
            'kind' => ProposalRevision::KIND_REVISION,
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
            ...$extra,
        ]);
    }
}
