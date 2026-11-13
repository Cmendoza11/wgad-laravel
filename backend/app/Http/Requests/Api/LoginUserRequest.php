<?php

namespace App\Http\Requests\Api;

use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * POST /api/v1/auth/login. Same rules, per-account lockout and failed-login logging as the session login
 * (LoginRequest); the difference is that it answers with a signed JWT instead of a session cookie.
 */
class LoginUserRequest extends LoginRequest
{
    /**
     * @throws ValidationException
     */
    public function issueToken(): string
    {
        return Auth::guard('api')->login($this->validateCredentials());
    }
}
