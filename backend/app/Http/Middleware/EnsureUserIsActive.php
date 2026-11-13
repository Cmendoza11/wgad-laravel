<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out users whose account was deactivated after they logged in.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && ! $request->user()->is_active) {
            // A REST API client: revoke its JWT. The session (React app) is signed out either way.
            if (Auth::getDefaultDriver() === 'api') {
                Auth::guard('api')->logout();
            }
            Auth::guard('web')->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return response()->json(['message' => 'Your account is not active. Please contact the administrator.'], 401);
        }

        return $next($request);
    }
}
