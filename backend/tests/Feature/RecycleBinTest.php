<?php

namespace Tests\Feature;

use App\Models\DeletedRecord;
use App\Models\Office;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Admin → Recycle Bin: every deleted account, proposal and college/office is copied to deleted_records and can
 * be restored from there.
 */
class RecycleBinTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    public function test_deleting_an_account_keeps_a_copy_without_its_password()
    {
        $user = User::factory()->scorer()->create(['name' => 'Ana Reyes', 'email' => 'ana@example.com']);

        $this->actingAs($this->admin)->deleteJson(route('admin.users.destroy', $user))->assertOk();

        $entry = DeletedRecord::sole();
        $this->assertSame('user', $entry->record_type);
        $this->assertSame($user->id, $entry->record_id);
        $this->assertSame('Ana Reyes (ana@example.com)', $entry->label);
        $this->assertSame($this->admin->id, $entry->deleted_by);
        $this->assertSame('ana@example.com', $entry->snapshot['email']);
        $this->assertArrayNotHasKey('password', $entry->snapshot);
        $this->assertArrayNotHasKey('remember_token', $entry->snapshot);
    }

    public function test_a_withdrawn_proposal_and_a_deleted_office_are_kept_too()
    {
        $proposal = Proposal::factory()->create(['title' => 'Women in Agriculture']);
        $this->actingAs($proposal->sender)->deleteJson(route('sender.proposals.destroy', $proposal))->assertOk();

        $office = Office::factory()->create(['code' => 'CAS', 'name' => 'College of Arts and Sciences']);
        $this->actingAs($this->admin)->deleteJson(route('admin.offices.destroy', $office))->assertOk();

        $this->assertDatabaseHas('deleted_records', ['record_type' => 'proposal', 'label' => 'Women in Agriculture', 'deleted_by' => $proposal->sender_id]);
        $this->assertDatabaseHas('deleted_records', ['record_type' => 'office', 'label' => 'CAS – College of Arts and Sciences', 'deleted_by' => $this->admin->id]);
    }

    public function test_the_admin_sees_what_was_deleted_by_whom()
    {
        $user = User::factory()->create(['name' => 'Ana Reyes']);
        $this->actingAs($this->admin)->deleteJson(route('admin.users.destroy', $user));

        $this->actingAs($this->admin)->getJson(route('admin.recycle-bin.index'))
            ->assertOk()
            ->assertJsonPath('records.data.0.type', 'user')
            ->assertJsonPath('records.data.0.label', "Ana Reyes ({$user->email})")
            ->assertJsonPath('records.data.0.deleted_by.name', $this->admin->name)
            ->assertJsonPath('records.data.0.restored_at', null)
            ->assertJsonPath('records.data.0.can_restore', true);
    }

    public function test_an_account_is_restored_from_the_bin_as_pending()
    {
        $user = User::factory()->scorer()->create();
        $this->actingAs($this->admin)->deleteJson(route('admin.users.destroy', $user));
        $entry = DeletedRecord::sole();

        $this->actingAs($this->admin)->postJson(route('admin.recycle-bin.restore', $entry))
            ->assertOk()
            ->assertJsonPath('message', "{$user->name} was restored as pending. Approve the account to let them sign in again.");

        $this->assertNotSoftDeleted($user);
        $this->assertFalse($user->fresh()->is_active);
        $entry->refresh();
        $this->assertNotNull($entry->restored_at);
        $this->assertSame($this->admin->id, $entry->restored_by);
        $this->assertDatabaseHas('audit_logs', ['action' => 'record_restored']);
    }

    public function test_a_withdrawn_proposal_comes_back()
    {
        $proposal = Proposal::factory()->create();
        $this->actingAs($proposal->sender)->deleteJson(route('sender.proposals.destroy', $proposal));

        $this->actingAs($this->admin)->postJson(route('admin.recycle-bin.restore', DeletedRecord::sole()))->assertOk();

        $this->assertNotSoftDeleted($proposal);
    }

    public function test_a_deleted_office_is_recreated_with_its_old_id()
    {
        $office = Office::factory()->create(['code' => 'CAS', 'name' => 'College of Arts and Sciences']);
        $this->actingAs($this->admin)->deleteJson(route('admin.offices.destroy', $office));
        $this->assertModelMissing($office);

        $this->actingAs($this->admin)->postJson(route('admin.recycle-bin.restore', DeletedRecord::sole()))
            ->assertOk()
            ->assertJsonPath('message', 'CAS – College of Arts and Sciences was restored.');

        $this->assertDatabaseHas('offices', ['id' => $office->id, 'code' => 'CAS', 'name' => 'College of Arts and Sciences']);
    }

    public function test_an_office_cannot_come_back_once_its_code_is_taken_again()
    {
        $office = Office::factory()->create(['code' => 'CAS']);
        $this->actingAs($this->admin)->deleteJson(route('admin.offices.destroy', $office));
        Office::factory()->create(['code' => 'CAS']);

        $this->actingAs($this->admin)->postJson(route('admin.recycle-bin.restore', DeletedRecord::sole()))
            ->assertJsonValidationErrors(['record' => 'Another college or office now uses the code CAS']);
    }

    public function test_an_entry_is_restored_only_once_even_from_the_users_page()
    {
        $user = User::factory()->create();
        $this->actingAs($this->admin)->deleteJson(route('admin.users.destroy', $user));

        // Restored from Users → Deleted instead of the bin: the bin entry is closed as well.
        $this->actingAs($this->admin)->postJson(route('admin.users.restore', $user))->assertOk();
        $entry = DeletedRecord::sole();
        $this->assertNotNull($entry->restored_at);

        $this->actingAs($this->admin)->postJson(route('admin.recycle-bin.restore', $entry))
            ->assertJsonValidationErrors(['record' => 'already restored']);
    }

    public function test_only_admins_open_the_recycle_bin()
    {
        $scorer = User::factory()->scorer()->create();

        $this->actingAs($scorer)->getJson(route('admin.recycle-bin.index'))->assertForbidden();
    }
}
