<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Office;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OfficeController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'offices' => Office::query()->withCount(['users', 'proposals'])->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $office = Office::create($this->validated($request));
        Audit::log('office_created', "Added {$office->code}: {$office->name}");

        return response()->json(['message' => "{$office->name} added."], 201);
    }

    public function update(Request $request, Office $office): JsonResponse
    {
        $office->update($this->validated($request, $office));

        $changes = collect($office->getChanges())->except('updated_at')
            ->map(fn ($value, $field) => "{$field}=".(is_bool($value) ? ($value ? '1' : '0') : $value))
            ->implode(', ');
        Audit::log('office_updated', "Updated {$office->code}".($changes !== '' ? ": {$changes}" : ''));

        return response()->json(['message' => "{$office->name} updated."]);
    }

    /**
     * Only an unused office can be deleted; one that accounts or proposals point at is deactivated instead,
     * so reports keep their history.
     */
    public function destroy(Office $office): JsonResponse
    {
        if ($office->users()->exists() || $office->proposals()->withTrashed()->exists()) {
            throw ValidationException::withMessages([
                'office' => "{$office->name} is used by accounts or proposals. Deactivate it instead.",
            ]);
        }

        $office->delete();
        Audit::log('office_deleted', "Deleted {$office->code}: {$office->name}");

        return response()->json(['message' => "{$office->name} deleted."]);
    }

    /**
     * @return array{name: string, code: string, is_active?: bool}
     */
    private function validated(Request $request, ?Office $office = null): array
    {
        $request->merge([
            'name' => trim((string) $request->input('name')),
            'code' => strtoupper(trim((string) $request->input('code'))),
        ]);

        return $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('offices', 'name')->ignore($office)],
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9&.\-]+$/', Rule::unique('offices', 'code')->ignore($office)],
            'is_active' => ['sometimes', 'boolean'],
        ], [
            'code.regex' => 'Use letters, numbers, "&", "." or "-" only (e.g. CBM).',
        ]);
    }
}
