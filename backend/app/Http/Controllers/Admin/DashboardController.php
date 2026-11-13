<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\Gad\ProposalStatistics;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    public function __invoke(ProposalStatistics $statistics): JsonResponse
    {
        return response()->json($statistics->summary() + [
            'recentActivity' => AuditLog::with('user:id,name')->latest('created_at')->latest('id')->limit(8)->get(),
        ]);
    }
}
