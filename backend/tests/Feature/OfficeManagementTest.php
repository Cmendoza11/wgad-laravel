<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OfficeManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    public function test_admin_can_add_rename_and_deactivate_offices()
    {
        $this->actingAs($this->admin)
            ->postJson(route('admin.offices.store'), ['name' => ' College of Teacher Education ', 'code' => 'cte'])
            ->assertCreated();

        $office = Office::firstOrFail();
        $this->assertSame('College of Teacher Education', $office->name);
        $this->assertSame('CTE', $office->code);
        $this->assertTrue($office->is_active);

        $this->actingAs($this->admin)
            ->putJson(route('admin.offices.update', $office), ['name' => 'College of Education', 'code' => 'COE', 'is_active' => false])
            ->assertOk();

        $this->assertFalse($office->fresh()->is_active);
        $this->assertSame('COE', $office->fresh()->code);
        $this->assertDatabaseHas('audit_logs', ['action' => 'office_created']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'office_updated', 'details' => 'Updated COE: name=College of Education, code=COE, is_active=0']);

        $this->actingAs($this->admin)->getJson(route('admin.offices.index'))
            ->assertOk()
            ->assertJsonPath('offices.0.code', 'COE')
            ->assertJsonPath('offices.0.users_count', 0);
    }

    public function test_office_names_and_codes_are_unique_and_codes_are_short_identifiers()
    {
        $existing = Office::factory()->create(['name' => 'College of Business and Management', 'code' => 'CBM']);

        $this->actingAs($this->admin)
            ->postJson(route('admin.offices.store'), ['name' => 'College of Business and Management', 'code' => 'cbm'])
            ->assertJsonValidationErrors(['name', 'code']);

        $this->actingAs($this->admin)
            ->postJson(route('admin.offices.store'), ['name' => 'Another', 'code' => 'BAD CODE!'])
            ->assertJsonValidationErrors(['code' => 'Use letters, numbers']);

        // Saving an office under its own name and code is not a duplicate.
        $this->actingAs($this->admin)
            ->putJson(route('admin.offices.update', $existing), ['name' => $existing->name, 'code' => 'CBM'])
            ->assertOk();
    }

    public function test_offices_in_use_are_kept_and_unused_ones_can_be_deleted()
    {
        $withUsers = Office::factory()->create();
        User::factory()->create(['office_id' => $withUsers->id]);
        $withArchivedProposal = Office::factory()->create();
        Proposal::factory()->create(['office_id' => $withArchivedProposal->id])->delete();
        $unused = Office::factory()->create();

        $this->actingAs($this->admin)->deleteJson(route('admin.offices.destroy', $withUsers))
            ->assertJsonValidationErrors(['office' => 'Deactivate it instead.']);
        $this->actingAs($this->admin)->deleteJson(route('admin.offices.destroy', $withArchivedProposal))
            ->assertJsonValidationErrors('office');

        $this->actingAs($this->admin)->deleteJson(route('admin.offices.destroy', $unused))->assertOk();
        $this->assertModelMissing($unused);
        $this->assertModelExists($withUsers);
    }

    public function test_the_public_office_list_only_offers_active_offices()
    {
        $open = Office::factory()->create(['name' => 'B Office']);
        Office::factory()->inactive()->create(['name' => 'A Closed Office']);

        $this->getJson(route('offices.index'))
            ->assertOk()
            ->assertJsonCount(1, 'offices')
            ->assertJsonPath('offices.0.id', $open->id);
    }

    public function test_only_admins_can_manage_offices()
    {
        $sender = User::factory()->sender()->create();
        $office = Office::factory()->create();

        $this->actingAs($sender)->getJson(route('admin.offices.index'))->assertForbidden();
        $this->actingAs($sender)->postJson(route('admin.offices.store'), ['name' => 'X', 'code' => 'X'])->assertForbidden();
        $this->actingAs($sender)->deleteJson(route('admin.offices.destroy', $office))->assertForbidden();
        $this->assertModelExists($office);
    }
}
