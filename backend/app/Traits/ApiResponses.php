<?php

namespace App\Traits;

use Illuminate\Http\JsonResponse;

/**
 * JSON helpers for the versioned API (/api/v1): every response has the same keys, data, message and status,
 * where status repeats the HTTP status code so clients can read it from the body too.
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

    protected function error(string $message, int $statusCode): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'status' => $statusCode,
        ], $statusCode);
    }

    /**
     * 403 Forbidden: the user is signed in (unlike 401) but not allowed to do this.
     */
    protected function notAuthorized(string $message): JsonResponse
    {
        return $this->error($message, 403);
    }
}
