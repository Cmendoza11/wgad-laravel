<?php

namespace App\Http\Requests\Api;

use App\Http\Controllers\Auth\GoogleSignInController;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * POST /api/v1/register/google: finishing sign-up after "Continue with Google" found no account. Name and e-mail come
 * from the verified Google profile kept in the session (never from the form); the user only picks a role, an office
 * and gives consent. The account waits for approval like any other; approval e-mails a one-time password to that
 * Google-verified address, and the user can sign in with it or with Google, then sets their own password.
 */
class GoogleRegisterRequest extends RegisterUserRequest
{
    protected function prepareForValidation(): void
    {
        $profile = GoogleSignInController::pendingSignUp($this);

        if ($profile === null) {
            throw ValidationException::withMessages(['email' => 'Your Google sign-in expired. Please continue with Google again.']);
        }

        $this->merge(['name' => $profile['name'], 'email' => $profile['email']]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function register(array $attributes = []): User
    {
        $profile = GoogleSignInController::pendingSignUp($this);
        // Like every sign-up, approval e-mails a one-time password and the first sign-in sets the user's own
        // password; the Google link means the e-mail address is verified and Google sign-in also works.
        $user = parent::register(['google_id' => $profile['google_id'], ...$attributes]);
        $this->session()->forget(GoogleSignInController::SIGN_UP_SESSION_KEY);

        return $user;
    }
}
