<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\TwoFactorCodeNotification;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TwoFactorAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Settings::put(['two_factor_enabled' => true]);
        $this->user = User::factory()->create(['email' => 'juan.delacruz@example.com']);
    }

    public function test_the_right_password_alone_does_not_sign_in_when_two_factor_is_on()
    {
        $this->postJson(route('login'), ['email' => $this->user->email, 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('two_factor', true)
            ->assertJsonPath('email', 'ju***********@example.com')
            ->assertJsonMissingPath('user');

        $this->assertGuest('web');
        Notification::assertSentTo($this->user, TwoFactorCodeNotification::class, fn ($n) => preg_match('/^\d{6}$/', $n->code) === 1);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $this->user->id, 'action' => 'two_factor_sent']);
        $this->getJson(route('user'))->assertUnauthorized();
    }

    public function test_the_emailed_code_completes_sign_in()
    {
        $this->postJson(route('login'), ['email' => $this->user->email, 'password' => 'password'])->assertOk();

        $this->postJson(route('login.two-factor'), ['code' => $this->sentCode()])
            ->assertOk()
            ->assertJsonPath('user.id', $this->user->id);

        $this->assertAuthenticatedAs($this->user, 'web');
        $this->assertDatabaseHas('audit_logs', ['user_id' => $this->user->id, 'action' => 'user_login']);
    }

    public function test_a_wrong_code_is_refused_and_five_wrong_codes_end_the_sign_in()
    {
        $this->postJson(route('login'), ['email' => $this->user->email, 'password' => 'password'])->assertOk();
        $wrong = $this->sentCode() === '000000' ? '111111' : '000000';

        $this->postJson(route('login.two-factor'), ['code' => $wrong])
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', 'Wrong code. 4 tries left.');

        foreach (range(1, 4) as $i) {
            $this->postJson(route('login.two-factor'), ['code' => $wrong]);
        }

        // Even the right code no longer works: the attacker must start over with the password.
        $this->postJson(route('login.two-factor'), ['code' => $this->sentCode()])
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', 'Your sign-in expired. Please sign in again.');
        $this->assertGuest('web');
        $this->assertDatabaseHas('audit_logs', ['action' => 'two_factor_failed']);
    }

    public function test_codes_expire_after_ten_minutes()
    {
        $this->postJson(route('login'), ['email' => $this->user->email, 'password' => 'password'])->assertOk();

        $this->travel(11)->minutes();

        $this->postJson(route('login.two-factor'), ['code' => $this->sentCode()])
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', 'Your sign-in expired. Please sign in again.');
        $this->assertGuest('web');
    }

    public function test_a_code_cannot_be_used_without_signing_in_with_the_password_first()
    {
        $this->postJson(route('login.two-factor'), ['code' => '123456'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', 'Your sign-in expired. Please sign in again.');
    }

    public function test_a_new_code_can_be_sent_once_a_minute_and_replaces_the_old_one()
    {
        $this->postJson(route('login'), ['email' => $this->user->email, 'password' => 'password'])->assertOk();
        $first = $this->sentCode();

        $this->postJson(route('login.two-factor.resend'))->assertTooManyRequests();

        $this->travel(61)->seconds();
        $this->postJson(route('login.two-factor.resend'))->assertOk();
        Notification::assertSentToTimes($this->user, TwoFactorCodeNotification::class, 2);

        $second = $this->sentCode();
        if ($first !== $second) {
            $this->postJson(route('login.two-factor'), ['code' => $first])->assertUnprocessable();
        }
        $this->postJson(route('login.two-factor'), ['code' => $second])->assertOk();
    }

    public function test_the_api_login_cannot_skip_the_code()
    {
        $response = $this->postJson('/api/v1/auth/login', ['email' => $this->user->email, 'password' => 'password'])
            ->assertAccepted()
            ->assertJsonPath('data.two_factor_required', true)
            ->assertJsonMissingPath('data.access_token');

        $this->postJson('/api/v1/auth/login/verify', [
            'challenge_id' => $response->json('data.challenge_id'),
            'code' => $this->sentCode(),
        ])->assertOk()->assertJsonStructure(['data' => ['access_token', 'token_type', 'expires_in']]);
    }

    public function test_sign_in_needs_no_code_when_two_factor_is_off()
    {
        Settings::put(['two_factor_enabled' => false]);

        $this->postJson(route('login'), ['email' => $this->user->email, 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('user.id', $this->user->id);

        Notification::assertNothingSent();
    }

    private function sentCode(): string
    {
        return Notification::sent($this->user, TwoFactorCodeNotification::class)->last()->code;
    }
}
