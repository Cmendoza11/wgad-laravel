<?php

namespace Tests\Feature\Api\V1;

use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private function login(User $user, string $password = 'password'): string
    {
        $token = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => $password])
            ->assertOk()
            ->json('data.access_token');
        $this->startNewRequest();

        return $token;
    }

    /**
     * In production every request starts a fresh PHP process. Tests run all requests in one, so forget the signed-in
     * user and the token read from the previous request.
     */
    private function startNewRequest(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
    }

    public function test_registration_creates_an_account_awaiting_approval_without_a_token()
    {
        $office = Office::factory()->create();

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Test Proponent',
            'email' => 'test@example.com',
            'role' => 'sender',
            'office_id' => $office->id,
            'privacy_consent' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('status', 201)
            ->assertJsonPath('data.email', 'test@example.com')
            ->assertJsonMissingPath('data.access_token');

        $this->assertFalse(User::where('email', 'test@example.com')->value('is_active'));
    }

    public function test_registration_validates_input()
    {
        $this->postJson('/api/v1/auth/register', ['email' => 'not-an-email', 'password' => 'short'])
            ->assertUnprocessable()
            ->assertApiErrors(['name', 'email', 'role', 'privacy_consent']);
    }

    public function test_login_returns_a_bearer_token()
    {
        $user = User::factory()->create();

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('message', 'Login successful')
            ->assertJsonPath('data.token_type', 'bearer')
            ->assertJsonPath('data.expires_in', 3600)
            ->assertJsonStructure(['data' => ['access_token'], 'message', 'status']);
    }

    public function test_login_failures()
    {
        $user = User::factory()->create();

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertUnauthorized()
            ->assertExactJson(['errors' => [['status' => 401, 'message' => 'Invalid email or password. 2 attempts left.', 'source' => '']]]);
        $this->postJson('/api/v1/auth/login', ['password' => 'password'])->assertUnprocessable()->assertApiErrors('email');

        $pending = User::factory()->inactive()->create();
        $this->postJson('/api/v1/auth/login', ['email' => $pending->email, 'password' => 'password'])
            ->assertUnauthorized()
            ->assertJsonPath('errors.0.message', 'Your account is awaiting approval by the administrator.');
    }

    public function test_an_account_is_locked_after_three_failed_logins()
    {
        // Retry-After counts down in seconds: a busy test run could otherwise read 119.
        $this->freezeTime();
        $user = User::factory()->create();

        foreach (range(1, 2) as $i) {
            $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnauthorized();
        }

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', '120');
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertTooManyRequests();
    }

    public function test_protected_routes_need_a_token()
    {
        $this->getJson('/api/v1/auth/me')->assertUnauthorized()->assertJsonPath('errors.0.message', 'Unauthenticated.');
        $this->getJson('/api/v1/auth/me', ['Authorization' => 'Bearer not-a-real-token'])->assertUnauthorized();
    }

    public function test_me_returns_the_owner_of_the_token()
    {
        $user = User::factory()->create();
        $token = $this->login($user);

        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$token}"])
            ->assertOk()
            ->assertJsonPath('message', 'User retrieved')
            ->assertJsonPath('data.email', $user->email)
            ->assertJsonMissingPath('data.password');
    }

    public function test_logout_revokes_the_token()
    {
        $token = $this->login(User::factory()->create());

        $this->postJson('/api/v1/auth/logout', [], ['Authorization' => "Bearer {$token}"])->assertOk();
        $this->startNewRequest();

        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
    }

    public function test_refresh_replaces_the_token()
    {
        $old = $this->login(User::factory()->create());

        $new = $this->postJson('/api/v1/auth/refresh', [], ['Authorization' => "Bearer {$old}"])
            ->assertOk()
            ->json('data.access_token');
        $this->startNewRequest();

        $this->assertNotSame($old, $new);
        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$old}"])->assertUnauthorized();
        $this->startNewRequest();
        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$new}"])->assertOk();
    }

    public function test_a_deactivated_account_loses_access_with_its_token()
    {
        $user = User::factory()->create();
        $token = $this->login($user);
        $user->forceFill(['is_active' => false])->save();

        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
    }
}
