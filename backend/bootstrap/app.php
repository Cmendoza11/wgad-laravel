<?php

use App\Exceptions\ApiExceptionHandler;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnsurePasswordIsSet;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\SecurityHeaders;
use App\Support\Audit;
use App\Support\ErrorRecorder;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        // Every API route is versioned: the web app's endpoints (routes/api.php, Sanctum session) and the public
        // REST API (routes/api_v1.php, JWT) both live under /api/v1.
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // The versioned REST API: every version has its own route file and URL prefix.
        then: function () {
            Route::middleware('api')
                ->prefix('api/v1')
                ->name('api.v1.')
                ->group(base_path('routes/api_v1.php'));

            // A future version is registered the same way:
            // Route::middleware('api')->prefix('api/v2')->name('api.v2.')->group(base_path('routes/api_v2.php'));

            // Old unversioned paths (/api/...) only forward to /api/v1/... with a 307, which keeps the method and body,
            // so a browser tab opened before the move keeps working. No endpoint lives outside /api/v1.
            Route::any('api/{path}', fn (Request $request, string $path) => redirect(
                '/api/v1/'.$path.($request->server('QUERY_STRING') ? '?'.$request->server('QUERY_STRING') : ''),
                307,
            ))->where('path', '(?!v1(/|$)).+')->middleware('api')->name('api.unversioned-redirect');
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        // First of all: an ID for tracing this request through audit entries, error logs and server logs.
        $middleware->prepend(AssignRequestId::class);
        // The React frontend authenticates with Sanctum's cookie-based SPA session.
        $middleware->statefulApi();
        // Every API route is rate limited (the "api" limiter in AppServiceProvider).
        $middleware->throttleApi();
        $middleware->append(SecurityHeaders::class);

        $middleware->alias([
            'role' => EnsureRole::class,
            'active' => EnsureUserIsActive::class,
            'password.set' => EnsurePasswordIsSet::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Every error Laravel reports (unhandled 500s, failed jobs) also goes to the admin's Error Logs page.
        // 4xx responses (validation, 401, 403, 404, 429) are not reported, so they never land there.
        $exceptions->report(function (Throwable $e) {
            app(ErrorRecorder::class)->record($e);
        });

        // Errors from the API are always JSON (401, 403, 404, 422 validation errors, ...).
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        // Record every blocked attempt to reach something the user may not (403), e.g. another person's proposal
        // opened by changing the ID in the URL. Returning nothing keeps Laravel's normal 403 response.
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() === 403) {
                Audit::log('access_denied', $request->method().' '.$request->path());
            }

            // Record hitting a rate limit (brute force, flooding), but only once per address and path per minute:
            // during a flood, one row per blocked request would turn the audit log itself into the target.
            if ($e->getStatusCode() === 429) {
                $target = $request->method().' '.$request->path();
                if (Cache::add('audit:rate-limited:'.sha1($request->ip().'|'.$target), true, 60)) {
                    Audit::log('rate_limited', $target);
                }
            }
        });

        // The REST API (/api/v1) answers every error in one standard format: {"errors": [{status, message, source}]}.
        $exceptions->render(fn (Throwable $e, Request $request) => (new ApiExceptionHandler)($e, $request));
    })->create();
