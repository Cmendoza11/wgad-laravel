<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry of the recycle bin: what was deleted (type, id, a readable label and a copy of its columns), who
 * deleted it and when, and whether and by whom it was restored. Written by App\Support\RecycleBin.
 *
 * @property string $record_type user | proposal | office
 * @property array<string, mixed> $snapshot
 */
class DeletedRecord extends Model
{
    public const UPDATED_AT = null;

    public const CREATED_AT = null;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'deleted_at' => 'datetime',
            'restored_at' => 'datetime',
        ];
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by')->withTrashed();
    }

    public function restoredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'restored_by')->withTrashed();
    }
}
