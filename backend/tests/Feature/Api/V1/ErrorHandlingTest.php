<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ErrorHandlingTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_api_error_has_the_standard_shape()
    {
        $admin = User::factory()->admin()->create();

        $this->getJson('/api/v1/proposals')
            ->assertExactJson(['errors' => [['status' => 401, 'message' => 'Unauthenticated.', 'source' => '']]]);

        $this->actingAsApi($admin)->getJson('/api/v1/proposals/999999')
            ->assertExactJson(['errors' => [['status' => 404, 'message' => 'The resource cannot be found.', 'source' => 'Proposal']]]);

        $this->actingAsApi($admin)->getJson('/api/v1/nothing')
            ->assertExactJson(['errors' => [['status' => 404, 'message' => 'The URL does not exist.', 'source' => 'Route']]]);

        $this->actingAsApi($admin)->deleteJson('/api/v1/auth/me')
            ->assertStatus(405)
            ->assertJsonPath('errors.0.status', 405);

        $this->actingAsApi($admin)->postJson('/api/v1/users', ['data' => ['attributes' => ['name' => 'X']]])
            ->assertApiErrors(['data.attributes.email', 'data.attributes.role', 'data.attributes.password'])
            ->assertJsonMissingPath('message');
    }

    public function test_server_errors_hide_their_details_unless_debugging()
    {
        Route::middleware('api')->get('api/v1/boom', fn () => throw new RuntimeException('SQLSTATE secret details'));

        config(['app.debug' => false]);
        $this->getJson('/api/v1/boom')
            ->assertStatus(500)
            ->assertExactJson(['errors' => [['status' => 500, 'message' => 'Server error. Please try again later.', 'source' => '']]]);

        config(['app.debug' => true]);
        $this->getJson('/api/v1/boom')
            ->assertStatus(500)
            ->assertJsonPath('errors.0.message', 'SQLSTATE secret details')
            ->assertJsonPath('errors.0.source', fn (string $source) => str_starts_with($source, 'ErrorHandlingTest.php:'));
    }

    public function test_the_web_apps_api_keeps_laravels_own_error_format()
    {
        $this->postJson('/api/v1/register', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'email'])
            ->assertJsonStructure(['message', 'errors' => ['name']]);
    }
}
