<?php

namespace App\Http\Requests\Api;

use App\Enums\Role;
use App\Models\User;
use App\Notifications\WorkflowNotification;
use App\Support\Audit;
use Illuminate\Auth\Events\Registered;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Account registration, shared by the React form (POST /api/register) and the REST API (POST /api/v1/auth/register).
 * Anyone may register, but new accounts start inactive until an administrator approves them.
 */
class RegisterUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)],
            'role' => ['required', Rule::in(array_map(fn (Role $r) => $r->value, Role::registrable()))],
            'office_id' => ['nullable', 'required_if:role,'.Role::Sender->value, Rule::exists('offices', 'id')->where('is_active', true)],
            'password' => ['required', 'confirmed', Password::defaults()],
            'privacy_consent' => ['accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'office_id.required_if' => 'Select your college or office.',
            'office_id.exists' => 'Select an active college or office.',
            'privacy_consent.accepted' => 'You need to agree to the data privacy notice to register.',
        ];
    }

    /**
     * Create the (inactive) account and tell the administrators it is waiting for approval.
     */
    public function register(): User
    {
        $user = (new User)->forceFill([
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'office_id' => $this->input('office_id'),
            'is_active' => false,
            // Hash::make() uses bcrypt, which salts every password: equal passwords never give equal hashes.
            'password' => Hash::make($this->password),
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

        return $user;
    }
}
