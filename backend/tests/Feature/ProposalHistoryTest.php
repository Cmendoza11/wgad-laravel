<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Models\Proposal;
use App\Models\Question;
use App\Models\User;
use App\Services\Gad\QuestionSync;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesDocxFiles;
use Tests\TestCase;

/**
 * GET /proposals/{proposal}/history: the proponent follows the steps of their proposal; the GAD office also sees
 * the internal work, down to every score change.
 */
class ProposalHistoryTest extends TestCase
{
    use CreatesDocxFiles, RefreshDatabase;

    private User $scorer;

    private User $sender;

    private Proposal $proposal;

    private Question $item;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        app(QuestionSync::class)->sync();
        Settings::put(['auto_assign_scorer' => false]);

        $office = Office::factory()->create();
        $admin = User::factory()->admin()->create();
        $this->scorer = User::factory()->scorer()->create();
        $this->sender = User::factory()->sender()->create(['office_id' => $office->id]);

        $this->actingAs($this->sender)->postJson(route('sender.proposals.store'), [
            'title' => 'Women in Agriculture',
            'office_id' => $office->id,
            'budget' => 150000,
            'file' => $this->docxUpload(),
        ])->assertSuccessful();
        $this->proposal = Proposal::firstOrFail();

        $this->actingAs($admin)->patchJson(route('admin.proposals.assign', $this->proposal), ['scorer_id' => $this->scorer->id])->assertSuccessful();

        $this->item = Question::where('item_code', '3.1')->firstOrFail();
        $score = fn (float $value) => $this->actingAs($this->scorer)
            ->putJson(route('scoring.scores.save', [$this->proposal, $this->item]), ['score' => $value])
            ->assertSuccessful();
        $score(0.5);
        $score(1);
        // Saving only a comment is not a score change.
        $this->actingAs($this->scorer)
            ->putJson(route('scoring.scores.save', [$this->proposal, $this->item]), ['score' => 1, 'comment' => 'Clear analysis.'])
            ->assertSuccessful();
    }

    public function test_the_scorer_sees_every_step_and_every_score_change_newest_first(): void
    {
        $events = $this->actingAs($this->scorer)->getJson(route('proposals.history', $this->proposal))->assertOk()->json('events');

        $this->assertSame(['score_changed', 'score_changed', 'scorer_assigned', 'proposal_submitted'], array_column($events, 'action'));
        $this->assertSame('Item 3.1: 0.5 → 1', $events[0]['details']);
        $this->assertSame('Item 3.1: not scored → 0.5', $events[1]['details']);
        $this->assertSame($this->scorer->name, $events[0]['by']['name']);
        $this->assertSame('scorer', $events[0]['by']['role']);
    }

    public function test_the_proponent_sees_the_steps_of_their_proposal_but_not_the_internal_work(): void
    {
        $events = $this->actingAs($this->sender)->getJson(route('proposals.history', $this->proposal))->assertOk()->json('events');

        $this->assertSame(['proposal_submitted'], array_column($events, 'action'));
        $this->assertSame('Submitted', $events[0]['title']);
        $this->assertNull($events[0]['details']);
    }

    public function test_another_proponent_cannot_read_the_history(): void
    {
        $stranger = User::factory()->sender()->create();

        $this->actingAs($stranger)->getJson(route('proposals.history', $this->proposal))->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson(route('proposals.history', $this->proposal))->assertUnauthorized();
    }
}
