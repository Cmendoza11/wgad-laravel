<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ErrorLog;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Admin → Error Logs: unhandled server errors and failed background jobs (see App\Support\ErrorRecorder).
 * Read, trace to the same request's audit entries, and mark resolved or reopen.
 */
class ErrorLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = array_filter($request->validate([
            'status' => ['nullable', 'in:open,resolved,all'],
            'source' => ['nullable', 'in:web,background'],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]), fn ($value) => $value !== null && $value !== '');
        $filters['status'] ??= 'open';

        return response()->json([
            'errors' => $this->query($filters)
                ->with(['user:id,name,email,role', 'resolver:id,name'])
                ->paginate(25)
                ->withQueryString(),
            'filters' => (object) $filters,
            'counts' => [
                'open' => ErrorLog::query()->whereNull('resolved_at')->count(),
                'resolved' => ErrorLog::query()->whereNotNull('resolved_at')->count(),
                'today' => ErrorLog::query()->where('last_seen_at', '>=', today())->count(),
            ],
        ]);
    }

    /**
     * One error with its stack trace and the audit entries written by the same request.
     */
    public function show(ErrorLog $errorLog): JsonResponse
    {
        $errorLog->load(['user:id,name,email,role', 'resolver:id,name'])->makeVisible('trace');

        return response()->json([
            'error' => $errorLog,
            'relatedActivity' => $errorLog->request_id === null ? [] : AuditLog::query()
                ->with('user:id,name')
                ->where('request_id', $errorLog->request_id)
                ->oldest('id')
                ->limit(50)
                ->get(),
        ]);
    }

    public function resolve(Request $request, ErrorLog $errorLog): JsonResponse
    {
        if ($errorLog->resolved_at === null) {
            $errorLog->forceFill(['resolved_at' => now(), 'resolved_by' => $request->user()->id])->save();
            Audit::log('error_resolved', 'Error #'.$errorLog->id.' marked resolved: '.$this->summary($errorLog));
        }

        return response()->json(['message' => 'Marked as resolved.', 'error' => $errorLog->load('resolver:id,name')]);
    }

    public function reopen(ErrorLog $errorLog): JsonResponse
    {
        if ($errorLog->resolved_at !== null) {
            $errorLog->forceFill(['resolved_at' => null, 'resolved_by' => null])->save();
            Audit::log('error_reopened', 'Error #'.$errorLog->id.' reopened: '.$this->summary($errorLog));
        }

        return response()->json(['message' => 'Reopened.', 'error' => $errorLog]);
    }

    /**
     * @param  array<string, string>  $filters
     * @return Builder<ErrorLog>
     */
    private function query(array $filters): Builder
    {
        return ErrorLog::query()
            ->when($filters['status'] === 'open', fn ($q) => $q->whereNull('resolved_at'))
            ->when($filters['status'] === 'resolved', fn ($q) => $q->whereNotNull('resolved_at'))
            ->when($filters['source'] ?? null, fn ($q, $s) => $q->where('source', $s))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q
                ->where('message', 'like', "%{$s}%")
                ->orWhere('exception', 'like', "%{$s}%")
                ->orWhere('url', 'like', "%{$s}%")
                ->orWhere('route', 'like', "%{$s}%")
                // The reference a user quotes is the start of the request ID.
                ->orWhere('request_id', 'like', "{$s}%")))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('last_seen_at', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('last_seen_at', '<', date('Y-m-d', strtotime($d.' +1 day'))))
            ->latest('last_seen_at')
            ->latest('id');
    }

    private function summary(ErrorLog $errorLog): string
    {
        return class_basename($errorLog->exception).' — '.Str::limit($errorLog->message, 150);
    }
}
