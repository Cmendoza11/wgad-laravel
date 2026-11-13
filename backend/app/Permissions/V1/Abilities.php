<?php

namespace App\Permissions\V1;

use App\Enums\Role;
use App\Models\User;

/**
 * Every API ability name in one place, and the rule that decides who receives which. Format: resource:action;
 * "own" means "only for things I own". The list is written into the JWT at login (User::getJWTCustomClaims), so
 * the policies read the token instead of the database, and anyone can inspect a token's permissions on jwt.io.
 */
final class Abilities
{
    // Proposals: the broad abilities act on any proposal, the "own" ones only on the user's own
    public const CreateProposal = 'proposal:create';

    public const CreateOwnProposal = 'proposal:own:create';

    public const UpdateProposal = 'proposal:update';

    public const UpdateOwnProposal = 'proposal:own:update';

    public const ReplaceProposal = 'proposal:replace';

    public const ReplaceOwnProposal = 'proposal:own:replace';

    public const DeleteProposal = 'proposal:delete';

    public const DeleteOwnProposal = 'proposal:own:delete';

    // User management (administrators only)
    public const ViewUsers = 'user:view';

    public const CreateUser = 'user:create';

    public const UpdateUser = 'user:update';

    public const ReplaceUser = 'user:replace';

    public const DeleteUser = 'user:delete';

    /**
     * Administrators act on anything, proponents on their own proposals, and scorers only read through the API
     * (they grade in the web app).
     *
     * @return list<string>
     */
    public static function getAbilities(User $user): array
    {
        return match ($user->role) {
            Role::Admin => [
                self::CreateProposal,
                self::UpdateProposal,
                self::ReplaceProposal,
                self::DeleteProposal,
                self::ViewUsers,
                self::CreateUser,
                self::UpdateUser,
                self::ReplaceUser,
                self::DeleteUser,
            ],
            Role::Sender => [
                self::CreateOwnProposal,
                self::UpdateOwnProposal,
                self::ReplaceOwnProposal,
                self::DeleteOwnProposal,
            ],
            default => [],
        };
    }
}
