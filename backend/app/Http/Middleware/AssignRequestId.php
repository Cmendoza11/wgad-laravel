<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every request its own ID for tracing. The ID is put in Laravel's Context, so it is stored with every audit
 * entry and error log the request writes, added to the server log lines, and carried into any queued job the request
 * starts. It is returned as the X-Request-Id header, so a user who sees an error can quote it as the reference.
 *
 * The ID is always generated here: a value sent by the client is never trusted, so nobody can tie their actions to
 * someone else's request.
 */
class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = (string) Str::uuid();
        Context::add('request_id', $id);

        $response = $next($request);
        $response->headers->set('X-Request-Id', $id);

        return $response;
    }
}
