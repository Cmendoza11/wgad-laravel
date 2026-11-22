<?php

namespace App\Models;

use App\Enums\Role;
use App\Http\Filters\V1\QueryFilter;
use App\Permissions\V1\Abilities;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject;
use Throwable;

class User extends Authenticatable implements JWTSubject
{
    /** @use HasFactory<UserFactory> */
    // SoftDeletes: a deleted account cannot sign in (auth only finds non-deleted users), but stays on record.
    use HasFactory, Notifiable, SoftDeletes;

    /**
     * How many previous passwords a new password may not repeat (NotRecentlyUsedPassword).
     */
    public const PASSWORD_HISTORY = 5;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'office_id',
        'is_active',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'temporary_password_expires_at',
        // Sent only to the user themself (AuthenticatedSessionController::payload), not in user lists.
        'walkthrough_completed',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'privacy_consented_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'temporary_password_expires_at' => 'datetime',
            'walkthrough_completed' => 'array',
        ];
    }

    /**
     * Whenever the password changes (settings page, reset link), keep the replaced hash and forget older ones.
     */
    protected static function booted(): void
    {
        static::updated(function (User $user) {
            $previousHash = $user->getPrevious()['password'] ?? null;
            if (! $user->wasChanged('password') || $previousHash === null) {
                return;
            }

            $user->passwordHistories()->create(['password' => $previousHash]);

            $keep = $user->passwordHistories()->latest('id')->limit(self::PASSWORD_HISTORY)->pluck('id');
            $user->passwordHistories()->whereNotIn('id', $keep)->delete();
        });
    }

    /**
     * The value stored in the JWT to identify the user (the user id).
     */
    public function getJWTIdentifier(): mixed
    {
        return $this->getKey();
    }

    /**
     * Extra claims in the JWT payload: the user's API abilities, written in at every login. Anyone can read a JWT,
     * so never put secrets here.
     *
     * @return array<string, mixed>
     */
    public function getJWTCustomClaims(): array
    {
        return [
            'abilities' => Abilities::getAbilities($this),
        ];
    }

    /**
     * Whether the JWT sent with this request carries $ability (e.g. 'proposal:update'). Least privilege, deny by
     * default: without a readable token (a web session) the answer is no, and a token never grants more than the
     * account holds right now, so a token issued before a demotion loses the old abilities at once instead of when
     * it expires.
     */
    public function tokenCan(string $ability): bool
    {
        try {
            $abilities = Auth::guard('api')->payload()->get('abilities') ?? [];
        } catch (Throwable) {
            return false;
        }

        return in_array($ability, (array) $abilities, true)
            && in_array($ability, Abilities::getAbilities($this), true);
    }

    public function hasRole(Role ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    public function isAdmin(): bool
    {
        return $this->role === Role::Admin;
    }

    /**
     * @return BelongsTo<Office, $this>
     */
    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    /**
     * @return HasMany<Proposal, $this>
     */
    public function submittedProposals(): HasMany
    {
        return $this->hasMany(Proposal::class, 'sender_id');
    }

    /**
     * @return HasMany<Proposal, $this>
     */
    public function assignedProposals(): HasMany
    {
        return $this->hasMany(Proposal::class, 'assigned_scorer_id');
    }

    /**
     * @return HasMany<PasswordHistory, $this>
     */
    public function passwordHistories(): HasMany
    {
        return $this->hasMany(PasswordHistory::class);
    }

    /**
     * User::filter($filters) applies the filters sent in the URL (?name=*...*, ?sort=name).
     *
     * @param  Builder<User>  $query
     */
    public function scopeFilter(Builder $query, QueryFilter $filters): void
    {
        $filters->apply($query);
    }

    /**
     * Users who submitted at least one proposal that $viewer may see (Proposal::visibleTo).
     *
     * @param  Builder<User>  $query
     */
    public function scopeProponentsVisibleTo(Builder $query, User $viewer): void
    {
        $query->whereHas('submittedProposals', fn (Builder $q) => $q->visibleTo($viewer));
    }

    /**
     * @param  Builder<User>  $query
     */
    public function scopeActiveScorers(Builder $query): void
    {
        $query->where('role', Role::Scorer)->where('is_active', true);
    }
}
