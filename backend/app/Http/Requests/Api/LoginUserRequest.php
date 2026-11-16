<?php

namespace App\Http\Requests\Api;

use App\Http\Requests\Auth\LoginRequest;

/**
 * POST /api/v1/auth/login. Same rules, per-account lockout and failed-login logging as the session login
 * (LoginRequest); the difference is that the controller answers with a signed JWT instead of a session cookie.
 */
class LoginUserRequest extends LoginRequest {}
