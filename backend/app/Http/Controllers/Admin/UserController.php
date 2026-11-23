<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ProposalStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Office;
use App\Models\User;
use App\Services\Gad\AccountChanges;
use App\Support\Audit;
use App\Support\OneTimePassword;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::enum(Role::class)],
            'status' => ['nullable', Rule::in(['active', 'pending', 'deleted'])],
            'office_id' => ['nullable', 'integer'],
        ]);

        $users = User::query()
            ->with('office:id,name,code')
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q->where('name', 'like', "%{$s}%")->orWhere('email', 'like', "%{$s}%")))
            ->when($filters['role'] ?? null, fn ($q, $r) => $q->where('role', $r))
            ->when(($filters['status'] ?? null) === 'deleted', fn ($q) => $q->onlyTrashed())
            ->when(in_array($filters['status'] ?? null, ['active', 'pending'], true), fn ($q) => $q->where('is_active', $filters['status'] === 'active'))
            ->when($filters['office_id'] ?? null, fn ($q, $o) => $q->where('office_id', $o))
            ->withCount(['assignedProposals as grading_count' => fn ($q) => $q->where('status', ProposalStatus::NowGrading)])
            ->orderBy('is_active')
            ->latest()
            ->latest('id')
            ->paginate(15)
            ->withQueryString()
            ->through(function (User $user) use ($request) {
                // The same rule destroy() enforces, so the page only offers Delete where it will work.
                $user->setAttribute('can_delete', ! $user->trashed() && ! $user->is($request->user()) && $user->grading_count === 0);

                return $user;
            });

        return response()->json([
            'users' => $users,
            'filters' => (object) $filters,
            'roles' => collect(Role::cases())->map(fn (Role $r) => ['value' => $r->value, 'label' => $r->label()]),
            'offices' => Office::query()->orderBy('name')->get(['id', 'name', 'code', 'is_active']),
            'maxActiveScorers' => Settings::get('max_active_scorers'),
            'activeScorers' => User::activeScorers()->count(),
        ]);
    }

    /**
     * POST /api/v1/admin/users: an account added by the administrator. Nobody chooses its password: like a sign-up,
     * an active account is e-mailed a one-time password at once, a pending one when it is approved.
     */
    public function store(Request $request, AccountChanges $accounts): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'role' => ['required', Rule::enum(Role::class)],
            'office_id' => ['nullable', 'required_if:role,'.Role::Sender->value, Rule::exists('offices', 'id')],
            'is_active' => ['required', 'boolean'],
        ], [
            'office_id.required_if' => 'A proponent needs a college or office.',
        ]);
        $validated['email'] = Str::lower($validated['email']);

        $user = (new User)->forceFill(['password' => Hash::make(Str::random(64)), 'must_change_password' => true]);
        $accounts->apply($user, $validated, $request->user());

        $message = match ($accounts->oneTimePasswordSent) {
            true => "{$user->name} added. ".$this->whereTheOneTimePasswordWent('them'),
            false => "{$user->name} added, but the one-time password e-mail could not be sent. Check the mail settings, then use Send one-time password.",
            null => "{$user->name} added as pending. Approve it to e-mail a one-time password.",
        };

        return response()->json(['message' => $message], 201);
    }

    public function update(Request $request, User $user, AccountChanges $accounts): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'is_active' => ['sometimes', 'boolean'],
            'role' => ['sometimes', Rule::enum(Role::class)],
            'office_id' => ['sometimes', 'nullable', Rule::exists('offices', 'id')],
        ]);

        if (isset($validated['email'])) {
            $validated['email'] = Str::lower($validated['email']);

            // A Google account belongs to one address: after an e-mail change the user links Google again.
            if ($validated['email'] !== $user->email) {
                $user->forceFill(['google_id' => null]);
            }
        }

        $accounts->apply($user, $validated, $request->user());

        $message = match ($accounts->oneTimePasswordSent) {
            true => "{$user->name} approved. ".$this->whereTheOneTimePasswordWent('them'),
            false => "{$user->name} approved, but the one-time password e-mail could not be sent. Check the mail settings, then use Send one-time password.",
            null => "{$user->name} updated.",
        };

        return response()->json(['message' => $message]);
    }

    /**
     * DELETE /api/v1/admin/users/{user}: a soft delete. The account can no longer sign in (session, Google or API
     * token), but its proposals, scores and audit trail keep its name, and it can be restored. Not your own account,
     * and not a scorer who is still grading (reassign those proposals first).
     */
    public function destroy(Request $request, User $user): JsonResponse
    {
        if ($user->is($request->user())) {
            throw ValidationException::withMessages(['user' => 'You cannot delete your own account.']);
        }

        $grading = $user->assignedProposals()->where('status', ProposalStatus::NowGrading)->count();
        if ($grading > 0) {
            throw ValidationException::withMessages([
                'user' => "{$user->name} is still grading {$grading} proposal(s). Reassign or unassign them under Proposals first.",
            ]);
        }

        $user->delete();
        Audit::log('user_deleted', "User {$user->email} deleted (can be restored)");

        return response()->json(['message' => "{$user->name} was deleted. You can restore the account under Status → Deleted."]);
    }

    /**
     * POST /api/v1/admin/users/{user}/restore: bring a deleted account back. It returns as pending, so it can only sign
     * in again once an administrator approves it (and the active-scorer limit is checked then).
     */
    public function restore(User $user): JsonResponse
    {
        if (! $user->trashed()) {
            throw ValidationException::withMessages(['user' => "{$user->name} is not deleted."]);
        }

        $user->restore();
        $user->forceFill(['is_active' => false])->save();
        Audit::log('user_restored', "User {$user->email} restored as pending");

        return response()->json(['message' => "{$user->name} was restored as pending. Approve the account to let them sign in again."]);
    }

    /**
     * POST /api/v1/admin/users/{user}/one-time-password: a new one-time password for an approved account that has not
     * chosen its own yet (the first one expired or never arrived). The previous one stops working.
     */
    public function sendOneTimePassword(User $user, OneTimePassword $oneTimePasswords): JsonResponse
    {
        if (! $user->is_active || ! $user->must_change_password) {
            throw ValidationException::withMessages([
                'user' => $user->is_active
                    ? "{$user->name} already chose a password. They can use Forgot password if needed."
                    : "Approve {$user->name} first.",
            ]);
        }

        if (! $oneTimePasswords->issue($user)) {
            throw ValidationException::withMessages(['user' => 'The e-mail could not be sent. Check the mail settings (MAIL_* in the .env file).']);
        }

        return response()->json(['message' => 'New one-time password: '.$this->whereTheOneTimePasswordWent($user->name)]);
    }

    /**
     * Say honestly where the one-time password went: without real e-mail it only reaches the mail log.
     */
    private function whereTheOneTimePasswordWent(string $recipient): string
    {
        return OneTimePassword::mailDelivers()
            ? "A one-time password was e-mailed to {$recipient}."
            : 'E-mail is not set up yet (MAIL_MAILER=log), so the one-time password was written to backend/storage/logs/laravel.log instead of being sent.';
    }
}
