<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Question extends Model
{
    protected $fillable = [
        'item_code',
        'parent_code',
        'category',
        'question_text',
        'max_score',
        'allowed_scores',
        'sort_order',
        'is_active',
        'excel_row',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'max_score' => 'float',
            'allowed_scores' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'excel_row' => 'integer',
        ];
    }

    public function isMainItem(): bool
    {
        return $this->parent_code === null;
    }

    public function allowsScore(float $score): bool
    {
        foreach ($this->allowed_scores as $allowed) {
            if (abs((float) $allowed - $score) < 0.001) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Builder<Question>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true)->orderBy('sort_order');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by')->withTrashed();
    }
}
