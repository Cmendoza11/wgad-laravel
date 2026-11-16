<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use App\Support\Audit;
use App\Support\OneTimePassword;
use App\Support\Settings;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /** Failed attempts older than this no longer count towards the lock. */
    private const FAILED_ATTEMPTS_WINDOW_SECONDS = 15 * 60;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * The throttled credential check shared by the session login and the API token login (Api\LoginUserRequest):
     * returns the account once the e-mail and password match and an administrator has approved it.
     *
     * @throws ValidationException
     */
    public function validateCredentials(): User
    {
        $this->ensureIsNotRateLimited();

        $guard = Auth::guard('web');
        if (! $guard->validate($this->only('email', 'password'))) {
            Audit::log('login_failed', 'Failed login for '.$this->string('email'));

            if (! self::lockoutEnabled()) {
                throw ValidationException::withMessages(['email' => 'Invalid email or password.']);
            }

            RateLimiter::hit($this->throttleKey(), self::FAILED_ATTEMPTS_WINDOW_SECONDS);
            $attemptsLeft = RateLimiter::remaining($this->throttleKey(), self::maxFailedAttempts());
            if ($attemptsLeft === 0) {
                $this->lockOut();
            }

            throw ValidationException::withMessages([
                'email' => 'Invalid email or password. '.trans_choice(':count attempt left.|:count attempts left.', $attemptsLeft),
            ]);
        }

        /** @var User $user */
        $user = $guard->getLastAttempted();
        if (! $user->is_active) {
            throw ValidationException::withMessages([
                'email' => 'Your account is awaiting approval by the administrator.',
            ]);
        }

        if (OneTimePassword::expired($user)) {
            throw ValidationException::withMessages([
                'email' => 'Your one-time password has expired. Ask the administrator to send a new one.',
            ]);
        }

        RateLimiter::clear($this->throttleKey());

        return $user;
    }

    /**
     * Refuse the attempt while this account is locked on this address, without checking the password.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        // Turning the lockout off in Admin → Settings releases accounts that are locked right now.
        if (self::lockoutEnabled() && RateLimiter::tooManyAttempts($this->lockoutKey(), 1)) {
            $this->refuseWhileLocked();
        }
    }

    /**
     * Seconds until this account can try again from this address (0 when it is not locked).
     */
    public function lockoutSeconds(): int
    {
        return RateLimiter::tooManyAttempts($this->lockoutKey(), 1) ? RateLimiter::availableIn($this->lockoutKey()) : 0;
    }

    /**
     * The last allowed attempt failed: lock for the full lockout duration from now, and start counting afresh
     * once the lock ends.
     *
     * @throws ValidationException
     */
    private function lockOut(): never
    {
        RateLimiter::hit($this->lockoutKey(), self::lockoutDurationSeconds());
        RateLimiter::clear($this->throttleKey());

        $this->refuseWhileLocked();
    }

    /**
     * 429 with the wait time in the message, a Retry-After header and retry_after (seconds) for the sign-in form.
     *
     * @throws ValidationException
     */
    private function refuseWhileLocked(): never
    {
        event(new Lockout($this));
        Audit::log('login_locked_out', 'Too many failed logins for '.$this->string('email'));

        $seconds = $this->lockoutSeconds();
        $message = __('auth.throttle', ['seconds' => $seconds, 'minutes' => ceil($seconds / 60)]);

        $exception = ValidationException::withMessages(['email' => $message])->status(429);
        $exception->response = response()->json(
            ['message' => $message, 'errors' => ['email' => [$message]], 'retry_after' => $seconds],
            429,
            ['Retry-After' => $seconds],
        );

        throw $exception;
    }

    /**
     * Separate from the failed-attempt counter so the lock always lasts the full duration from the last failure.
     */
    private function lockoutKey(): string
    {
        return 'login-lockout:'.$this->throttleKey();
    }

    /**
     * Admin → Settings: whether wrong passwords lock sign-in at all.
     */
    private static function lockoutEnabled(): bool
    {
        return (bool) Settings::get('login_lockout_enabled');
    }

    /**
     * Admin → Settings: wrong passwords allowed for one account from one address before sign-in is locked.
     */
    private static function maxFailedAttempts(): int
    {
        return (int) Settings::get('login_max_attempts');
    }

    /**
     * Admin → Settings: how long sign-in stays locked after the last allowed attempt fails.
     */
    private static function lockoutDurationSeconds(): int
    {
        return (int) Settings::get('login_lockout_minutes') * 60;
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }
}
