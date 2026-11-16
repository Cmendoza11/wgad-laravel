<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\OneTimePasswordNotification;
use Illuminate\Auth\AuthManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * New accounts never choose a password on the sign-up form: when an administrator approves the account, a
 * one-time password is e-mailed, and the first sign-in must replace it with the user's own password.
 */
class OneTimePasswordTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        // As on a server with real e-mail (tests otherwise use the "array" mailer, which sends nothing).
        config(['mail.default' => 'smtp']);
        $this->admin = User::factory()->admin()->create();
    }

    public function test_signing_up_needs_no_password_and_the_account_cannot_sign_in_yet()
    {
        $this->postJson(route('register'), [
            'name' => 'Maria Santos',
            'email' => 'maria@example.com',
            'role' => 'scorer',
            'privacy_consent' => true,
        ])->assertCreated();

        $user = User::where('email', 'maria@example.com')->firstOrFail();
        $this->assertTrue($user->must_change_password);
        $this->assertFalse($user->is_active);
        Notification::assertNotSentTo($user, OneTimePasswordNotification::class);
    }

    public function test_approving_an_account_emails_a_one_time_password_valid_for_24_hours()
    {
        $user = $this->pendingUser();

        $this->actingAs($this->admin)->patchJson(route('admin.users.update', $user), ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('message', 'Maria Santos approved. A one-time password was e-mailed to them.');

        $user->refresh();
        $this->assertTrue($user->must_change_password);
        $this->assertEqualsWithDelta(now()->addDay()->getTimestamp(), $user->temporary_password_expires_at->getTimestamp(), 5);
        $this->assertTrue(password_verify($this->sentPassword($user), $user->password));
        $this->assertDatabaseHas('audit_logs', ['action' => 'one_time_password_sent', 'details' => 'One-time password e-mailed to maria@example.com']);
    }

    public function test_without_real_e_mail_the_admin_is_told_where_the_one_time_password_went()
    {
        config(['mail.default' => 'log']);
        $user = $this->pendingUser();

        $this->actingAs($this->admin)->patchJson(route('admin.users.update', $user), ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('message', 'Maria Santos approved. E-mail is not set up yet (MAIL_MAILER=log), so the one-time password was written to backend/storage/logs/laravel.log instead of being sent.');
        $this->assertDatabaseHas('audit_logs', ['action' => 'one_time_password_sent', 'details' => 'One-time password for maria@example.com written to the mail log (e-mail is not set up)']);
    }

    public function test_the_one_time_password_only_opens_the_set_your_password_step()
    {
        $user = $this->approvedUser();
        $this->auth()->forgetGuards();

        $this->postJson(route('login'), ['email' => $user->email, 'password' => $this->sentPassword($user)])
            ->assertOk()
            ->assertJsonPath('user.must_change_password', true);

        $this->getJson(route('user'))->assertOk();
        $this->getJson(route('scoring.index'))
            ->assertForbidden()
            ->assertJsonPath('password_change_required', true);
    }

    public function test_the_user_replaces_the_one_time_password_with_their_own()
    {
        $user = $this->approvedUser();
        $oneTimePassword = $this->sentPassword($user);

        $this->actingAs($user)->putJson(route('password.first'), ['password' => 'weak', 'password_confirmation' => 'weak'])
            ->assertJsonValidationErrors('password');
        $this->actingAs($user)->putJson(route('password.first'), ['password' => $oneTimePassword, 'password_confirmation' => $oneTimePassword])
            ->assertJsonValidationErrors('password');

        $this->actingAs($user)->putJson(route('password.first'), ['password' => 'Bongabong#2026', 'password_confirmation' => 'Bongabong#2026'])
            ->assertOk();

        $user->refresh();
        $this->assertFalse($user->must_change_password);
        $this->assertNull($user->temporary_password_expires_at);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $user->id, 'action' => 'password_set']);
        $this->actingAs($user)->getJson(route('scoring.index'))->assertOk();

        // The one-time password stops working; the user's own password works.
        $this->auth()->forgetGuards();
        $this->postJson(route('logout'));
        $this->postJson(route('login'), ['email' => $user->email, 'password' => $oneTimePassword])->assertUnprocessable();
        $this->postJson(route('login'), ['email' => $user->email, 'password' => 'Bongabong#2026'])->assertOk();
    }

    public function test_only_accounts_still_on_a_one_time_password_use_the_first_password_step()
    {
        $user = User::factory()->scorer()->create();

        $this->actingAs($user)->putJson(route('password.first'), ['password' => 'Bongabong#2026', 'password_confirmation' => 'Bongabong#2026'])
            ->assertForbidden();
    }

    public function test_an_expired_one_time_password_is_refused()
    {
        $user = $this->approvedUser();
        $this->auth()->forgetGuards();

        $this->travel(25)->hours();

        $this->postJson(route('login'), ['email' => $user->email, 'password' => $this->sentPassword($user)])
            ->assertJsonValidationErrors(['email' => 'Your one-time password has expired. Ask the administrator to send a new one.']);
        $this->assertGuest('web');
    }

    public function test_the_admin_can_send_a_new_one_time_password()
    {
        $user = $this->approvedUser();
        $first = $this->sentPassword($user);

        $this->actingAs($this->admin)->postJson(route('admin.users.one-time-password', $user))
            ->assertOk()
            ->assertJsonPath('message', 'New one-time password: A one-time password was e-mailed to Maria Santos.');

        $second = $this->sentPassword($user);
        $this->assertNotSame($first, $second);
        // Easy to type from the e-mail: none of the look-alike characters 0 O o 1 l I i.
        $this->assertMatchesRegularExpression('/^[A-HJKMNP-Za-hjkmnp-z2-9]{12}$/', $second);
        $this->assertTrue(password_verify($second, $user->fresh()->password));
    }

    public function test_one_time_passwords_are_only_sent_to_approved_accounts_that_have_not_chosen_a_password()
    {
        $ownPassword = User::factory()->scorer()->create();
        $pending = $this->pendingUser();

        $this->actingAs($this->admin)->postJson(route('admin.users.one-time-password', $ownPassword))->assertUnprocessable();
        $this->actingAs($this->admin)->postJson(route('admin.users.one-time-password', $pending))->assertUnprocessable();
        Notification::assertNotSentTo([$ownPassword, $pending], OneTimePasswordNotification::class);
    }

    public function test_reactivating_an_account_that_has_its_own_password_sends_nothing()
    {
        $user = User::factory()->scorer()->create(['is_active' => false]);

        $this->actingAs($this->admin)->patchJson(route('admin.users.update', $user), ['is_active' => true])->assertOk();

        Notification::assertNotSentTo($user, OneTimePasswordNotification::class);
        $this->assertFalse($user->fresh()->must_change_password);
    }

    public function test_a_password_reset_link_also_ends_the_one_time_password()
    {
        $user = $this->approvedUser();
        $token = Password::createToken($user);

        $this->postJson(route('password.store'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'Bongabong#2026',
            'password_confirmation' => 'Bongabong#2026',
        ])->assertOk();

        $this->assertFalse($user->fresh()->must_change_password);
    }

    private function pendingUser(): User
    {
        $this->postJson(route('register'), [
            'name' => 'Maria Santos',
            'email' => 'maria@example.com',
            'role' => 'scorer',
            'privacy_consent' => true,
        ])->assertCreated();

        return User::where('email', 'maria@example.com')->firstOrFail();
    }

    private function approvedUser(): User
    {
        $user = $this->pendingUser();
        $this->actingAs($this->admin)->patchJson(route('admin.users.update', $user), ['is_active' => true])->assertOk();

        // Start the next requests from a clean session: the admin's session would not belong to this user.
        $this->flushSession();
        $this->auth()->forgetGuards();

        return $user->fresh();
    }

    private function sentPassword(User $user): string
    {
        return Notification::sent($user, OneTimePasswordNotification::class)->last()->password;
    }

    private function auth(): AuthManager
    {
        return $this->app['auth'];
    }
}
