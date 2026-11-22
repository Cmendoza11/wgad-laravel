<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Guided tours: each one shows once per account, can be started again from Settings, and the administrator decides
 * whether they start by themselves.
 */
class WalkthroughTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_user_has_finished_no_tour_and_tours_start_by_themselves()
    {
        $user = User::factory()->sender()->create();

        $this->actingAs($user)->getJson(route('user'))
            ->assertOk()
            ->assertJsonPath('user.walkthrough.completed', [])
            ->assertJsonPath('user.walkthrough.auto_start', true);
    }

    public function test_finishing_a_tour_is_remembered_once()
    {
        $user = User::factory()->scorer()->create();

        $this->actingAs($user)->postJson(route('walkthrough.complete', 'scorer'))->assertOk();
        $this->actingAs($user)->postJson(route('walkthrough.complete', 'scorer'))->assertOk();
        $this->actingAs($user)->postJson(route('walkthrough.complete', 'scoring-page'))->assertOk();
        $this->actingAs($user)->postJson(route('walkthrough.complete', 'scorer-inbox'))->assertOk()->assertJsonPath('completed', ['scorer', 'scoring-page', 'scorer-inbox']);

        $this->assertSame(['scorer', 'scoring-page', 'scorer-inbox'], $user->fresh()->walkthrough_completed);
        $this->actingAs($user)->getJson(route('user'))->assertJsonPath('user.walkthrough.completed', ['scorer', 'scoring-page', 'scorer-inbox']);
    }

    public function test_an_unknown_tour_is_not_found()
    {
        $user = User::factory()->sender()->create();

        $this->actingAs($user)->postJson(route('walkthrough.complete', 'anything'))->assertNotFound();

        $this->assertNull($user->fresh()->walkthrough_completed);
    }

    public function test_starting_over_shows_every_tour_again_or_only_the_chosen_one()
    {
        $user = User::factory()->scorer()->create(['walkthrough_completed' => ['scorer', 'scoring-page']]);

        $this->actingAs($user)->deleteJson(route('walkthrough.reset', ['tour' => 'scoring-page']))->assertOk()->assertJsonPath('completed', ['scorer']);
        $this->actingAs($user)->deleteJson(route('walkthrough.reset'))->assertOk()->assertJsonPath('completed', []);

        $this->assertSame([], $user->fresh()->walkthrough_completed);
    }

    public function test_starting_over_rejects_an_unknown_tour()
    {
        $user = User::factory()->sender()->create(['walkthrough_completed' => ['proponent']]);

        $this->actingAs($user)->deleteJson(route('walkthrough.reset', ['tour' => 'nope']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tour' => 'The selected tour is invalid.']);

        $this->assertSame(['proponent'], $user->fresh()->walkthrough_completed);
    }

    public function test_the_administrator_can_stop_tours_from_starting_by_themselves()
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->putJson(route('admin.settings.update'), [...Settings::all(), 'walkthrough_enabled' => false])->assertOk();

        $this->actingAs(User::factory()->sender()->create())->getJson(route('user'))
            ->assertJsonPath('user.walkthrough.auto_start', false);
    }

    public function test_guests_cannot_record_tours_and_user_lists_do_not_show_them()
    {
        $this->postJson(route('walkthrough.complete', 'proponent'))->assertUnauthorized();

        User::factory()->sender()->create(['walkthrough_completed' => ['proponent']]);
        $this->actingAs(User::factory()->admin()->create())->getJson(route('admin.users.index'))
            ->assertOk()
            ->assertJsonMissingPath('users.data.0.walkthrough_completed');
    }
}
