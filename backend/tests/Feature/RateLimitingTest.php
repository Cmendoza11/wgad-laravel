<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Brute-force and flooding protection beyond the per-IP limits in HttpHardeningTest.
 */
class RateLimitingTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_account_cannot_be_guessed_from_many_addresses()
    {
        $user = User::factory()->create();

        // A new address each time, so neither the per-IP limit nor the per-account-and-IP lockout applies.
        foreach (range(1, 10) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])
                ->postJson(route('login'), ['email' => $user->email, 'password' => 'Wrong-guess-'.$i])
                ->assertUnprocessable();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.99'])
            ->postJson(route('login'), ['email' => $user->email, 'password' => 'Wrong-guess-11'])
            ->assertTooManyRequests();
    }

    public function test_current_password_cannot_be_guessed_from_a_signed_in_session()
    {
        $user = User::factory()->create();

        foreach (range(1, 5) as $i) {
            $this->actingAs($user)->putJson(route('password.update'), [
                'current_password' => 'Wrong-guess-'.$i,
                'password' => 'Bongabong#2026',
                'password_confirmation' => 'Bongabong#2026',
            ])->assertUnprocessable();
        }

        $this->actingAs($user)->putJson(route('password.update'), [
            'current_password' => 'Wrong-guess-6',
            'password' => 'Bongabong#2026',
            'password_confirmation' => 'Bongabong#2026',
        ])->assertTooManyRequests();
    }

    public function test_versioned_api_uploads_are_rate_limited()
    {
        $sender = User::factory()->sender()->create();

        // Invalid bodies still count: the limiter runs before validation, so floods never reach the parser.
        foreach (range(1, 10) as $i) {
            $this->actingAsApi($sender)->postJson('/api/v1/proposals', [])->assertUnprocessable();
        }

        $this->actingAsApi($sender)->postJson('/api/v1/proposals', [])->assertTooManyRequests();
    }

    public function test_report_exports_are_rate_limited()
    {
        $admin = User::factory()->admin()->create();

        foreach (range(1, 10) as $i) {
            $this->actingAs($admin)->get(route('admin.proposals.export'))->assertOk();
        }

        $this->actingAs($admin)->get(route('admin.proposals.export'))->assertTooManyRequests();
    }

    public function test_hitting_a_limit_is_logged_once_per_minute()
    {
        foreach (range(1, 20) as $i) {
            $this->postJson(route('login'), ['email' => "guess{$i}@example.com", 'password' => 'wrong']);
        }

        $this->postJson(route('login'), ['email' => 'guess21@example.com', 'password' => 'wrong'])->assertTooManyRequests();
        $this->postJson(route('login'), ['email' => 'guess22@example.com', 'password' => 'wrong'])->assertTooManyRequests();

        $this->assertSame(1, AuditLog::where('action', 'rate_limited')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'rate_limited', 'details' => 'POST api/v1/login']);
    }

    public function test_every_public_route_is_rate_limited()
    {
        foreach (Route::getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            $throttled = collect($middleware)->contains(fn ($m) => is_string($m) && str_starts_with($m, 'throttle'))
                || in_array('api', $middleware, true);

            // Laravel's own health check and package routes are out of scope.
            if (in_array($route->uri(), ['up', 'sanctum/csrf-cookie'], true) || str_starts_with($route->uri(), 'storage/') || str_starts_with($route->uri(), 'docs')) {
                continue;
            }

            $this->assertTrue($throttled, "Route [{$route->methods()[0]} {$route->uri()}] has no rate limit.");
        }
    }
}
