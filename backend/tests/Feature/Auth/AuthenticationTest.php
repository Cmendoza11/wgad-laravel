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

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'password',
        ])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonStructure(['user', 'notifications' => ['unread', 'items']]);

        $this->assertAuthenticated();
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $user->id, 'action' => 'user_login']);

        $this->getJson('/api/v1/user')->assertOk()->assertJsonPath('user.email', $user->email);
    }

    public function test_guests_get_401_from_protected_endpoints()
    {
        $this->getJson('/api/v1/user')->assertUnauthorized();
    }

    public function test_inactive_users_cannot_log_in()
    {
        $user = User::factory()->inactive()->create();

        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'password'])
            ->assertJsonValidationErrors('email');

        $this->assertGuest();
    }

    public function test_deactivated_users_are_signed_out_on_next_request()
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $user->update(['is_active' => false]);

        $this->getJson('/api/v1/user')->assertUnauthorized();
        // auth:sanctum makes "sanctum" the default guard; the session itself lives in the "web" guard.
        $this->assertGuest('web');
    }

    public function test_users_can_not_authenticate_with_invalid_password()
    {
        $user = User::factory()->create();

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertJsonValidationErrors('email');

        $this->assertGuest();
    }

    public function test_users_can_logout()
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/v1/logout')->assertNoContent();

        $this->assertGuest('web');
    }

    public function test_failed_logins_show_how_many_attempts_are_left()
    {
        $user = User::factory()->create();

        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'Invalid email or password. 2 attempts left.');

        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'Invalid email or password. 1 attempt left.');
    }

    public function test_the_third_failed_login_locks_sign_in_for_two_minutes()
    {
        // Retry-After counts down in seconds: a busy test run could otherwise read 119.
        $this->freezeTime();
        $user = User::factory()->create();

        foreach (range(1, 2) as $i) {
            $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnprocessable();
        }

        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', '120')
            ->assertJsonPath('retry_after', 120)
            ->assertJsonPath('errors.email.0', 'Too many login attempts. Please try again in 120 seconds.');

        // Even the right password is refused while locked.
        $this->travel(119)->seconds();
        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'password'])->assertTooManyRequests();
        $this->assertGuest();

        $this->travel(2)->seconds();
        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_lockout_holds_only_that_email_so_another_account_can_sign_in_from_the_same_address()
    {
        $locked = User::factory()->create(['email' => 'locked@example.test']);
        $other = User::factory()->create(['email' => 'other@example.test']);

        foreach (range(1, 3) as $i) {
            $this->postJson('/api/v1/login', ['email' => $locked->email, 'password' => 'wrong']);
        }
        $this->postJson('/api/v1/login', ['email' => $locked->email, 'password' => 'password'])->assertTooManyRequests();

        // A different e-mail from the same browser still gets its own attempts and signs in.
        $this->postJson('/api/v1/login', ['email' => $other->email, 'password' => 'wrong'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'Invalid email or password. 2 attempts left.');
        $this->postJson('/api/v1/login', ['email' => $other->email, 'password' => 'password'])->assertOk();
        $this->assertAuthenticatedAs($other);

        // The same e-mail typed differently is still the locked account.
        $this->postJson('/api/v1/logout');
        $this->postJson('/api/v1/login', ['email' => ' LOCKED@example.test ', 'password' => 'password'])->assertTooManyRequests();
    }

    public function test_after_a_lockout_the_account_gets_three_fresh_attempts()
    {
        $user = User::factory()->create();

        foreach (range(1, 3) as $i) {
            $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'wrong']);
        }

        $this->travel(121)->seconds();

        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'Invalid email or password. 2 attempts left.');
    }

    public function test_changing_the_password_signs_out_the_accounts_other_sessions()
    {
        $user = User::factory()->create();
        $login = $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        $sessionCookie = [config('session.cookie') => $login->getCookie(config('session.cookie'))->getValue()];

        // Requests carry the React app's Referer (TestCase), so Sanctum uses the session and AuthenticateSession.
        $this->app['auth']->forgetGuards();
        $this->withCookies($sessionCookie)->getJson('/api/v1/user')->assertOk();

        // The password is changed somewhere else (another device, or a reset by e-mail).
        $user->forceFill(['password' => 'Bongabong#2026'])->save();

        $this->app['auth']->forgetGuards();
        $this->withCookies($sessionCookie)->getJson('/api/v1/user')->assertUnauthorized();
    }
}
