<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An account signed in with its one-time password may only choose its own password (and read who it is or sign
 * out): every other API call answers 403 with password_change_required, which sends the React app to that step.
 */
class EnsurePasswordIsSet
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password) {
            return response()->json([
                'message' => 'Choose your own password first.',
                'password_change_required' => true,
            ], 403);
        }

        return $next($request);
    }
}
