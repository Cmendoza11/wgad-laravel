<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_offers_only_proponent_and_scorer_roles()
    {
        $this->getJson('/api/register')
            ->assertOk()
            ->assertJsonPath('roles.*.value', ['sender', 'scorer'])
            ->assertJsonPath('roles.0.label', 'Proponent');
    }

    public function test_new_users_register_as_inactive_and_await_approval()
    {
        $admin = User::factory()->admin()->create();

        $this->postJson('/api/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'role' => 'scorer',
            'password' => 'Str0ng-Passw0rd!',
            'password_confirmation' => 'Str0ng-Passw0rd!',
            'privacy_consent' => true,
        ])->assertCreated();

        $this->assertGuest();

        $user = User::where('email', 'test@example.com')->firstOrFail();
        $this->assertSame(Role::Scorer, $user->role);
        $this->assertFalse($user->is_active);
        $this->assertNotNull($user->privacy_consented_at);
        $this->assertCount(1, $admin->notifications);
        $this->assertSame('/admin/users?status=pending', $admin->notifications->first()->data['url']);
    }

    public function test_proponents_must_choose_an_active_office()
    {
        $office = Office::factory()->create();
        $closed = Office::factory()->inactive()->create();
        $form = [
            'name' => 'Maria Santos',
            'email' => 'maria@example.com',
            'role' => 'sender',
            'password' => 'Str0ng-Passw0rd!',
            'password_confirmation' => 'Str0ng-Passw0rd!',
            'privacy_consent' => true,
        ];

        $this->postJson('/api/register', $form)
            ->assertJsonValidationErrors(['office_id' => 'Select your college or office.']);
        $this->postJson('/api/register', $form + ['office_id' => $closed->id])
            ->assertJsonValidationErrors(['office_id' => 'Select an active college or office.']);

        $this->postJson('/api/register', $form + ['office_id' => $office->id])->assertCreated();
        $this->assertSame($office->id, User::where('email', 'maria@example.com')->value('office_id'));
    }

    public function test_registration_requires_privacy_consent()
    {
        $this->postJson('/api/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'role' => 'scorer',
            'password' => 'Str0ng-Passw0rd!',
            'password_confirmation' => 'Str0ng-Passw0rd!',
        ])->assertJsonValidationErrors(['privacy_consent' => 'You need to agree to the data privacy notice to register.']);

        $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);
    }

    public function test_users_cannot_register_as_admin()
    {
        $this->postJson('/api/register', [
            'name' => 'Sneaky',
            'email' => 'sneaky@example.com',
            'role' => 'admin',
            'password' => 'Str0ng-Passw0rd!',
            'password_confirmation' => 'Str0ng-Passw0rd!',
            'privacy_consent' => true,
        ])->assertJsonValidationErrors('role');

        $this->assertDatabaseMissing('users', ['email' => 'sneaky@example.com']);
    }
}
