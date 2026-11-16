<?php

namespace App\Support;

use App\Models\User;
use App\Notifications\TwoFactorCodeNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Two-factor sign-in by e-mail (Admin → Settings → Login security). After the password is accepted, a one-time
 * 6-digit code is e-mailed and the sign-in waits in a "challenge" until the code comes back.
 *
 * A challenge lives in the cache under a random id: the React app keeps the id in its server-side session, API
 * clients get it in the login response. Only an HMAC of the code is stored, a challenge allows MAX_ATTEMPTS
 * wrong codes, and it expires after CODE_TTL_SECONDS; then the password has to be entered again.
 */
class TwoFactorChallenge
{
    public const CODE_TTL_SECONDS = 600;

    public const MAX_ATTEMPTS = 5;

    public const RESEND_COOLDOWN_SECONDS = 60;

    public const MAX_SENDS = 5;

    public const EXPIRED_MESSAGE = 'Your sign-in expired. Please sign in again.';

    public static function enabled(): bool
    {
        return (bool) Settings::get('two_factor_enabled');
    }

    /**
     * E-mail a code to the user and return the new challenge's id.
     *
     * @throws ValidationException when the e-mail cannot be sent
     */
    public function start(User $user, bool $remember = false): string
    {
        $id = Str::random(40);
        $this->sendCode($id, ['user_id' => $user->id, 'remember' => $remember, 'attempts' => 0, 'sends' => 0], $user);

        return $id;
    }

    /**
     * Check a code. Returns the user on success and ends the challenge, so a code works once.
     *
     * @throws ValidationException
     */
    public function verify(?string $id, string $code): User
    {
        return Cache::lock("two-factor-lock:{$id}", 10)->block(5, function () use ($id, $code) {
            $challenge = $this->find($id);
            $user = User::find($challenge['user_id']);

            if ($user === null || ! $user->is_active) {
                $this->forget($id);
                throw $this->invalid(self::EXPIRED_MESSAGE);
            }

            if (! hash_equals($challenge['code_hash'], $this->hash($code))) {
                $challenge['attempts']++;
                $left = self::MAX_ATTEMPTS - $challenge['attempts'];
                Audit::log('two_factor_failed', "Wrong sign-in code for {$user->email}", userId: $user->id);

                if ($left <= 0) {
                    $this->forget($id);
                    throw $this->invalid('Too many wrong codes. Please sign in again.');
                }

                Cache::put($this->key($id), $challenge, $challenge['expires_at']);
                throw $this->invalid('Wrong code. '.trans_choice(':count try left.|:count tries left.', $left));
            }

            $this->forget($id);

            return $user;
        });
    }

    /**
     * E-mail a fresh code for the same challenge (the old code stops working).
     *
     * @throws ValidationException
     */
    public function resend(?string $id): void
    {
        $challenge = $this->find($id);
        $wait = $challenge['sent_at'] + self::RESEND_COOLDOWN_SECONDS - now()->getTimestamp();

        if ($wait > 0) {
            abort(429, "Please wait {$wait} seconds before asking for a new code.", ['Retry-After' => $wait]);
        }

        if ($challenge['sends'] >= self::MAX_SENDS) {
            $this->forget($id);
            throw $this->invalid(self::EXPIRED_MESSAGE);
        }

        $this->sendCode($id, $challenge, User::findOrFail($challenge['user_id']));
    }

    /**
     * Whether the user asked to be remembered on the password step.
     */
    public function remember(?string $id): bool
    {
        return (bool) ($this->find($id)['remember'] ?? false);
    }

    /**
     * "ju***********@example.com": enough to recognise the address without revealing it.
     */
    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return Str::mask($local, '*', 2).'@'.$domain;
    }

    /**
     * @param  array<string, mixed>  $challenge
     *
     * @throws ValidationException
     */
    private function sendCode(string $id, array $challenge, User $user): void
    {
        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        $challenge = array_merge($challenge, [
            'code_hash' => $this->hash($code),
            'attempts' => 0,
            'sends' => $challenge['sends'] + 1,
            'sent_at' => now()->getTimestamp(),
            'expires_at' => now()->addSeconds(self::CODE_TTL_SECONDS),
        ]);

        try {
            $user->notify(new TwoFactorCodeNotification($code));
        } catch (Throwable $e) {
            Log::error('Could not e-mail a sign-in code.', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            $this->forget($id);

            throw ValidationException::withMessages([
                'email' => 'We could not e-mail your sign-in code. Please try again later or contact the administrator.',
            ]);
        }

        Cache::put($this->key($id), $challenge, $challenge['expires_at']);
        Audit::log('two_factor_sent', 'Sign-in code e-mailed to '.self::maskEmail($user->email), userId: $user->id);
    }

    /**
     * @return array{user_id: int, remember: bool, attempts: int, sends: int, code_hash: string, sent_at: int, expires_at: \DateTimeInterface}
     *
     * @throws ValidationException
     */
    private function find(?string $id): array
    {
        $challenge = $id !== null ? Cache::get($this->key($id)) : null;

        if (! is_array($challenge)) {
            throw $this->invalid(self::EXPIRED_MESSAGE);
        }

        return $challenge;
    }

    private function forget(?string $id): void
    {
        if ($id !== null) {
            Cache::forget($this->key($id));
        }
    }

    private function key(string $id): string
    {
        return 'two-factor:'.hash('sha256', $id);
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', trim($code), (string) config('app.key'));
    }

    private function invalid(string $message): ValidationException
    {
        return ValidationException::withMessages(['code' => $message]);
    }
}
