<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\LoginUserRequest;
use App\Http\Requests\Api\RegisterUserRequest;
use App\Models\User;
use App\Support\Audit;
use App\Support\TwoFactorChallenge;
use App\Traits\ApiResponses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * @group Authentication
 *
 * Register, log in, read the signed-in user, refresh and log out.
 *
 * Token authentication for the REST API. The API is stateless: after login the client sends the JWT back as
 * "Authorization: Bearer <token>" on every request. Logout and refresh put the old token on the blacklist.
 */
class AuthController extends Controller
{
    use ApiResponses;

    /**
     * Register
     *
     * POST /api/v1/auth/register. Unlike a plain sign-up, no token and no password: when an administrator
     * approves the account, a one-time password is e-mailed, and the first sign-in must replace it (the same rule
     * as the web registration form). Until then only /auth/me, /auth/refresh and /auth/logout answer.
     *
     * @unauthenticated
     */
    public function register(RegisterUserRequest $request): JsonResponse
    {
        $user = $request->register();

        return $this->success('Registration submitted. Once an administrator approves your account, a one-time password is e-mailed to you.', [
            'id' => $user->id,
            'email' => $user->email,
        ], 201);
    }

    /**
     * Log in
     *
     * POST /api/v1/auth/login: 401 for wrong credentials or an unapproved account. Too many wrong passwords lock
     * the account's sign-in from that address (Admin → Settings): 429 with a Retry-After header.
     *
     * When two-factor sign-in is on, no token is returned yet: the answer is 202 with a challenge_id, and a 6-digit
     * code is e-mailed. Send both to POST /api/v1/auth/login/verify to get the token.
     *
     * @unauthenticated
     */
    public function login(LoginUserRequest $request, TwoFactorChallenge $twoFactor): JsonResponse
    {
        try {
            $user = $request->validateCredentials();
        } catch (ValidationException $e) {
            // LoginRequest marks a locked account with 429; every other refusal is a plain 401.
            return $e->status === 429
                ? $this->error($e->getMessage(), 429)->header('Retry-After', (string) $request->lockoutSeconds())
                : $this->error($e->getMessage(), 401);
        }

        if (TwoFactorChallenge::enabled()) {
            return $this->success('A sign-in code has been e-mailed. Send it to /api/v1/auth/login/verify.', [
                'two_factor_required' => true,
                'challenge_id' => $twoFactor->start($user),
                'email' => TwoFactorChallenge::maskEmail($user->email),
                'expires_in' => TwoFactorChallenge::CODE_TTL_SECONDS,
            ], 202);
        }

        return $this->issueToken($user);
    }

    /**
     * Verify sign-in code
     *
     * POST /api/v1/auth/login/verify: the challenge_id from the login answer and the 6-digit code from the e-mail.
     * Five wrong codes or 10 minutes end the challenge; log in again for a new one.
     *
     * @unauthenticated
     */
    public function verifyTwoFactor(Request $request, TwoFactorChallenge $twoFactor): JsonResponse
    {
        $request->validate([
            'challenge_id' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:10'],
        ]);

        return $this->issueToken($twoFactor->verify($request->string('challenge_id'), $request->string('code')));
    }

    private function issueToken(User $user): JsonResponse
    {
        $token = Auth::guard('api')->login($user);
        Audit::log('user_login', 'Successful API login', userId: $user->id);

        return $this->ok('Login successful', $this->formatToken($token));
    }

    /**
     * Signed-in user
     *
     * GET /api/v1/auth/me: the user that owns the Bearer token.
     */
    public function me(): JsonResponse
    {
        return $this->ok('User retrieved', Auth::guard('api')->user());
    }

    /**
     * Refresh the token
     *
     * POST /api/v1/auth/refresh: blacklists the current token and returns a new one.
     */
    public function refresh(): JsonResponse
    {
        return $this->ok('Token refreshed', $this->formatToken(Auth::guard('api')->refresh()));
    }

    /**
     * Log out
     *
     * POST /api/v1/auth/logout: blacklists the token so it can never be used again.
     */
    public function logout(): JsonResponse
    {
        Audit::log('user_logout', 'API token revoked');
        Auth::guard('api')->logout();

        return $this->ok('Successfully logged out');
    }

    /**
     * The OAuth 2.0 style token payload: the token, how to send it, and its lifetime in seconds.
     *
     * @return array{access_token: string, token_type: string, expires_in: int}
     */
    protected function formatToken(string $token): array
    {
        return [
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_in' => Auth::guard('api')->factory()->getTTL() * 60,
        ];
    }
}
