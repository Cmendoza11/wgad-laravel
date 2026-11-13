<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use App\Support\Audit;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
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
     * Sign the user in to the session (the React app).
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        Auth::guard('web')->login($this->validateCredentials(), $this->boolean('remember'));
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
            RateLimiter::hit($this->throttleKey(), 15 * 60);
            Audit::log('login_failed', 'Failed login for '.$this->string('email'));

            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        /** @var User $user */
        $user = $guard->getLastAttempted();
        if (! $user->is_active) {
            throw ValidationException::withMessages([
                'email' => 'Your account is awaiting approval by the administrator.',
            ]);
        }

        RateLimiter::clear($this->throttleKey());

        return $user;
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));
        Audit::log('login_locked_out', 'Too many failed logins for '.$this->string('email'));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => __('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }
}
