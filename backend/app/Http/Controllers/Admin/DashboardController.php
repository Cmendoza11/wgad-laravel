<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ErrorLog;
use App\Services\Gad\ProposalStatistics;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    public function __invoke(ProposalStatistics $statistics): JsonResponse
    {
        return response()->json($statistics->summary() + [
            'openErrors' => ErrorLog::query()->whereNull('resolved_at')->count(),
            'recentActivity' => AuditLog::with('user:id,name')->latest('created_at')->latest('id')->limit(8)->get(),
        ]);
    }
}
