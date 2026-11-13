<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ProposalStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Office;
use App\Models\User;
use App\Notifications\WorkflowNotification;
use App\Support\Audit;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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

    public function update(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'is_active' => ['sometimes', 'boolean'],
            'role' => ['sometimes', Rule::enum(Role::class)],
            'office_id' => ['sometimes', 'nullable', Rule::exists('offices', 'id')],
        ]);

        $changesAccess = array_key_exists('is_active', $validated) || array_key_exists('role', $validated);
        if ($changesAccess && $user->is($request->user())) {
            throw ValidationException::withMessages(['user' => 'You cannot change your own role or status.']);
        }

        $newRole = isset($validated['role']) ? Role::from($validated['role']) : $user->role;
        $newActive = array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $user->is_active;

        $isActiveScorer = $user->role === Role::Scorer && $user->is_active;
        if ($isActiveScorer && ($newRole !== Role::Scorer || ! $newActive)) {
            $grading = $user->assignedProposals()->where('status', ProposalStatus::NowGrading)->count();
            if ($grading > 0) {
                throw ValidationException::withMessages([
                    'user' => "{$user->name} is still grading {$grading} proposal(s). Reassign or unassign them under Proposals first.",
                ]);
            }
        }

        if ($newRole === Role::Scorer && $newActive && ! $isActiveScorer) {
            $limit = Settings::get('max_active_scorers');
            if (User::activeScorers()->count() >= $limit) {
                throw ValidationException::withMessages(['user' => "The limit of {$limit} active GAD scorers has been reached. Deactivate a scorer first."]);
            }
        }

        $wasActive = $user->is_active;
        $user->update([
            'role' => $newRole,
            'is_active' => $newActive,
            'office_id' => array_key_exists('office_id', $validated) ? $validated['office_id'] : $user->office_id,
        ]);

        $changes = collect($user->getChanges())->except('updated_at')->map(fn ($v, $k) => "{$k}=".(is_bool($v) ? ($v ? '1' : '0') : ($v ?? 'none')))->implode(', ');
        Audit::log('user_updated', "User {$user->email}: ".($changes !== '' ? $changes : 'no changes'));

        if (! $wasActive && $user->is_active) {
            $user->notify(new WorkflowNotification('Account approved', 'Your account has been approved. Welcome to the WGAD Scoring System.'));
        }

        return response()->json(['message' => "{$user->name} updated."]);
    }
}
