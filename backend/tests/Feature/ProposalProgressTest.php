<?php

namespace Tests\Feature;

use App\Models\Proposal;
use App\Models\ProposalScore;
use App\Models\Question;
use App\Models\User;
use App\Services\Gad\ProposalGrader;
use App\Services\Gad\QuestionSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The progress line of a proposal (Submitted → Received → Accepted → Scoring → Results returned), shown to the
 * proponent on their list and to the administrator on the proposal list.
 */
class ProposalProgressTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        app(QuestionSync::class)->sync();
    }

    public function test_a_new_proposal_without_a_scorer_waits_for_one()
    {
        $sender = User::factory()->sender()->create();
        Proposal::factory()->for($sender, 'sender')->create(['submitted_at' => '2026-11-20 09:00:00']);

        $steps = $this->senderSteps($sender);

        $this->assertSame(['done', 'current', 'upcoming', 'upcoming', 'upcoming'], array_column($steps, 'state'));
        $this->assertSame('Waiting for a GAD scorer', $steps[1]['detail']);
        $this->assertStringStartsWith('2026-11-20T09:00:00', $steps[0]['at']);
    }

    public function test_a_proposal_offered_to_a_scorer_waits_for_acceptance()
    {
        $sender = User::factory()->sender()->create();
        $scorer = User::factory()->scorer()->create(['name' => 'Ana Reyes']);
        Proposal::factory()->for($sender, 'sender')->create(['assigned_scorer_id' => $scorer->id, 'assigned_at' => now()]);

        $steps = $this->senderSteps($sender);

        $this->assertSame(['done', 'done', 'current', 'upcoming', 'upcoming'], array_column($steps, 'state'));
        $this->assertSame('Ana Reyes', $steps[1]['detail']);
        $this->assertSame('Waiting for the scorer to accept', $steps[2]['detail']);
    }

    public function test_a_rejected_proposal_stops_at_not_accepted()
    {
        $sender = User::factory()->sender()->create();
        Proposal::factory()->for($sender, 'sender')->rejected(User::factory()->scorer()->create())->create();

        $steps = $this->senderSteps($sender);

        $this->assertSame(['done', 'done', 'failed', 'upcoming', 'upcoming'], array_column($steps, 'state'));
        $this->assertSame('Not accepted', $steps[2]['label']);
    }

    public function test_a_proposal_being_scored_shows_how_many_items_are_done()
    {
        $sender = User::factory()->sender()->create();
        $scorer = User::factory()->scorer()->create();
        $proposal = Proposal::factory()->for($sender, 'sender')->grading($scorer)->create(['accepted_at' => now()]);
        $this->score($proposal, $scorer, 5);

        $steps = $this->senderSteps($sender);

        $this->assertSame(['done', 'done', 'done', 'current', 'upcoming'], array_column($steps, 'state'));
        $this->assertSame('5 of 17 items scored', $steps[3]['detail']);
    }

    public function test_a_fully_scored_proposal_waits_to_be_returned()
    {
        $sender = User::factory()->sender()->create();
        $scorer = User::factory()->scorer()->create();
        $proposal = Proposal::factory()->for($sender, 'sender')->grading($scorer)->create(['accepted_at' => now()]);
        $this->score($proposal, $scorer, 17);

        $steps = $this->senderSteps($sender);

        $this->assertSame(['done', 'done', 'done', 'done', 'current'], array_column($steps, 'state'));
        $this->assertSame('Waiting to be returned', $steps[4]['detail']);
    }

    public function test_a_returned_proposal_shows_its_score_and_rating()
    {
        $sender = User::factory()->sender()->create();
        Proposal::factory()->for($sender, 'sender')->finished(User::factory()->scorer()->create())
            ->create(['total_score' => 13.5, 'rating' => 'gender_sensitive', 'accepted_at' => now()]);

        $steps = $this->senderSteps($sender);

        $this->assertSame(['done', 'done', 'done', 'done', 'done'], array_column($steps, 'state'));
        $this->assertSame('13.5 / 20 · Gender-Sensitive', $steps[4]['detail']);
    }

    public function test_the_admin_sees_the_same_progress_line_on_the_proposal_list()
    {
        $admin = User::factory()->admin()->create();
        $scorer = User::factory()->scorer()->create();
        $proposal = Proposal::factory()->grading($scorer)->create(['accepted_at' => now()]);
        $this->score($proposal, $scorer, 3);

        $response = $this->actingAs($admin)->getJson(route('admin.proposals.index'));

        $response->assertOk()
            ->assertJsonPath('proposals.data.0.progress.3.state', 'current')
            ->assertJsonPath('proposals.data.0.progress.3.detail', '3 of 17 items scored');
    }

    public function test_a_proponent_only_sees_the_progress_of_their_own_proposals()
    {
        $sender = User::factory()->sender()->create();
        Proposal::factory()->create(['title' => 'Someone else’s proposal']);

        $response = $this->actingAs($sender)->getJson(route('sender.proposals.index'));

        $response->assertOk()->assertJsonCount(0, 'proposals');
    }

    /**
     * @return list<array{key: string, label: string, state: string, at: ?string, detail: ?string}>
     */
    private function senderSteps(User $sender): array
    {
        return $this->actingAs($sender)->getJson(route('sender.proposals.index'))->assertOk()->json('proposals.0.progress');
    }

    private function score(Proposal $proposal, User $scorer, int $items): void
    {
        $grader = app(ProposalGrader::class);
        Question::active()->orderBy('sort_order')->get()
            ->filter(fn (Question $q) => $grader->isLeaf($q))
            ->take($items)
            ->each(fn (Question $q) => ProposalScore::create([
                'proposal_id' => $proposal->id,
                'question_id' => $q->id,
                'scorer_id' => $scorer->id,
                'score' => 0,
            ]));
    }
}
