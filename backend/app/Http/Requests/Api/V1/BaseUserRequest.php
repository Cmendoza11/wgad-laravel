<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Shared by every account request (store, replace, update): JSON:API style bodies (data.attributes...) and the
 * mapping to the users table.
 */
abstract class BaseUserRequest extends FormRequest
{
    /**
     * Who may send it is decided by V1\UserPolicy in the controller (isAble()).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The JSON paths of the body => users table columns, for the fields that were sent. A password is hashed here,
     * so a plain password is never stored.
     *
     * @return array<string, mixed>
     */
    public function mappedAttributes(): array
    {
        $attributeMap = [
            'data.attributes.name' => 'name',
            'data.attributes.email' => 'email',
            'data.attributes.role' => 'role',
            'data.attributes.isActive' => 'is_active',
            'data.attributes.password' => 'password',
            'data.relationships.office.data.id' => 'office_id',
        ];

        $attributes = [];
        foreach ($attributeMap as $key => $column) {
            if ($this->has($key)) {
                $attributes[$column] = $this->input($key);
            }
        }

        if (isset($attributes['password'])) {
            $attributes['password'] = Hash::make($attributes['password']);
        }
        if (isset($attributes['is_active'])) {
            $attributes['is_active'] = $this->boolean('data.attributes.isActive');
        }

        return $attributes;
    }

    /**
     * Descriptions and examples for the API documentation (Scribe).
     *
     * @return array<string, array{description: string, example?: mixed}>
     */
    public function bodyParameters(): array
    {
        return [
            'data.attributes.name' => ['description' => 'Full name.', 'example' => 'Lea Bautista'],
            'data.attributes.email' => ['description' => 'Unique login e-mail, in lowercase.', 'example' => 'lea.bautista@minsu.edu.ph'],
            'data.attributes.role' => ['description' => 'admin, scorer or sender (proponent).', 'example' => 'sender'],
            'data.attributes.isActive' => ['description' => 'Whether the account may log in. New accounts are active unless this is false.', 'example' => true],
            'data.attributes.password' => ['description' => 'At least 10 characters with upper- and lowercase letters, a number and a symbol.', 'example' => 'Bongabong#2026'],
            'data.relationships.office.data.id' => ['description' => 'The college or office (required for proponents).', 'example' => 4],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function attributeRules(string $presence): array
    {
        /** @var User|null $existing */
        $existing = $this->route('user');

        return [
            'data' => ['required', 'array'],
            'data.attributes' => [$presence, 'array'],
            'data.attributes.name' => [$presence, 'string', 'max:255'],
            'data.attributes.email' => [$presence, 'string', 'lowercase', 'email', 'max:255', Rule::unique('users', 'email')->ignore($existing?->id)],
            'data.attributes.role' => [$presence, Rule::enum(Role::class)],
            'data.attributes.isActive' => ['sometimes', 'boolean'],
            'data.attributes.password' => [$presence, 'string', Password::defaults()],
            // Proponents file proposals under their college or office
            'data.relationships.office.data.id' => ['nullable', 'required_if:data.attributes.role,'.Role::Sender->value, 'integer', Rule::exists('offices', 'id')],
        ];
    }
}
