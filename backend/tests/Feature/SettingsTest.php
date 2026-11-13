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
            ->assertJsonStructure(['settings', 'aiAvailable', 'activeScorers']);

        $this->actingAs($this->admin)->putJson(route('admin.settings.update'), [
            'institution_name' => 'Mindoro State University',
            'campus_name' => 'Bongabong Campus',
            'office_name' => 'GAD Focal Point System',
            'max_active_scorers' => '5',
            'ai_enabled' => false,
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
}
