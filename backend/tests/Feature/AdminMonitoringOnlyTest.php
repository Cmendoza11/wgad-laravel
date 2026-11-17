<?php

namespace Tests\Feature;

use App\Models\Proposal;
use App\Models\Question;
use App\Models\User;
use App\Services\Gad\QuestionSync;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The administrator monitors and manages the evaluation but never scores: scoring belongs to the scorers.
 */
class AdminMonitoringOnlyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $scorer;

    private Proposal $grading;

    private Proposal $pending;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        app(QuestionSync::class)->sync();
        Settings::put(['auto_assign_scorer' => false]);

        $this->admin = User::factory()->admin()->create();
        $this->scorer = User::factory()->scorer()->create();
        $this->grading = Proposal::factory()->grading($this->scorer)->create();
        $this->pending = Proposal::factory()->create(['assigned_scorer_id' => $this->scorer->id]);
    }

    public function test_the_admin_cannot_use_any_scoring_action()
    {
        $question = Question::active()->whereNotNull('parent_code')->first() ?? Question::active()->first();
        $grading = $this->grading;
        $pending = $this->pending;

        $requests = [
            ['getJson', route('scoring.index')],
            ['getJson', route('scoring.proposals.index')],
            ['getJson', route('scoring.history')],
            ['getJson', route('scoring.show', $grading)],
            ['putJson', route('scoring.scores.save', [$grading, $question]), ['score' => 0]],
            ['postJson', route('scoring.scores.reset', [$grading, $question])],
            ['postJson', route('scoring.ai.run', $grading)],
            ['postJson', route('scoring.ai.accept-all', $grading)],
            ['postJson', route('scoring.finalize', $grading)],
            ['postJson', route('scoring.proposals.accept', $pending)],
            ['postJson', route('scoring.proposals.reject', $pending), ['reason' => 'incomplete']],
            ['postJson', route('scoring.proposals.transfer'), ['proposal_ids' => [$pending->id], 'scorer_id' => $this->scorer->id]],
            ['deleteJson', route('scoring.destroy', $grading)],
        ];

        foreach ($requests as $request) {
            [$method, $url] = $request;
            $this->actingAs($this->admin)->{$method}($url, $request[2] ?? [])->assertForbidden();
        }

        $this->assertDatabaseMissing('proposal_scores', ['proposal_id' => $grading->id]);
        $this->assertNotSoftDeleted($grading);
        $this->assertSame('pending', $pending->fresh()->status->value);
    }

    public function test_the_admin_still_monitors_and_manages_proposals()
    {
        $this->actingAs($this->admin)->getJson(route('admin.proposals.index'))->assertOk();
        $this->actingAs($this->admin)->getJson(route('proposals.results', $this->grading))->assertOk();
        $this->actingAs($this->admin)->getJson(route('admin.dashboard'))->assertOk();

        // Management: handing a proposal to a scorer is still the administrator's job.
        $other = User::factory()->scorer()->create();
        $this->actingAs($this->admin)
            ->patchJson(route('admin.proposals.assign', $this->pending), ['scorer_id' => $other->id])
            ->assertOk();
        $this->assertSame($other->id, $this->pending->fresh()->assigned_scorer_id);
    }

    public function test_an_administrator_cannot_be_assigned_as_the_scorer()
    {
        $this->actingAs($this->admin)
            ->patchJson(route('admin.proposals.assign', $this->pending), ['scorer_id' => $this->admin->id])
            ->assertJsonValidationErrors('scorer_id');
    }

    public function test_the_assigned_scorer_still_scores()
    {
        $question = Question::active()->whereNotNull('parent_code')->first() ?? Question::active()->first();

        $this->actingAs($this->scorer)
            ->putJson(route('scoring.scores.save', [$this->grading, $question]), ['score' => 0])
            ->assertOk();
    }
}
