<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DeletedRecord;
use App\Support\RecycleBin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin → Recycle Bin: deleted accounts, proposals and colleges/offices, and restoring them.
 */
class RecycleBinController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'type' => ['nullable', Rule::in(array_keys(RecycleBin::TYPES))],
            'status' => ['nullable', Rule::in(['deleted', 'restored'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $records = DeletedRecord::query()
            ->with(['deletedBy:id,name', 'restoredBy:id,name'])
            ->when($filters['type'] ?? null, fn ($q, $type) => $q->where('record_type', $type))
            ->when(($filters['status'] ?? null) === 'deleted', fn ($q) => $q->whereNull('restored_at'))
            ->when(($filters['status'] ?? null) === 'restored', fn ($q) => $q->whereNotNull('restored_at'))
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where('label', 'like', "%{$search}%"))
            ->latest('deleted_at')
            ->latest('id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (DeletedRecord $record) => [
                'id' => $record->id,
                'type' => $record->record_type,
                'label' => $record->label,
                'deleted_at' => $record->deleted_at?->toIso8601String(),
                'deleted_by' => $record->deletedBy?->only(['id', 'name']),
                'restored_at' => $record->restored_at?->toIso8601String(),
                'restored_by' => $record->restoredBy?->only(['id', 'name']),
                'can_restore' => $record->restored_at === null,
            ]);

        return response()->json([
            'records' => $records,
            'filters' => (object) $filters,
            'waiting' => DeletedRecord::whereNull('restored_at')->count(),
        ]);
    }

    public function restore(DeletedRecord $record, RecycleBin $bin): JsonResponse
    {
        return response()->json(['message' => $bin->restore($record)]);
    }
}
