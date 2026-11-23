<?php

namespace App\Exceptions;

use App\Traits\ApiResponses;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Turns every exception raised under /api/v1 into the standard error format, so API clients handle all errors with
 * one piece of code. A map from exception class to a small builder method decides the status, message and source;
 * anything else becomes a generic error. Stack traces, file names and SQL never leave the server unless APP_DEBUG
 * is on (and production forces it off).
 */
class ApiExceptionHandler
{
    use ApiResponses;

    /**
     * @var array<class-string<Throwable>, string>
     */
    private array $handlers = [
        ValidationException::class => 'handleValidation',
        AuthenticationException::class => 'handleAuthentication',
        NotFoundHttpException::class => 'handleNotFound',
    ];

    /**
     * Registered in bootstrap/app.php. Returns null for requests outside /api/v1, and for the web app's own endpoints
     * (routes/api.php, also under /api/v1), which keep Laravel's own format because the React app relies on it.
     * The public REST API's routes are named api.v1.*; a URL that matches no route gets the standard format too.
     */
    public function __invoke(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/v1', 'api/v1/*') || self::isWebAppRoute($request)) {
            return null;
        }

        foreach ($this->handlers as $class => $method) {
            if ($e instanceof $class) {
                return $this->error($this->$method($e));
            }
        }

        return $this->error($this->handleGeneric($e));
    }

    /**
     * A named route that is not part of the public REST API: one of the React app's endpoints.
     */
    private static function isWebAppRoute(Request $request): bool
    {
        $name = $request->route()?->getName();

        return is_string($name) && ! str_starts_with($name, 'api.v1.');
    }

    /**
     * 422: one error object per failed rule, with the field that failed as the source.
     *
     * @return list<array{status: int, message: string, source: string}>
     */
    private function handleValidation(ValidationException $e): array
    {
        $errors = [];
        foreach ($e->errors() as $field => $messages) {
            foreach ($messages as $message) {
                $errors[] = ['status' => 422, 'message' => $message, 'source' => $field];
            }
        }

        return $errors;
    }

    /**
     * @return list<array{status: int, message: string, source: string}>
     */
    private function handleAuthentication(AuthenticationException $e): array
    {
        return [['status' => 401, 'message' => 'Unauthenticated.', 'source' => '']];
    }

    /**
     * 404 for an unknown record (route model binding) or an unknown URL.
     *
     * @return list<array{status: int, message: string, source: string}>
     */
    private function handleNotFound(NotFoundHttpException $e): array
    {
        $previous = $e->getPrevious();

        if ($previous instanceof ModelNotFoundException) {
            return [['status' => 404, 'message' => 'The resource cannot be found.', 'source' => class_basename($previous->getModel())]];
        }

        return [['status' => 404, 'message' => 'The URL does not exist.', 'source' => 'Route']];
    }

    /**
     * Any other exception: the status it carries (403, 405, 409, 429 ...) or 500. A 500 never shows its real
     * message unless debugging is on, because it may contain internal details.
     *
     * @return list<array{status: int, message: string, source: string}>
     */
    private function handleGeneric(Throwable $e): array
    {
        $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
        $debug = (bool) config('app.debug');

        $message = $status >= 500 && ! $debug
            ? 'Server error. Please try again later.'
            : ($e->getMessage() !== '' ? $e->getMessage() : (Response::$statusTexts[$status] ?? 'Error'));

        return [[
            'status' => $status,
            'message' => $message,
            'source' => $debug ? basename($e->getFile()).':'.$e->getLine() : '',
        ]];
    }
}
