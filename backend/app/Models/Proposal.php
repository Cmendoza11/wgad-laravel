<?php

namespace App\Models;

use App\Enums\GadRating;
use App\Enums\ProposalStatus;
use App\Http\Filters\V1\QueryFilter;
use Database\Factories\ProposalFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Proposal extends Model
{
    /** @use HasFactory<ProposalFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'title',
        'sender_id',
        'office_id',
        'assigned_scorer_id',
        'delegated_by',
        'helper_scorer_id',
        'helper_submitted_at',
        'status',
        'revision',
        'file_path',
        'original_filename',
        'mime_type',
        'file_size',
        'budget',
        'total_score',
        'rating',
        'gad_attribution_percent',
        'scoring_notes',
        'rejection_reason',
        'rejection_note',
        'rejected_at',
        'rejected_by',
        'graded_excel_path',
        'reviewed_docx_path',
        'submitted_at',
        'assigned_at',
        'accepted_at',
        'returned_at',
    ];

    protected $hidden = [
        'file_path',
        'graded_excel_path',
        'reviewed_docx_path',
    ];

    protected $appends = [
        'has_graded_excel',
        'has_reviewed_document',
        'gad_remark',
        'gad_budget',
    ];

    protected function casts(): array
    {
        return [
            'status' => ProposalStatus::class,
            'rating' => GadRating::class,
            'revision' => 'integer',
            'total_score' => 'float',
            'file_size' => 'integer',
            'budget' => 'float',
            'gad_attribution_percent' => 'integer',
            'submitted_at' => 'datetime',
            'assigned_at' => 'datetime',
            'accepted_at' => 'datetime',
            'helper_submitted_at' => 'datetime',
            'returned_at' => 'datetime',
            'rejected_at' => 'datetime',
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
     * The part of the budget that counts toward the GAD budget, once the proposal has been returned.
     */
    public function getGadBudgetAttribute(): ?float
    {
        if ($this->budget === null || $this->gad_attribution_percent === null) {
            return null;
        }

        return round($this->budget * $this->gad_attribution_percent / 100, 2);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function scorer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_scorer_id')->withTrashed();
    }

    /**
     * The main scorer who passed this proposal to a helper (set while a helper has it).
     *
     * @return BelongsTo<User, $this>
     */
    public function delegator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegated_by')->withTrashed();
    }

    /**
     * The scorer who helped score it for the main scorer.
     *
     * @return BelongsTo<User, $this>
     */
    public function helper(): BelongsTo
    {
        return $this->belongsTo(User::class, 'helper_scorer_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Office, $this>
     */
    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    /**
     * @return HasMany<ProposalScore, $this>
     */
    public function scores(): HasMany
    {
        return $this->hasMany(ProposalScore::class);
    }

    /**
     * Earlier evaluations, newest first.
     *
     * @return HasMany<ProposalRevision, $this>
     */
    public function revisions(): HasMany
    {
        return $this->hasMany(ProposalRevision::class)->orderByDesc('revision');
    }

    /**
     * @return HasOne<ProposalRevision, $this>
     */
    public function latestRevision(): HasOne
    {
        return $this->hasOne(ProposalRevision::class)->latestOfMany('revision');
    }

    /**
     * Proposal::filter($filters) applies the filters sent in the URL (?status=..., ?title=*...*).
     *
     * @param  Builder<Proposal>  $query
     */
    public function scopeFilter(Builder $query, QueryFilter $filters): void
    {
        $filters->apply($query);
    }

    /**
     * Proposals the user may see, the list form of ProposalPolicy::view: admins see all, scorers the ones assigned
     * to them, proponents their own.
     *
     * @param  Builder<Proposal>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->isAdmin()) {
            return;
        }

        $query->where(fn (Builder $q) => $q->where('sender_id', $user->id)->orWhere('assigned_scorer_id', $user->id));
    }
}
