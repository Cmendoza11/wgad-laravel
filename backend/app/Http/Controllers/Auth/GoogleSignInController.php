<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GoogleRegisterRequest;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

/**
 * Sign in with Google (OAuth 2.0 / OpenID Connect through Laravel Socialite).
 *
 * The browser goes to Google and back to /auth/google/callback on the React app's address (Vite forwards /auth to
 * Laravel in development; in production both share one address), so the session cookie is the app's own. Socialite
 * checks the OAuth "state" against the session, which stops forged callbacks (CSRF).
 *
 * - Google must say the e-mail is verified; only then may it match an account by e-mail.
 * - A known, approved account is signed in (and linked to that Google account the first time).
 * - An unknown e-mail goes to a short sign-up step (role, office, consent) and then waits for admin approval;
 *   approval e-mails a one-time password, and the first sign-in (password or Google) sets the user's own password.
 */
class GoogleSignInController extends Controller
{
    public const SIGN_UP_SESSION_KEY = 'google.sign_up';

    /** How long the Google profile waits in the session for the sign-up step. */
    private const SIGN_UP_MINUTES = 15;

    public static function configured(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    /**
     * GET /auth/google/redirect: off to Google's account chooser.
     */
    public function redirect(): SymfonyRedirect
    {
        abort_unless(self::configured(), 404);

        return Socialite::driver('google')
            ->scopes(['openid', 'email', 'profile'])
            ->with(['prompt' => 'select_account'])
            ->redirect();
    }

    /**
     * GET /auth/google/callback: Google sends the browser back here with a one-time authorization code.
     */
    public function callback(Request $request): RedirectResponse
    {
        abort_unless(self::configured(), 404);

        try {
            $google = Socialite::driver('google')->user();
        } catch (Throwable $e) {
            // Cancelled on Google's page, an expired or forged "state", or Google could not be reached.
            Log::warning('Google sign-in failed.', ['error' => $e->getMessage()]);

            return $this->backToLogin('failed');
        }

        $email = Str::lower((string) $google->getEmail());
        if ($email === '' || ! filter_var($google->user['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            Audit::log('google_login_refused', "Unverified Google e-mail {$email}");

            return $this->backToLogin('unverified');
        }

        $user = User::withTrashed()->where('google_id', $google->getId())->first() ?? User::withTrashed()->where('email', $email)->first();

        if ($user?->trashed()) {
            Audit::log('google_login_refused', "{$email} belongs to a deleted account", userId: $user->id);

            return $this->backToLogin('removed');
        }

        if ($user === null) {
            $request->session()->put(self::SIGN_UP_SESSION_KEY, [
                'google_id' => (string) $google->getId(),
                'name' => (string) ($google->getName() ?: Str::before($email, '@')),
                'email' => $email,
                'expires_at' => now()->addMinutes(self::SIGN_UP_MINUTES)->getTimestamp(),
            ]);

            return redirect()->away($this->frontend('/register/google'));
        }

        if ($user->google_id !== null && $user->google_id !== (string) $google->getId()) {
            Audit::log('google_login_refused', "{$email} is linked to a different Google account", userId: $user->id);

            return $this->backToLogin('mismatch');
        }

        if ($user->google_id === null) {
            $user->forceFill(['google_id' => (string) $google->getId()])->save();
            Audit::log('google_linked', "Google account linked to {$user->email}", userId: $user->id);
        }

        if (! $user->is_active) {
            return $this->backToLogin('pending');
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();
        Audit::log('user_login', 'Signed in with Google', userId: $user->id);

        return redirect()->away($this->frontend('/'));
    }

    /**
     * GET /api/v1/register/google: the Google name and e-mail for the sign-up step.
     */
    public function profile(Request $request): JsonResponse
    {
        $profile = self::pendingSignUp($request);
        abort_if($profile === null, 404, 'No Google sign-in is waiting. Please continue with Google again.');

        return response()->json(['name' => $profile['name'], 'email' => $profile['email']]);
    }

    /**
     * POST /api/v1/register/google: create the (inactive) account linked to the Google account.
     */
    public function register(GoogleRegisterRequest $request): JsonResponse
    {
        $request->register();

        return response()->json([
            'message' => 'Registration submitted. Once an administrator approves your account, a one-time password is e-mailed to you. You can also sign in with Google.',
        ], 201);
    }

    /**
     * The Google profile waiting for the sign-up step, or null when there is none or it has expired.
     *
     * @return array{google_id: string, name: string, email: string, expires_at: int}|null
     */
    public static function pendingSignUp(Request $request): ?array
    {
        $profile = $request->session()->get(self::SIGN_UP_SESSION_KEY);

        return is_array($profile) && ($profile['expires_at'] ?? 0) > now()->getTimestamp() ? $profile : null;
    }

    private function backToLogin(string $reason): RedirectResponse
    {
        return redirect()->away($this->frontend('/login?google='.$reason));
    }

    private function frontend(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/').$path;
    }
}
