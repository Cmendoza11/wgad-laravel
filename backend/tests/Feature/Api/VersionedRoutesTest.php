<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Every API endpoint is versioned: the web app's endpoints and the public REST API all live under /api/v1.
 */
class VersionedRoutesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_api_route_is_under_api_v1(): void
    {
        $unversioned = collect(Route::getRoutes()->getRoutes())
            // The only route left at /api/... forwards to /api/v1/... and serves nothing itself.
            ->reject(fn ($route) => $route->getName() === 'api.unversioned-redirect')
            ->map(fn ($route) => $route->uri())
            ->filter(fn (string $uri) => $uri === 'api' || str_starts_with($uri, 'api/'))
            ->reject(fn (string $uri) => $uri === 'api/v1' || str_starts_with($uri, 'api/v1/'))
            ->values()
            ->all();

        $this->assertSame([], $unversioned);
    }

    public function test_old_unversioned_paths_forward_to_api_v1_keeping_method_and_query(): void
    {
        $this->getJson('/api/app-info')->assertStatus(307)->assertRedirect('/api/v1/app-info');
        $this->getJson('/api/admin/proposals?status=pending&page=2')->assertRedirect('/api/v1/admin/proposals?status=pending&page=2');
        $this->postJson('/api/login', [])->assertStatus(307)->assertRedirect('/api/v1/login');
        $this->getJson('/api/v1/app-info')->assertOk();
        $this->getJson('/api/v1/nothing-here')->assertNotFound();
    }

    public function test_every_method_is_forwarded_with_a_307_so_browsers_resend_the_same_request(): void
    {
        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            $this->{$method.'Json'}('/api/scoring/5/scores/7', ['score' => 1])
                ->assertStatus(307)
                ->assertRedirect('/api/v1/scoring/5/scores/7');
        }
    }

    public function test_the_web_app_signs_in_through_api_v1(): void
    {
        $user = User::factory()->sender()->create(['password' => 'Secret-pass1!']);

        $this->getJson('/api/v1/user')->assertUnauthorized();
        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'Secret-pass1!'])->assertOk();
        $this->getJson('/api/v1/user')->assertOk()->assertJsonPath('user.email', $user->email);
    }
}
