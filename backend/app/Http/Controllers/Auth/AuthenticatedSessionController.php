<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Controllers\NotificationController;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\Gad\ScorerAssignment;
use App\Support\Audit;
use App\Support\Settings;
use App\Support\TwoFactorChallenge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class AuthenticatedSessionController extends Controller
{
    private const CHALLENGE_SESSION_KEY = 'login.two_factor_challenge';

    /**
     * The signed-in user and their latest notifications (the frontend's session bootstrap).
     */
    public function show(Request $request): JsonResponse
    {
        return response()->json(self::payload($request->user()));
    }

    /**
     * Step 1: e-mail and password. With two-factor sign-in on, the account is not signed in yet: a code is
     * e-mailed and the challenge id is kept in this (still anonymous) session for step 2.
     */
    public function store(LoginRequest $request, TwoFactorChallenge $twoFactor): JsonResponse
    {
        $user = $request->validateCredentials();

        if (TwoFactorChallenge::enabled()) {
            $request->session()->put(self::CHALLENGE_SESSION_KEY, $twoFactor->start($user, $request->boolean('remember')));

            return response()->json([
                'two_factor' => true,
                'email' => TwoFactorChallenge::maskEmail($user->email),
                'expires_in' => TwoFactorChallenge::CODE_TTL_SECONDS,
            ]);
        }

        return $this->signIn($request, $user, $request->boolean('remember'));
    }

    /**
     * Step 2 (two-factor sign-in on): the code from the e-mail.
     */
    public function verifyTwoFactor(Request $request, TwoFactorChallenge $twoFactor): JsonResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:10']]);
        $challenge = $request->session()->get(self::CHALLENGE_SESSION_KEY);

        $remember = $twoFactor->remember($challenge);
        $user = $twoFactor->verify($challenge, $request->string('code'));
        $request->session()->forget(self::CHALLENGE_SESSION_KEY);

        return $this->signIn($request, $user, $remember);
    }

    /**
     * Step 2: e-mail a new code (at most once a minute).
     */
    public function resendTwoFactor(Request $request, TwoFactorChallenge $twoFactor): JsonResponse
    {
        $twoFactor->resend($request->session()->get(self::CHALLENGE_SESSION_KEY));

        return response()->json(['message' => 'A new code has been sent.', 'expires_in' => TwoFactorChallenge::CODE_TTL_SECONDS]);
    }

    /**
     * Start the session: a new session id (against session fixation), then the user's payload.
     */
    private function signIn(Request $request, User $user, bool $remember): JsonResponse
    {
        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate();

        $user->forceFill(['last_login_at' => now()])->save();
        Audit::log('user_login', 'Successful login');

        return response()->json(self::payload($user));
    }

    public function destroy(Request $request): Response
    {
        Audit::log('user_logout');
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    /**
     * @return array{user: User, notifications: array{unread: int, by_path: array<string, int>, items: mixed}}
     */
    public static function payload(User $user): array
    {
        return [
            'user' => [
                ...$user->toArray(),
                'is_main_scorer' => (bool) ScorerAssignment::mainScorer()?->is($user),
                // Guided tours: which ones this user finished or skipped, and whether new ones start by themselves.
                'walkthrough' => [
                    'completed' => $user->walkthrough_completed ?? [],
                    'auto_start' => (bool) Settings::get('walkthrough_enabled'),
                ],
            ],
            'notifications' => [
                'unread' => $user->unreadNotifications()->count(),
                // Unread notifications per page they link to, for the badges in the sidebar.
                'by_path' => NotificationController::unreadByPath($user),
                'items' => $user->notifications()->latest()->limit(8)->get()->map(fn ($n) => [
                    'id' => $n->id,
                    'title' => $n->data['title'] ?? '',
                    'message' => $n->data['message'] ?? '',
                    'url' => $n->data['url'] ?? null,
                    'read' => $n->read_at !== null,
                    'created_at' => $n->created_at?->toIso8601String(),
                ]),
            ],
        ];
    }
}
