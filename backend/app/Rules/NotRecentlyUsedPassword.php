<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Hash;

/**
 * A new password must differ from the account's current password and its last few previous ones (User::PASSWORD_HISTORY).
 */
class NotRecentlyUsedPassword implements ValidationRule
{
    public function __construct(private User $user) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $recentHashes = $this->user->passwordHistories()
            ->latest('id')
            ->limit(User::PASSWORD_HISTORY)
            ->pluck('password')
            ->prepend($this->user->password);

        if ($recentHashes->contains(fn (string $hash) => Hash::check((string) $value, $hash))) {
            $fail('Choose a password you have not used recently.');
        }
    }
}
