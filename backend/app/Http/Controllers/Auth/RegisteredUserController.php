<?php

namespace App\Http\Controllers\Auth;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\WorkflowNotification;
use App\Support\Audit;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;

class RegisteredUserController extends Controller
{
    /**
     * Roles a visitor may pick on the registration form.
     */
    public function create(): JsonResponse
    {
        return response()->json([
            'roles' => collect(Role::registrable())->map(fn (Role $r) => ['value' => $r->value, 'label' => $r->label()]),
        ]);
    }

    /**
     * New accounts start inactive and wait for an administrator's approval.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|lowercase|email|max:255|unique:'.User::class,
            'role' => ['required', Rule::in(array_map(fn (Role $r) => $r->value, Role::registrable()))],
            'office_id' => ['nullable', 'required_if:role,'.Role::Sender->value, Rule::exists('offices', 'id')->where('is_active', true)],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'privacy_consent' => ['accepted'],
        ], [
            'office_id.required_if' => 'Select your college or office.',
            'office_id.exists' => 'Select an active college or office.',
            'privacy_consent.accepted' => 'You need to agree to the data privacy notice to register.',
        ]);

        $user = (new User)->forceFill([
            'name' => $request->name,
            'email' => $request->email,
            'role' => $request->role,
            'office_id' => $request->input('office_id'),
            'is_active' => false,
            'password' => Hash::make($request->password),
            'privacy_consented_at' => now(),
        ]);
        $user->save();

        event(new Registered($user));
        Audit::log('user_registered', "{$user->email} registered as {$user->role->label()}", userId: $user->id);

        Notification::send(
            User::where('role', Role::Admin)->where('is_active', true)->get(),
            new WorkflowNotification(
                'New account awaiting approval',
                "{$user->name} ({$user->email}) registered as {$user->role->label()}.",
                url: '/admin/users?status=pending',
            ),
        );

        return response()->json([
            'message' => 'Registration submitted. You can log in once an administrator approves your account.',
        ], 201);
    }
}
