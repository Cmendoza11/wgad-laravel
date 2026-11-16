<?php

namespace App\Services\Gad;

use App\Enums\ProposalStatus;
use App\Enums\Role;
use App\Models\User;
use App\Notifications\WorkflowNotification;
use App\Support\Audit;
use App\Support\OneTimePassword;
use App\Support\Settings;
use Illuminate\Validation\ValidationException;

/**
 * An administrator changing an account, shared by the web app (Admin\UserController) and the REST API
 * (/api/v1/users), so both enforce the same rules: no changing your own access, no demoting a scorer who is still
 * grading, the active scorer limit, and a notification when an account is approved.
 */
class AccountChanges
{
    /**
     * Set by apply() when the change approved an account that has no password of its own yet: whether its
     * one-time password could be e-mailed (null when none was due).
     */
    public ?bool $oneTimePasswordSent = null;

    public function __construct(private OneTimePassword $oneTimePasswords) {}

    /**
     * @param  array<string, mixed>  $attributes  columns of the users table (role, is_active, office_id, name, ...)
     *
     * @throws ValidationException
     */
    public function apply(User $user, array $attributes, User $actor): User
    {
        $this->ensureAllowed($user, $attributes, $actor);

        $wasActive = $user->exists && $user->is_active;
        $user->fill($attributes);
        $isNew = ! $user->exists;
        $user->save();

        $changes = collect($isNew ? $user->getAttributes() : $user->getChanges())
            ->except(['updated_at', 'created_at', 'password', 'remember_token', 'id'])
            ->map(fn ($v, $k) => "{$k}=".(is_bool($v) ? ($v ? '1' : '0') : ($v instanceof Role ? $v->value : ($v ?? 'none'))))
            ->implode(', ');
        Audit::log($isNew ? 'user_created' : 'user_updated', "User {$user->email}: ".($changes !== '' ? $changes : 'no changes'));

        // An account added already active gets its one-time password right away.
        if ($isNew && $user->is_active && $user->must_change_password) {
            $this->oneTimePasswordSent = $this->oneTimePasswords->issue($user);
        }

        if (! $isNew && ! $wasActive && $user->is_active) {
            $user->notify(new WorkflowNotification('Account approved', 'Your account has been approved. Welcome to the WGAD Scoring System.'));

            if ($user->must_change_password) {
                $this->oneTimePasswordSent = $this->oneTimePasswords->issue($user);
            }
        }

        return $user;
    }

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws ValidationException
     */
    private function ensureAllowed(User $user, array $attributes, User $actor): void
    {
        $changesAccess = array_key_exists('is_active', $attributes) || array_key_exists('role', $attributes);
        if ($changesAccess && $user->is($actor)) {
            throw ValidationException::withMessages(['user' => 'You cannot change your own role or status.']);
        }

        $newRole = isset($attributes['role']) ? Role::from($attributes['role'] instanceof Role ? $attributes['role']->value : $attributes['role']) : $user->role;
        $newActive = array_key_exists('is_active', $attributes) ? (bool) $attributes['is_active'] : (bool) $user->is_active;

        $isActiveScorer = $user->exists && $user->role === Role::Scorer && $user->is_active;
        if ($isActiveScorer && ($newRole !== Role::Scorer || ! $newActive)) {
            $grading = $user->assignedProposals()->where('status', ProposalStatus::NowGrading)->count();
            if ($grading > 0) {
                throw ValidationException::withMessages([
                    'user' => "{$user->name} is still grading {$grading} proposal(s). Reassign or unassign them under Proposals first.",
                ]);
            }
        }

        if ($newRole === Role::Scorer && $newActive && ! $isActiveScorer) {
            $limit = Settings::get('max_active_scorers');
            if (User::activeScorers()->count() >= $limit) {
                throw ValidationException::withMessages(['user' => "The limit of {$limit} active GAD scorers has been reached. Deactivate a scorer first."]);
            }
        }
    }
}
