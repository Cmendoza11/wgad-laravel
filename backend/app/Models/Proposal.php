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
        'graded_excel_path',
        'submitted_at',
        'assigned_at',
        'returned_at',
    ];

    protected $hidden = [
        'file_path',
        'graded_excel_path',
    ];

    protected $appends = [
        'has_graded_excel',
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
            'returned_at' => 'datetime',
        ];
    }

    public function getHasGradedExcelAttribute(): bool
    {
        return $this->graded_excel_path !== null;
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
        return $this->belongsTo(User::class, 'sender_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function scorer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_scorer_id');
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
