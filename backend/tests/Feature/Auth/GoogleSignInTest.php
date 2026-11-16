<?php

namespace Tests\Feature\Auth;

use App\Models\Office;
use App\Models\User;
use App\Notifications\OneTimePasswordNotification;
use App\Notifications\WorkflowNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as GoogleUser;
use Mockery;
use Tests\TestCase;

class GoogleSignInTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.google.client_id' => 'test-client-id.apps.googleusercontent.com',
            'services.google.client_secret' => 'test-secret',
        ]);
    }

    public function test_the_login_page_learns_whether_google_sign_in_is_available()
    {
        $this->getJson(route('app-info'))->assertJsonPath('googleLogin', true);

        config(['services.google.client_secret' => null]);
        $this->getJson(route('app-info'))->assertJsonPath('googleLogin', false);
        $this->get(route('google.redirect'))->assertNotFound();
    }

    public function test_the_button_sends_the_browser_to_google()
    {
        $this->get(route('google.redirect'))
            ->assertRedirect()
            ->assertRedirectContains('https://accounts.google.com/o/oauth2/auth')
            ->assertRedirectContains('client_id=test-client-id.apps.googleusercontent.com');
    }

    public function test_an_approved_account_signs_in_with_its_google_account()
    {
        $user = User::factory()->scorer()->create(['email' => 'ana.reyes@example.com']);
        $this->fakeGoogle('google-123', 'Ana.Reyes@example.com', 'Ana Reyes');

        $this->get(route('google.callback'))->assertRedirect('http://localhost:5173/');

        $this->assertAuthenticatedAs($user, 'web');
        $this->assertSame('google-123', $user->fresh()->google_id);
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $user->id, 'action' => 'user_login', 'details' => 'Signed in with Google']);
    }

    public function test_a_new_google_account_completes_sign_up_and_waits_for_approval()
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $office = Office::factory()->create();
        $this->fakeGoogle('google-777', 'maria.santos@example.com', 'Maria Santos');

        $this->get(route('google.callback'))->assertRedirect('http://localhost:5173/register/google');
        $this->assertGuest('web');

        $this->getJson(route('register.google.show'))
            ->assertOk()
            ->assertJsonPath('name', 'Maria Santos')
            ->assertJsonPath('email', 'maria.santos@example.com');

        $this->postJson(route('register.google'), ['role' => 'sender', 'office_id' => $office->id, 'privacy_consent' => true])
            ->assertCreated();

        $user = User::where('email', 'maria.santos@example.com')->firstOrFail();
        $this->assertSame('google-777', $user->google_id);
        $this->assertFalse($user->is_active);
        $this->assertTrue($user->must_change_password);
        Notification::assertSentTo($admin, WorkflowNotification::class, fn ($n) => $n->title === 'New account awaiting approval');
        Notification::assertNotSentTo($user, OneTimePasswordNotification::class);

        // Only approval e-mails the one-time password, to the Google-verified address.
        config(['mail.default' => 'smtp']);
        $this->actingAs($admin)->patchJson(route('admin.users.update', $user), ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('message', 'Maria Santos approved. A one-time password was e-mailed to them.');
        Notification::assertSentTo($user, OneTimePasswordNotification::class);
    }

    public function test_an_approved_google_sign_up_must_still_choose_its_own_password()
    {
        Notification::fake();
        $user = User::factory()->scorer()->create([
            'email' => 'maria@example.com',
            'google_id' => 'google-777',
            'must_change_password' => true,
            'temporary_password_expires_at' => now()->addDay(),
        ]);
        $this->fakeGoogle('google-777', 'maria@example.com', 'Maria');

        $this->get(route('google.callback'))->assertRedirect('http://localhost:5173/');

        $this->assertAuthenticatedAs($user, 'web');
        $this->getJson(route('user'))->assertOk()->assertJsonPath('user.must_change_password', true);
        $this->getJson(route('scoring.index'))->assertForbidden()->assertJsonPath('password_change_required', true);
    }

    public function test_the_google_sign_up_step_needs_a_google_sign_in_first()
    {
        $this->getJson(route('register.google.show'))->assertNotFound();
        $this->postJson(route('register.google'), ['role' => 'scorer', 'privacy_consent' => true])
            ->assertJsonValidationErrors(['email' => 'Your Google sign-in expired. Please continue with Google again.']);
    }

    public function test_an_account_awaiting_approval_cannot_sign_in_with_google_yet()
    {
        User::factory()->inactive()->create(['email' => 'pending@example.com']);
        $this->fakeGoogle('google-555', 'pending@example.com', 'Pending Person');

        $this->get(route('google.callback'))->assertRedirect('http://localhost:5173/login?google=pending');
        $this->assertGuest('web');
    }

    public function test_a_deleted_account_cannot_sign_in_or_sign_up_again_with_google()
    {
        $user = User::factory()->create(['email' => 'gone@example.com', 'google_id' => 'google-gone']);
        $user->delete();
        $this->fakeGoogle('google-gone', 'gone@example.com', 'Gone');

        $this->get(route('google.callback'))->assertRedirect('http://localhost:5173/login?google=removed');
        $this->assertGuest('web');
    }

    public function test_an_unverified_google_e_mail_is_refused()
    {
        User::factory()->create(['email' => 'victim@example.com']);
        $this->fakeGoogle('google-999', 'victim@example.com', 'Impostor', verified: false);

        $this->get(route('google.callback'))->assertRedirect('http://localhost:5173/login?google=unverified');
        $this->assertGuest('web');
        $this->assertNull(User::where('email', 'victim@example.com')->value('google_id'));
    }

    public function test_an_account_linked_to_one_google_account_refuses_another()
    {
        User::factory()->create(['email' => 'ana@example.com', 'google_id' => 'google-original']);
        $this->fakeGoogle('google-other', 'ana@example.com', 'Ana');

        $this->get(route('google.callback'))->assertRedirect('http://localhost:5173/login?google=mismatch');
        $this->assertGuest('web');
    }

    public function test_a_cancelled_or_forged_google_answer_is_refused()
    {
        $provider = Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->andThrow(new InvalidStateException);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $this->get(route('google.callback'))->assertRedirect('http://localhost:5173/login?google=failed');
        $this->assertGuest('web');
    }

    private function fakeGoogle(string $id, string $email, string $name, bool $verified = true): void
    {
        $googleUser = (new GoogleUser)->setRaw(['sub' => $id, 'email' => $email, 'email_verified' => $verified, 'name' => $name])
            ->map(['id' => $id, 'email' => $email, 'name' => $name]);

        $provider = Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->andReturn($googleUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }
}
