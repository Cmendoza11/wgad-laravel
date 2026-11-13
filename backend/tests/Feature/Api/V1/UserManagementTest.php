<?php

namespace Tests\Feature\Api\V1;

use App\Models\Office;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    /**
     * @return array<string, mixed>
     */
    private function account(array $attributes = [], ?int $officeId = null): array
    {
        return ['data' => [
            'attributes' => $attributes + ['name' => 'Lea Bautista', 'email' => 'lea@example.com', 'role' => 'sender', 'password' => 'Str0ng-Passw0rd!'],
            'relationships' => ['office' => ['data' => ['id' => $officeId ?? Office::factory()->create()->id]]],
        ]];
    }

    public function test_an_administrator_creates_an_active_account_with_a_hashed_password()
    {
        $this->actingAsApi($this->admin)->postJson('/api/v1/users', $this->account())
            ->assertCreated()
            ->assertJsonPath('data.attributes.email', 'lea@example.com')
            ->assertJsonPath('data.attributes.isActive', true)
            ->assertJsonMissingPath('data.attributes.password');

        $user = User::where('email', 'lea@example.com')->firstOrFail();
        $this->assertTrue(Hash::check('Str0ng-Passw0rd!', $user->password));
        $this->assertDatabaseHas('audit_logs', ['action' => 'user_created']);

        $this->actingAsApi($this->admin)->postJson('/api/v1/users', $this->account())->assertJsonValidationErrors('data.attributes.email');
        $this->actingAsApi($this->admin)->postJson('/api/v1/users', $this->account(['email' => 'x@example.com', 'password' => 'weak']))
            ->assertJsonValidationErrors('data.attributes.password');
    }

    public function test_list_filter_and_show_accounts()
    {
        User::factory()->scorer()->inactive()->create(['name' => 'Pending Scorer']);

        $this->actingAsApi($this->admin)->getJson('/api/v1/users?role=scorer&isActive=0')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.name', 'Pending Scorer')
            ->assertJsonPath('data.0.attributes.isActive', false);

        $this->actingAsApi($this->admin)->getJson("/api/v1/users/{$this->admin->id}")
            ->assertOk()
            ->assertJsonPath('data.links.self', route('api.v1.users.show', $this->admin->id));
    }

    public function test_patch_put_and_the_shared_account_rules()
    {
        $pending = User::factory()->sender()->inactive()->create();

        $this->actingAsApi($this->admin)->patchJson("/api/v1/users/{$pending->id}", ['data' => ['attributes' => ['isActive' => true]]])
            ->assertOk()
            ->assertJsonPath('data.attributes.isActive', true);
        $this->assertCount(1, $pending->notifications, 'Approval notification, as in the web admin page.');

        $this->actingAsApi($this->admin)->putJson("/api/v1/users/{$pending->id}", ['data' => ['attributes' => ['name' => 'Only a name']]])
            ->assertJsonValidationErrors(['data.attributes.email', 'data.attributes.role', 'data.attributes.password']);
        $this->actingAsApi($this->admin)->putJson("/api/v1/users/{$pending->id}", $this->account(['email' => $pending->email]))
            ->assertOk()
            ->assertJsonPath('data.attributes.name', 'Lea Bautista');

        $this->actingAsApi($this->admin)->patchJson("/api/v1/users/{$this->admin->id}", ['data' => ['attributes' => ['role' => 'scorer']]])
            ->assertJsonValidationErrors(['user' => 'cannot change your own role']);
    }

    public function test_delete_only_accounts_without_proposals_and_never_yourself()
    {
        $rejected = User::factory()->sender()->inactive()->create();
        $proponent = Proposal::factory()->create()->sender;

        $this->actingAsApi($this->admin)->deleteJson("/api/v1/users/{$rejected->id}")->assertOk();
        $this->assertModelMissing($rejected);

        $this->actingAsApi($this->admin)->deleteJson("/api/v1/users/{$proponent->id}")->assertStatus(409);
        $this->actingAsApi($this->admin)->deleteJson("/api/v1/users/{$this->admin->id}")->assertForbidden();
    }

    public function test_only_administrators_manage_accounts()
    {
        $sender = User::factory()->sender()->create();

        $this->actingAsApi($sender)->getJson('/api/v1/users')->assertForbidden();
        $this->actingAsApi($sender)->getJson("/api/v1/users/{$sender->id}")->assertForbidden();
        $this->actingAsApi($sender)->postJson('/api/v1/users', $this->account())->assertForbidden();
        $this->actingAsApi($sender)->patchJson("/api/v1/users/{$sender->id}", ['data' => ['attributes' => ['role' => 'admin']]])->assertForbidden();
        $this->actingAsApi(User::factory()->scorer()->create())->deleteJson("/api/v1/users/{$sender->id}")->assertForbidden();

        $this->assertSame('sender', $sender->fresh()->role->value);
    }
}
