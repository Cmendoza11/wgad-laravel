<?php

namespace App\Models;

use Database\Factories\ErrorLogFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An unhandled server error or failed background job (see App\Support\ErrorRecorder).
 */
class ErrorLog extends Model
{
    /** @use HasFactory<ErrorLogFactory> */
    use HasFactory, Prunable;

    /** Resolved errors are kept this long, then removed by the daily model:prune task. */
    public const KEEP_RESOLVED_DAYS = 90;

    /** Errors nobody resolved, that have not happened again for this long, are removed too. */
    public const KEEP_STALE_DAYS = 180;

    protected $fillable = [
        'fingerprint', 'source', 'exception', 'message', 'file', 'line', 'trace', 'method', 'url', 'route',
        'user_id', 'ip_address', 'user_agent', 'request_id', 'occurrences', 'first_seen_at', 'last_seen_at',
        'resolved_at', 'resolved_by',
    ];

    /** The stack trace is only sent on the detail view. */
    protected $hidden = ['fingerprint', 'trace'];

    protected function casts(): array
    {
        return [
            'line' => 'integer',
            'occurrences' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where(fn ($q) => $q
            ->where('resolved_at', '<', now()->subDays(self::KEEP_RESOLVED_DAYS))
            ->orWhere('last_seen_at', '<', now()->subDays(self::KEEP_STALE_DAYS)));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by')->withTrashed();
    }
}
