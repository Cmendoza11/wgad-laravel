<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_can_log_in_and_get_their_session()
    {
        $user = User::factory()->create();

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password',
        ])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonStructure(['user', 'notifications' => ['unread', 'items']]);

        $this->assertAuthenticated();
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $user->id, 'action' => 'user_login']);

        $this->getJson('/api/user')->assertOk()->assertJsonPath('user.email', $user->email);
    }

    public function test_guests_get_401_from_protected_endpoints()
    {
        $this->getJson('/api/user')->assertUnauthorized();
    }

    public function test_inactive_users_cannot_log_in()
    {
        $user = User::factory()->inactive()->create();

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])
            ->assertJsonValidationErrors('email');

        $this->assertGuest();
    }

    public function test_deactivated_users_are_signed_out_on_next_request()
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $user->update(['is_active' => false]);

        $this->getJson('/api/user')->assertUnauthorized();
        // auth:sanctum makes "sanctum" the default guard; the session itself lives in the "web" guard.
        $this->assertGuest('web');
    }

    public function test_users_can_not_authenticate_with_invalid_password()
    {
        $user = User::factory()->create();

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertJsonValidationErrors('email');

        $this->assertGuest();
    }

    public function test_users_can_logout()
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/logout')->assertNoContent();

        $this->assertGuest('web');
    }
}
