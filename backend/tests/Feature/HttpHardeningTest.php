<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Proposal;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HttpHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_responses_carry_browser_security_headers()
    {
        $this->getJson(route('app-info'))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_https_responses_turn_on_strict_transport_security()
    {
        $this->getJson('https://localhost/api/v1/app-info')
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_registration_attempts_are_rate_limited()
    {
        foreach (range(1, 5) as $attempt) {
            $this->postJson(route('register'), ['email' => 'flood@example.com'])->assertUnprocessable();
        }

        $this->postJson(route('register'), ['email' => 'flood@example.com'])->assertStatus(429);
    }

    public function test_the_sign_up_form_cannot_set_a_password()
    {
        // Passwords are only chosen after signing in with the e-mailed one-time password (OneTimePasswordTest),
        // where Password::defaults() applies; a password sent with the sign-up form is ignored.
        $this->postJson(route('register'), [
            'name' => 'New Scorer',
            'email' => 'new@example.com',
            'role' => 'scorer',
            'privacy_consent' => true,
            'password' => 'Bongabong#2026',
            'password_confirmation' => 'Bongabong#2026',
        ])->assertCreated();

        $user = User::where('email', 'new@example.com')->firstOrFail();
        $this->assertFalse(password_verify('Bongabong#2026', $user->password));
        $this->assertTrue($user->must_change_password);
    }

    public function test_login_attempts_from_one_address_are_rate_limited()
    {
        // Different accounts each time, so the per-account lockout (5 tries) never kicks in.
        foreach (range(1, 20) as $i) {
            $this->postJson(route('login'), ['email' => "guess{$i}@example.com", 'password' => 'wrong'])->assertUnprocessable();
        }

        $this->postJson(route('login'), ['email' => 'guess21@example.com', 'password' => 'wrong'])->assertTooManyRequests();
    }

    public function test_failed_logins_and_lockouts_are_logged_without_the_password()
    {
        $user = User::factory()->create();

        foreach (range(1, 4) as $i) {
            $this->postJson(route('login'), ['email' => $user->email, 'password' => 'Secret-guess-'.$i]);
        }

        $this->assertSame(3, AuditLog::where('action', 'login_failed')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'login_locked_out', 'details' => "Too many failed logins for {$user->email}"]);
        $this->assertFalse(AuditLog::where('details', 'like', '%Secret-guess%')->exists());
    }

    public function test_blocked_access_to_another_users_record_is_logged()
    {
        $proposal = Proposal::factory()->create();
        $intruder = User::factory()->sender()->create();

        $this->actingAs($intruder)->getJson(route('proposals.file', $proposal))->assertForbidden();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'access_denied',
            'user_id' => $intruder->id,
            'details' => "GET api/v1/proposals/{$proposal->id}/file",
        ]);
    }

    public function test_production_never_runs_with_debug_pages_and_uses_https()
    {
        $this->app['env'] = 'production';
        config(['app.debug' => true]);

        $this->app->getProvider(AppServiceProvider::class)->boot();

        $this->assertFalse(config('app.debug'));
        $this->assertStringStartsWith('https://', url('/'));
    }

    public function test_cors_never_allows_a_wildcard_origin_with_credentials()
    {
        putenv('CORS_ALLOWED_ORIGINS=*, https://wgad.example.edu');

        try {
            $cors = require config_path('cors.php');
        } finally {
            putenv('CORS_ALLOWED_ORIGINS');
        }

        $this->assertTrue($cors['supports_credentials']);
        $this->assertSame(['https://wgad.example.edu'], $cors['allowed_origins']);
    }

    public function test_the_built_app_is_served_for_app_paths_with_a_content_security_policy()
    {
        $index = (string) tempnam(sys_get_temp_dir(), 'spa');
        file_put_contents($index, '<!doctype html><div id="root"></div>');
        config(['wgad.spa_index' => $index]);

        $response = $this->get('/admin/users?status=pending');

        $response->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertHeader('Cache-Control', 'must-revalidate, no-cache, private')
            ->assertSee('<div id="root"></div>', false);
        $this->assertStringContainsString("script-src 'self'", (string) $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("frame-ancestors 'self'", (string) $response->headers->get('Content-Security-Policy'));

        // Unknown API paths stay JSON 404s instead of returning the app page.
        $this->getJson('/api/v1/does-not-exist')->assertNotFound()->assertJsonPath('errors.0.status', 404);

        unlink($index);
    }

    public function test_without_a_build_app_paths_open_on_the_vite_dev_server()
    {
        config(['wgad.spa_index' => storage_path('framework/testing/no-such-index.html')]);

        $this->get('/scoring/5?tab=ai')->assertRedirect('http://localhost:5173/scoring/5?tab=ai');
        $this->get('/')->assertRedirect('http://localhost:5173');
    }
}
