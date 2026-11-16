<?php

namespace App\Support;

use App\Models\User;
use App\Notifications\OneTimePasswordNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Accounts start without a password of their own. When an administrator approves one, a random one-time password
 * is e-mailed; it signs in once (within VALID_HOURS), and EnsurePasswordIsSet then allows nothing but choosing the
 * user's own password (Auth\FirstPasswordController). Only its bcrypt hash is stored, like any password.
 */
class OneTimePassword
{
    public const VALID_HOURS = 24;

    /**
     * Letters and digits that cannot be mistaken for each other when typed from an e-mail: no 0/O/o, 1/l/I/i.
     * 12 characters from these 54 give about 69 bits of randomness.
     */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';

    private const LENGTH = 12;

    /**
     * Give the account a new one-time password and e-mail it. Returns false when the e-mail could not be sent
     * (the account keeps the new password, so the administrator can simply send another).
     */
    public function issue(User $user): bool
    {
        $password = self::generate();

        $user->forceFill([
            'password' => Hash::make($password),
            'must_change_password' => true,
            'temporary_password_expires_at' => now()->addHours(self::VALID_HOURS),
        ])->save();

        try {
            $user->notify(new OneTimePasswordNotification($password));
        } catch (Throwable $e) {
            Log::error('Could not e-mail a one-time password.', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            Audit::log('one_time_password_failed', "Could not e-mail a one-time password to {$user->email}");

            return false;
        }

        Audit::log('one_time_password_sent', self::mailDelivers()
            ? "One-time password e-mailed to {$user->email}"
            : "One-time password for {$user->email} written to the mail log (e-mail is not set up)");

        return true;
    }

    /**
     * A random password from ALPHABET (random_int is cryptographically secure).
     */
    public static function generate(): string
    {
        $password = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $password .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $password;
    }

    /**
     * Whether mail really leaves the server. With MAIL_MAILER=log (the local default) or array (tests), messages
     * are only written to storage/logs/laravel.log or kept in memory.
     */
    public static function mailDelivers(): bool
    {
        return ! in_array(config('mail.default'), ['log', 'array'], true);
    }

    /**
     * An account that signs in with an expired one-time password is refused (LoginRequest).
     */
    public static function expired(User $user): bool
    {
        return $user->must_change_password
            && $user->temporary_password_expires_at !== null
            && $user->temporary_password_expires_at->isPast();
    }

    /**
     * The user chose their own password (first sign-in, settings page or reset link): the one-time one is over.
     *
     * @return array{must_change_password: false, temporary_password_expires_at: null}
     */
    public static function cleared(): array
    {
        return ['must_change_password' => false, 'temporary_password_expires_at' => null];
    }
}
