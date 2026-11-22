<?php

namespace Tests\Feature;

use App\Models\Proposal;
use App\Models\User;
use App\Services\Gad\Ai\AiRunStore;
use App\Services\Gad\QuestionSync;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    public function test_admin_can_read_and_change_settings()
    {
        $this->actingAs($this->admin)->getJson(route('admin.settings.index'))
            ->assertOk()
            ->assertJsonPath('settings.institution_name', 'Mindoro State University')
            ->assertJsonPath('settings.campus_name', 'Bongabong Campus')
            ->assertJsonPath('settings.ai_enabled', true)
            ->assertJsonPath('settings.auto_assign_scorer', true)
            ->assertJsonPath('settings.login_lockout_enabled', true)
            ->assertJsonPath('settings.login_max_attempts', 3)
            ->assertJsonPath('settings.login_lockout_minutes', 2)
            ->assertJsonStructure(['settings', 'aiAvailable', 'activeScorers']);

        $this->actingAs($this->admin)->putJson(route('admin.settings.update'), [
            'institution_name' => 'Mindoro State University',
            'campus_name' => 'Bongabong Campus',
            'office_name' => 'GAD Focal Point System',
            'auto_assign_scorer' => true,
            'main_scorer_id' => 0,
            'max_active_scorers' => '5',
            'ai_enabled' => false,
            'login_lockout_enabled' => true,
            'login_max_attempts' => 3,
            'login_lockout_minutes' => 2,
            'two_factor_enabled' => false,
            'walkthrough_enabled' => true,
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Settings saved.')
            ->assertJsonPath('settings.office_name', 'GAD Focal Point System')
            ->assertJsonPath('settings.max_active_scorers', 5)
            ->assertJsonPath('settings.ai_enabled', false);

        $this->assertDatabaseHas('audit_logs', ['action' => 'settings_updated', 'details' => 'Changed office_name, max_active_scorers, ai_enabled']);
    }

    public function test_invalid_settings_are_rejected()
    {
        $this->actingAs($this->admin)->putJson(route('admin.settings.update'), [
            'institution_name' => '',
            'campus_name' => 'Bongabong Campus',
            'office_name' => 'GAD Office',
            'max_active_scorers' => 0,
            'ai_enabled' => 'sometimes',
        ])->assertJsonValidationErrors(['institution_name', 'max_active_scorers', 'ai_enabled']);

        $this->assertDatabaseCount('settings', 0);
    }

    public function test_only_admins_can_see_or_change_settings()
    {
        $scorer = User::factory()->scorer()->create();

        $this->actingAs($scorer)->getJson(route('admin.settings.index'))->assertForbidden();
        $this->actingAs($scorer)->putJson(route('admin.settings.update'), ['campus_name' => 'X'])->assertForbidden();
    }

    public function test_app_info_is_public_and_follows_the_saved_settings()
    {
        Settings::put(['campus_name' => 'Calapan City Campus'], $this->admin->id);

        $this->getJson(route('app-info'))
            ->assertOk()
            ->assertExactJson([
                'institution' => 'Mindoro State University',
                'campus' => 'Calapan City Campus',
                'office' => 'Gender and Development (GAD) Office',
                'aiLocal' => false,
                'aiProvider' => 'Anthropic Claude',
                'googleLogin' => false,
            ]);
    }

    public function test_the_saved_scorer_limit_applies_when_approving_accounts()
    {
        Settings::put(['max_active_scorers' => 1], $this->admin->id);
        User::factory()->scorer()->create();
        $waiting = User::factory()->scorer()->inactive()->create();

        $this->actingAs($this->admin)
            ->patchJson(route('admin.users.update', $waiting), ['is_active' => true])
            ->assertJsonValidationErrors(['user' => 'The limit of 1 active GAD scorers has been reached.']);
    }

    public function test_turning_ai_off_stops_ai_scoring_even_with_an_api_key()
    {
        Storage::fake('local');
        app(QuestionSync::class)->sync();
        config(['services.anthropic.key' => 'test-key']);
        Settings::put(['ai_enabled' => false], $this->admin->id);

        $scorer = User::factory()->scorer()->create();
        $proposal = Proposal::factory()->grading($scorer)->create(['original_filename' => 'proposal.docx']);

        $this->actingAs($scorer)
            ->postJson(route('scoring.ai.run', $proposal), ['target' => 'all'])
            ->assertJsonValidationErrors(['ai' => 'AI scoring is turned off by the administrator']);

        $this->actingAs($scorer)->getJson(route('scoring.show', $proposal))->assertJsonPath('ai.configured', false);
        $this->assertNull(app(AiRunStore::class)->get($proposal->id));
    }

    public function test_login_lockout_limits_must_stay_within_safe_bounds()
    {
        $this->actingAs($this->admin)->putJson(route('admin.settings.update'), $this->settingsWith([
            'login_max_attempts' => 1,
            'login_lockout_minutes' => 0,
        ]))->assertJsonValidationErrors(['login_max_attempts', 'login_lockout_minutes']);

        $this->actingAs($this->admin)->putJson(route('admin.settings.update'), $this->settingsWith([
            'login_max_attempts' => 11,
            'login_lockout_minutes' => 61,
        ]))->assertJsonValidationErrors(['login_max_attempts', 'login_lockout_minutes']);
    }

    public function test_the_admin_can_change_how_many_attempts_lock_sign_in_and_for_how_long()
    {
        $this->actingAs($this->admin)->putJson(route('admin.settings.update'), $this->settingsWith([
            'login_max_attempts' => 5,
            'login_lockout_minutes' => 10,
        ]))->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings_updated', 'details' => 'Changed login_max_attempts, login_lockout_minutes']);
        auth()->guard('web')->logout();

        $user = User::factory()->create();
        foreach (range(1, 4) as $i) {
            $this->postJson(route('login'), ['email' => $user->email, 'password' => 'wrong'])->assertUnprocessable();
        }
        $this->postJson(route('login'), ['email' => $user->email, 'password' => 'wrong'])
            ->assertTooManyRequests()
            ->assertJsonPath('retry_after', 600);
    }

    public function test_turning_the_lockout_off_lets_failed_logins_continue_without_locking()
    {
        Settings::put(['login_lockout_enabled' => false]);
        $user = User::factory()->create();

        foreach (range(1, 6) as $i) {
            $this->postJson(route('login'), ['email' => $user->email, 'password' => 'wrong'])
                ->assertUnprocessable()
                ->assertJsonPath('errors.email.0', 'Invalid email or password.');
        }

        $this->postJson(route('login'), ['email' => $user->email, 'password' => 'password'])->assertOk();
    }

    public function test_turning_the_lockout_off_releases_accounts_that_are_already_locked()
    {
        $user = User::factory()->create();
        foreach (range(1, 3) as $i) {
            $this->postJson(route('login'), ['email' => $user->email, 'password' => 'wrong']);
        }
        $this->postJson(route('login'), ['email' => $user->email, 'password' => 'password'])->assertTooManyRequests();

        Settings::put(['login_lockout_enabled' => false]);

        $this->postJson(route('login'), ['email' => $user->email, 'password' => 'password'])->assertOk();
    }

    /**
     * A full, valid settings form with some values replaced.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function settingsWith(array $overrides): array
    {
        return array_merge(Settings::all(), $overrides);
    }
}
