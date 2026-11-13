<?php

use App\Exceptions\ApiExceptionHandler;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\SecurityHeaders;
use App\Support\Audit;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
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
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        // The React frontend authenticates with Sanctum's cookie-based SPA session.
        $middleware->statefulApi();
        // Every API route is rate limited (the "api" limiter in AppServiceProvider).
        $middleware->throttleApi();
        $middleware->append(SecurityHeaders::class);

        $middleware->alias([
            'role' => EnsureRole::class,
            'active' => EnsureUserIsActive::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Errors from the API are always JSON (401, 403, 404, 422 validation errors, ...).
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        // Record every blocked attempt to reach something the user may not (403), e.g. another person's proposal
        // opened by changing the ID in the URL. Returning nothing keeps Laravel's normal 403 response.
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() === 403) {
                Audit::log('access_denied', $request->method().' '.$request->path());
            }
        });

        // The REST API (/api/v1) answers every error in one standard format: {"errors": [{status, message, source}]}.
        $exceptions->render(fn (Throwable $e, Request $request) => (new ApiExceptionHandler)($e, $request));
    })->create();
