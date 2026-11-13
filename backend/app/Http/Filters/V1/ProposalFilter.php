<?php

namespace App\Http\Filters\V1;

use App\Enums\GadRating;
use App\Enums\ProposalStatus;

/**
 * The filters allowed on the proposal endpoints, e.g. /api/v1/proposals?status=finished&rating=gender_responsive.
 */
class ProposalFilter extends QueryFilter
{
    /**
     * Relationships a client may load with ?include=... (the API name => the model relationship).
     */
    public const INCLUDES = ['proponent' => 'sender', 'office' => 'office', 'scorer' => 'scorer'];

    protected array $sortable = [
        'title',
        'status',
        'budget',
        'revision',
        'totalScore' => 'total_score',
        'submittedAt' => 'submitted_at',
        'returnedAt' => 'returned_at',
        'createdAt' => 'created_at',
        'updatedAt' => 'updated_at',
    ];

    /**
     * ?status=pending  or  ?status=now_grading,finished
     */
    public function status(string $value): void
    {
        $this->builder->whereIn('status', array_intersect($this->list($value), array_column(ProposalStatus::cases(), 'value')));
    }

    /**
     * ?rating=gender_sensitive,gender_responsive
     */
    public function rating(string $value): void
    {
        $this->builder->whereIn('rating', array_intersect($this->list($value), array_column(GadRating::cases(), 'value')));
    }

    /**
     * ?title=*women*
     */
    public function title(string $value): void
    {
        $this->whereLike('title', $value);
    }

    /**
     * ?officeId=3  or  ?officeId=3,4
     */
    public function officeId(string $value): void
    {
        $this->builder->whereIn('office_id', array_map('intval', $this->list($value)));
    }

    /**
     * ?budget=10000,50000 (from,to)  or  ?budget=10000 (at least)
     */
    public function budget(string $value): void
    {
        $range = array_map('floatval', $this->list($value));
        if ($range === []) {
            return;
        }

        count($range) > 1
            ? $this->builder->whereBetween('budget', [$range[0], $range[1]])
            : $this->builder->where('budget', '>=', $range[0]);
    }

    public function submittedAt(string $value): void
    {
        $this->whereDateRange('submitted_at', $value);
    }

    public function createdAt(string $value): void
    {
        $this->whereDateRange('created_at', $value);
    }

    public function updatedAt(string $value): void
    {
        $this->whereDateRange('updated_at', $value);
    }

    /**
     * ?include=proponent,office: only relationships on the allowed list are loaded.
     */
    public function include(string $value): void
    {
        $this->builder->with(array_values(array_intersect_key(self::INCLUDES, array_flip($this->list(strtolower($value))))));
    }
}
