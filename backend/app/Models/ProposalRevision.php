<?php

namespace App\Models;

use App\Enums\GadRating;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A returned evaluation of an earlier version of a proposal, kept when the proponent submits a revision.
 */
class ProposalRevision extends Model
{
    protected $fillable = [
        'revision',
        'title',
        'file_path',
        'original_filename',
        'mime_type',
        'file_size',
        'budget',
        'scorer_id',
        'total_score',
        'rating',
        'gad_attribution_percent',
        'scoring_notes',
        'graded_excel_path',
        'reviewed_docx_path',
        'item_scores',
        'submitted_at',
        'returned_at',
        'kind',
        'reason',
        'reopened_by',
        'reopened_at',
    ];

    /** The proponent sent a revised document. */
    public const KIND_REVISION = 'revision';

    /** The scorer reopened the returned evaluation to score it again; this row is the evaluation before that. */
    public const KIND_RESCORE = 'rescore';

    protected $hidden = [
        'file_path',
        'graded_excel_path',
        'reviewed_docx_path',
    ];

    protected $appends = [
        'has_graded_excel',
        'has_reviewed_document',
        'gad_remark',
    ];

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'file_size' => 'integer',
            'budget' => 'float',
            'total_score' => 'float',
            'rating' => GadRating::class,
            'gad_attribution_percent' => 'integer',
            'item_scores' => 'array',
            'submitted_at' => 'datetime',
            'returned_at' => 'datetime',
            'reopened_at' => 'datetime',
        ];
    }

    public function getHasGradedExcelAttribute(): bool
    {
        return $this->graded_excel_path !== null;
    }

    /**
     * Whether the proponent's document with the GAD evaluator's comment written in is available.
     */
    public function getHasReviewedDocumentAttribute(): bool
    {
        return $this->reviewed_docx_path !== null;
    }

    /**
     * The GAD evaluator's comment, e.g. "Proposed project is gender-sensitive with 13.5 GAD Score (Project passes the GAD test)."
     */
    public function getGadRemarkAttribute(): ?string
    {
        if ($this->total_score === null || ! $this->rating instanceof GadRating) {
            return null;
        }

        return $this->rating->remark($this->total_score);
    }

    /**
     * @return BelongsTo<Proposal, $this>
     */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function scorer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scorer_id')->withTrashed();
    }

    /**
     * Who reopened the evaluation for re-scoring (re-score rows only).
     *
     * @return BelongsTo<User, $this>
     */
    public function reopener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by')->withTrashed();
    }
}
