<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\LoginUserRequest;
use App\Http\Requests\Api\RegisterUserRequest;
use App\Support\Audit;
use App\Traits\ApiResponses;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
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
     * POST /api/v1/auth/register. Unlike a plain sign-up, no token is returned: an administrator must approve
     * the account first (the same rule as the web registration form).
     *
     * @unauthenticated
     */
    public function register(RegisterUserRequest $request): JsonResponse
    {
        $user = $request->register();

        return $this->success('Registration submitted. You can log in once an administrator approves your account.', [
            'id' => $user->id,
            'email' => $user->email,
        ], 201);
    }

    /**
     * Log in
     *
     * POST /api/v1/auth/login: 401 for wrong credentials or an unapproved account, 429 after too many failures.
     *
     * @unauthenticated
     */
    public function login(LoginUserRequest $request): JsonResponse
    {
        $lockedOut = RateLimiter::tooManyAttempts($request->throttleKey(), 5);

        try {
            $token = $request->issueToken();
        } catch (ValidationException $e) {
            return $this->error($e->getMessage(), $lockedOut ? 429 : 401);
        }

        Audit::log('user_login', 'Successful API login', userId: Auth::guard('api')->id());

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
