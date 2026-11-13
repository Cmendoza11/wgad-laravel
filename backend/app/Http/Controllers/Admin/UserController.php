<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Office;
use App\Models\User;
use App\Services\Gad\AccountChanges;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::enum(Role::class)],
            'status' => ['nullable', Rule::in(['active', 'pending'])],
            'office_id' => ['nullable', 'integer'],
        ]);

        $users = User::query()
            ->with('office:id,name,code')
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q->where('name', 'like', "%{$s}%")->orWhere('email', 'like', "%{$s}%")))
            ->when($filters['role'] ?? null, fn ($q, $r) => $q->where('role', $r))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('is_active', $s === 'active'))
            ->when($filters['office_id'] ?? null, fn ($q, $o) => $q->where('office_id', $o))
            ->orderBy('is_active')
            ->latest()
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return response()->json([
            'users' => $users,
            'filters' => (object) $filters,
            'roles' => collect(Role::cases())->map(fn (Role $r) => ['value' => $r->value, 'label' => $r->label()]),
            'offices' => Office::query()->orderBy('name')->get(['id', 'name', 'code', 'is_active']),
            'maxActiveScorers' => Settings::get('max_active_scorers'),
            'activeScorers' => User::activeScorers()->count(),
        ]);
    }

    public function update(Request $request, User $user, AccountChanges $accounts): JsonResponse
    {
        $validated = $request->validate([
            'is_active' => ['sometimes', 'boolean'],
            'role' => ['sometimes', Rule::enum(Role::class)],
            'office_id' => ['sometimes', 'nullable', Rule::exists('offices', 'id')],
        ]);

        $accounts->apply($user, $validated, $request->user());

        return response()->json(['message' => "{$user->name} updated."]);
    }
}
