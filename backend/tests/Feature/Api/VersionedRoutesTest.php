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
            ->map(fn ($route) => $route->uri())
            ->filter(fn (string $uri) => $uri === 'api' || str_starts_with($uri, 'api/'))
            ->reject(fn (string $uri) => $uri === 'api/v1' || str_starts_with($uri, 'api/v1/'))
            ->values()
            ->all();

        $this->assertSame([], $unversioned);
    }

    public function test_the_old_unversioned_paths_are_gone(): void
    {
        $this->getJson('/api/app-info')->assertNotFound();
        $this->getJson('/api/v1/app-info')->assertOk();
    }

    public function test_the_web_app_signs_in_through_api_v1(): void
    {
        $user = User::factory()->sender()->create(['password' => 'Secret-pass1!']);

        $this->getJson('/api/v1/user')->assertUnauthorized();
        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'Secret-pass1!'])->assertOk();
        $this->getJson('/api/v1/user')->assertOk()->assertJsonPath('user.email', $user->email);
    }
}
