<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_api_root_redirects_to_the_frontend()
    {
        $this->get('/')->assertRedirect('http://localhost:5173');
    }

    public function test_role_endpoints_are_protected()
    {
        $sender = User::factory()->sender()->create();

        $this->getJson(route('admin.dashboard'))->assertUnauthorized();
        $this->actingAs($sender)->getJson(route('admin.dashboard'))->assertForbidden();
        $this->actingAs($sender)->getJson(route('scoring.index'))->assertForbidden();
        $this->actingAs(User::factory()->scorer()->create())->getJson(route('admin.users.index'))->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())
            ->getJson(route('admin.dashboard'))
            ->assertOk()
            ->assertJsonStructure(['kpis', 'ratings', 'workload', 'recentActivity']);
    }
}
