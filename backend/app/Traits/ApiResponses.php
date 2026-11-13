<?php

namespace App\Traits;

use Illuminate\Http\JsonResponse;

/**
 * JSON helpers for the versioned API (/api/v1). Successful responses have the keys data, message and status; every
 * error, whether a controller returns it or App\Exceptions\ApiExceptionHandler builds it from an exception, has one
 * standard shape: {"errors": [{"status": 422, "message": "...", "source": "data.attributes.title"}]}.
 */
trait ApiResponses
{
    /**
     * 200 OK with a message and optional data.
     */
    protected function ok(string $message, mixed $data = null): JsonResponse
    {
        return $this->success($message, $data, 200);
    }

    protected function success(string $message, mixed $data = null, int $statusCode = 200): JsonResponse
    {
        return response()->json([
            'data' => $data,
            'message' => $message,
            'status' => $statusCode,
        ], $statusCode);
    }

    /**
     * An error in the standard format: one message (with its status and an optional source), or a list of error
     * objects. The HTTP status of the response is the status of the first error.
     *
     * @param  string|list<array{status: int, message: string, source: string}>  $errors
     */
    protected function error(string|array $errors, int $statusCode = 400, string $source = ''): JsonResponse
    {
        if (is_string($errors)) {
            $errors = [['status' => $statusCode, 'message' => $errors, 'source' => $source]];
        }

        $status = $errors[0]['status'] ?? 500;
        if ($status < 100 || $status > 599) {
            $status = 500;
        }

        return response()->json(['errors' => $errors], $status);
    }

    /**
     * 403 Forbidden: the user is signed in (unlike 401) but not allowed to do this.
     */
    protected function notAuthorized(string $message): JsonResponse
    {
        return $this->error($message, 403);
    }
}
