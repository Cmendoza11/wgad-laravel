<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Office;
use App\Models\Proposal;
use App\Services\Gad\ProposalStatistics;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request);

        return response()->json([
            'logs' => $this->query($filters)->paginate(25)->withQueryString(),
            'filters' => (object) $filters,
            'actions' => AuditLog::query()->distinct()->orderBy('action')->pluck('action'),
        ]);
    }

    /**
     * Printable summary report: statistics and proposals for a submission period / office, and the filtered audit trail.
     */
    public function report(Request $request, ProposalStatistics $statistics): JsonResponse
    {
        $filters = $this->filters($request);
        $office = isset($filters['office_id']) ? Office::find($filters['office_id']) : null;

        return response()->json($statistics->summary($filters) + [
            'institution' => [
                'name' => Settings::get('institution_name'),
                'campus' => Settings::get('campus_name'),
                'office' => Settings::get('office_name'),
            ],
            'generatedAt' => now()->toIso8601String(),
            'generatedBy' => $request->user()->name,
            'proposals' => $statistics->scope(Proposal::query(), $filters)
                ->with(['sender:id,name', 'scorer:id,name', 'office:id,name,code'])
                ->latest('submitted_at')
                ->latest('id')
                ->limit(500)
                ->get(),
            'logs' => $this->query($filters)->limit(200)->get(),
            'filters' => (object) $filters,
            'officeName' => $office?->name,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function filters(Request $request): array
    {
        return array_filter($request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'action' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'office_id' => ['nullable', 'integer'],
        ]), fn ($value) => $value !== null && $value !== '');
    }

    /**
     * @param  array<string, string>  $filters
     * @return Builder<AuditLog>
     */
    private function query(array $filters): Builder
    {
        return AuditLog::query()
            ->with(['user:id,name,email,role', 'proposal:id,title'])
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q
                ->where('details', 'like', "%{$s}%")
                ->orWhere('action', 'like', "%{$s}%")
                ->orWhereHas('user', fn ($q) => $q->where('name', 'like', "%{$s}%")->orWhere('email', 'like', "%{$s}%"))))
            ->when($filters['action'] ?? null, fn ($q, $a) => $q->where('action', $a))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<', date('Y-m-d', strtotime($d.' +1 day'))))
            ->latest('created_at')
            ->latest('id');
    }
}
