<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Models\Proposal;
use App\Models\User;
use App\Notifications\OneTimePasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Admin → Users: add, edit and delete accounts (approve, deactivate and role changes are covered elsewhere).
 */
class AdminUserCrudTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        config(['mail.default' => 'smtp']);
        $this->admin = User::factory()->admin()->create();
    }

    public function test_an_admin_adds_an_active_account_and_its_one_time_password_is_e_mailed()
    {
        $office = Office::factory()->create();

        $this->actingAs($this->admin)->postJson(route('admin.users.store'), [
            'name' => 'Liza Soberano',
            'email' => 'Liza@Example.com',
            'role' => 'sender',
            'office_id' => $office->id,
            'is_active' => true,
        ])->assertCreated()->assertJsonPath('message', 'Liza Soberano added. A one-time password was e-mailed to them.');

        $user = User::where('email', 'liza@example.com')->firstOrFail();
        $this->assertTrue($user->is_active);
        $this->assertTrue($user->must_change_password);
        $this->assertSame($office->id, $user->office_id);
        Notification::assertSentTo($user, OneTimePasswordNotification::class);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user_created', 'user_id' => $this->admin->id]);
    }

    public function test_an_account_added_as_pending_gets_its_one_time_password_when_approved()
    {
        $this->actingAs($this->admin)->postJson(route('admin.users.store'), [
            'name' => 'Pending Scorer',
            'email' => 'pending@example.com',
            'role' => 'scorer',
            'is_active' => false,
        ])->assertCreated()->assertJsonPath('message', 'Pending Scorer added as pending. Approve it to e-mail a one-time password.');

        $user = User::where('email', 'pending@example.com')->firstOrFail();
        Notification::assertNotSentTo($user, OneTimePasswordNotification::class);

        $this->actingAs($this->admin)->patchJson(route('admin.users.update', $user), ['is_active' => true])->assertOk();
        Notification::assertSentTo($user, OneTimePasswordNotification::class);
    }

    public function test_new_accounts_are_validated()
    {
        $taken = User::factory()->create(['email' => 'taken@example.com']);

        $this->actingAs($this->admin)->postJson(route('admin.users.store'), [
            'name' => '',
            'email' => $taken->email,
            'role' => 'sender',
            'is_active' => true,
        ])->assertJsonValidationErrors(['name', 'email', 'office_id']);
    }

    public function test_the_scorer_limit_applies_to_added_accounts()
    {
        config(['wgad.max_active_scorers' => 1]);
        User::factory()->scorer()->create();

        $this->actingAs($this->admin)->postJson(route('admin.users.store'), [
            'name' => 'One Too Many',
            'email' => 'extra@example.com',
            'role' => 'scorer',
            'is_active' => true,
        ])->assertJsonValidationErrors('user');
    }

    public function test_an_admin_edits_name_and_email_and_a_new_email_unlinks_google()
    {
        $user = User::factory()->scorer()->create(['name' => 'Old Name', 'email' => 'old@example.com', 'google_id' => 'google-1']);

        $this->actingAs($this->admin)->patchJson(route('admin.users.update', $user), ['name' => 'New Name', 'email' => 'new@example.com'])
            ->assertOk();

        $user->refresh();
        $this->assertSame('New Name', $user->name);
        $this->assertSame('new@example.com', $user->email);
        $this->assertNull($user->google_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user_updated', 'details' => 'User new@example.com: name=New Name, email=new@example.com, google_id=none']);
    }

    public function test_an_e_mail_already_in_use_is_refused_when_editing()
    {
        User::factory()->create(['email' => 'taken@example.com']);
        $user = User::factory()->create();

        $this->actingAs($this->admin)->patchJson(route('admin.users.update', $user), ['email' => 'taken@example.com'])
            ->assertJsonValidationErrors('email');
    }

    public function test_deleting_is_a_soft_delete_that_keeps_the_name_on_records_and_blocks_sign_in()
    {
        $proposal = Proposal::factory()->create();
        $sender = $proposal->sender;

        $this->actingAs($this->admin)->deleteJson(route('admin.users.destroy', $sender))
            ->assertOk()
            ->assertJsonPath('message', "{$sender->name} was deleted. You can restore the account under Status → Deleted.");

        $this->assertSoftDeleted($sender);
        $this->assertSame($sender->name, $proposal->fresh()->sender->name);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user_deleted', 'details' => "User {$sender->email} deleted (can be restored)"]);

        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->postJson(route('login'), ['email' => $sender->email, 'password' => 'password'])->assertUnprocessable();
        $this->assertGuest('web');
    }

    public function test_your_own_account_and_a_scorer_still_grading_cannot_be_deleted()
    {
        $scorer = User::factory()->scorer()->create();
        Proposal::factory()->grading($scorer)->create();

        $this->actingAs($this->admin)->deleteJson(route('admin.users.destroy', $this->admin))
            ->assertJsonValidationErrors(['user' => 'You cannot delete your own account.']);
        $this->actingAs($this->admin)->deleteJson(route('admin.users.destroy', $scorer))
            ->assertJsonValidationErrors(['user' => 'is still grading 1 proposal(s)']);

        $this->assertNotSoftDeleted($scorer);
        $this->assertNotSoftDeleted($this->admin);
    }

    public function test_deleted_accounts_are_listed_separately_and_restored_as_pending()
    {
        $user = User::factory()->scorer()->create(['name' => 'Ana Reyes']);
        $user->delete();

        $this->actingAs($this->admin)->getJson(route('admin.users.index'))
            ->assertOk()
            ->assertJsonMissing(['name' => 'Ana Reyes']);
        $this->actingAs($this->admin)->getJson(route('admin.users.index', ['status' => 'deleted']))
            ->assertOk()
            ->assertJsonPath('users.data.0.name', 'Ana Reyes')
            ->assertJsonPath('users.data.0.can_delete', false);

        $this->actingAs($this->admin)->postJson(route('admin.users.restore', $user))
            ->assertOk()
            ->assertJsonPath('message', 'Ana Reyes was restored as pending. Approve the account to let them sign in again.');

        $user->refresh();
        $this->assertNotSoftDeleted($user);
        $this->assertFalse($user->is_active);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user_restored']);
        $this->actingAs($this->admin)->postJson(route('admin.users.restore', $user))->assertJsonValidationErrors('user');
    }

    public function test_the_list_tells_which_accounts_can_be_deleted()
    {
        $scorer = User::factory()->scorer()->create();
        Proposal::factory()->grading($scorer)->create();
        $sender = Proposal::factory()->create()->sender;

        $rows = collect($this->actingAs($this->admin)->getJson(route('admin.users.index'))->assertOk()->json('users.data'))->keyBy('id');

        $this->assertTrue($rows[$sender->id]['can_delete']);
        $this->assertFalse($rows[$scorer->id]['can_delete']);
        $this->assertFalse($rows[$this->admin->id]['can_delete']);
    }

    public function test_only_admins_manage_accounts()
    {
        $scorer = User::factory()->scorer()->create();
        $other = User::factory()->create();

        $this->actingAs($scorer)->postJson(route('admin.users.store'), ['name' => 'X', 'email' => 'x@example.com', 'role' => 'admin'])->assertForbidden();
        $this->actingAs($scorer)->deleteJson(route('admin.users.destroy', $other))->assertForbidden();
        $this->assertModelExists($other);
    }
}
