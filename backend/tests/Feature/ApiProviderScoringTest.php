<?php

namespace Tests\Feature;

use App\Models\Proposal;
use App\Models\Question;
use App\Models\User;
use App\Services\Gad\Ai\AiRunStore;
use App\Services\Gad\Ai\AiScoringService;
use App\Services\Gad\Ai\CriterionScorer;
use App\Services\Gad\Ai\OpenAiCompatibleScorer;
use App\Services\Gad\QuestionSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesDocxFiles;
use Tests\TestCase;

/**
 * Hosted, OpenAI-compatible providers (Gemini, Groq, ...): the whole checklist is scored in one request.
 */
class ApiProviderScoringTest extends TestCase
{
    use CreatesDocxFiles, RefreshDatabase;

    private const URL = 'https://generativelanguage.googleapis.com/v1beta/openai';

    private User $scorer;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        app(QuestionSync::class)->sync();
        config([
            'wgad.ai.provider' => 'gemini',
            'wgad.ai.model' => 'gemini-3.5-flash-lite',
            'wgad.ai.api.key' => 'test-gemini-key',
            'wgad.ai.api.url' => self::URL,
            'wgad.ai.api.batch' => true,
            'wgad.ai.max_attempts' => 2,
        ]);
        $this->scorer = User::factory()->scorer()->create();
    }

    public function test_the_provider_needs_a_key_and_sends_the_proposal_off_campus()
    {
        $this->assertInstanceOf(OpenAiCompatibleScorer::class, app(CriterionScorer::class));
        $this->assertTrue(app(AiScoringService::class)->isAvailable());
        $this->assertFalse(app(AiScoringService::class)->runsLocally());

        config(['wgad.ai.api.key' => null]);
        $this->assertFalse(app(AiScoringService::class)->isAvailable());
    }

    public function test_the_whole_checklist_is_scored_in_one_request()
    {
        Http::fake([self::URL.'/chat/completions' => Http::response($this->completion(['items' => $this->answers()]))]);
        $proposal = $this->gradingProposal();

        $this->actingAs($this->scorer)->postJson(route('scoring.ai.run', $proposal), ['target' => 'all'])->assertSuccessful();

        $run = app(AiRunStore::class)->get($proposal->id);
        $this->assertSame('completed', $run['status']);
        $this->assertSame(17, collect($run['items'])->where('status', 'scored')->count());
        $this->assertSame('gemini-3.5-flash-lite', collect($run['items'])->first()['model']);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer test-gemini-key')
            && $request['model'] === 'gemini-3.5-flash-lite'
            && $request['temperature'] === 0
            && $request['response_format'] === ['type' => 'json_object']
            && str_contains($request['messages'][0]['content'], 'Harmonized Gender and Development Guidelines')
            && str_contains($request['messages'][0]['content'], 'Women farmers of Bongabong')
            && str_contains($request['messages'][1]['content'], 'Checklist item 10.3'));
    }

    public function test_the_short_form_comment_is_asked_for_and_kept_when_the_ai_gives_one()
    {
        $answers = $this->answers();
        $answers[0]['form_comment'] = 'Consult women and men when planning.';
        Http::fake([self::URL.'/chat/completions' => Http::response($this->completion(['items' => $answers]))]);
        $proposal = $this->gradingProposal();

        $this->actingAs($this->scorer)->postJson(route('scoring.ai.run', $proposal), ['target' => 'all'])->assertSuccessful();

        $items = collect(app(AiRunStore::class)->get($proposal->id)['items']);
        $first = Question::where('item_code', $answers[0]['item_code'])->value('id');
        $this->assertSame('Consult women and men when planning.', $items[$first]['form_comment']);
        // An answer without it still counts as scored.
        $this->assertSame(17, $items->where('status', 'scored')->count());
        $this->assertNull($items->except([$first])->first()['form_comment']);
        Http::assertSent(fn (Request $request) => str_contains($request['messages'][0]['content'], '"form_comment"'));
    }

    public function test_items_with_an_unusable_answer_are_scored_again_on_their_own()
    {
        $answers = $this->answers();
        $answers[0]['score'] = 1.5; // not an allowed value for item 1
        array_pop($answers); // no answer for the last item
        Http::fakeSequence(self::URL.'/chat/completions')
            ->push($this->completion(['items' => $answers]))
            ->push($this->completion($this->answers()[0]))
            ->push($this->completion($this->answers()[16]));
        $proposal = $this->gradingProposal();

        $this->actingAs($this->scorer)->postJson(route('scoring.ai.run', $proposal), ['target' => 'all'])->assertSuccessful();

        $run = app(AiRunStore::class)->get($proposal->id);
        $this->assertSame(17, collect($run['items'])->where('status', 'scored')->count());
        Http::assertSentCount(3);
    }

    public function test_a_rejected_api_key_stops_the_run_with_a_clear_message()
    {
        Http::fake([self::URL.'/chat/completions' => Http::response(['error' => ['message' => 'API key not valid.']], 401)]);
        $proposal = $this->gradingProposal();

        $this->actingAs($this->scorer)->postJson(route('scoring.ai.run', $proposal), ['target' => 'all'])->assertSuccessful();

        $run = app(AiRunStore::class)->get($proposal->id);
        $this->assertSame('failed', $run['status']);
        $this->assertStringContainsString('WGAD_AI_API_KEY', $run['message']);
        Http::assertSentCount(1);
    }

    private function gradingProposal(): Proposal
    {
        $path = 'proposals/test/'.uniqid().'.docx';
        Storage::disk('local')->put($path, $this->docxBytes(['Project Background', 'Women farmers of Bongabong.']));

        return Proposal::factory()->grading($this->scorer)->create([
            'file_path' => $path,
            'original_filename' => 'proposal.docx',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ]);
    }

    /**
     * A full, valid answer for every hand-scored item (the lowest allowed score).
     *
     * @return list<array<string, mixed>>
     */
    private function answers(): array
    {
        $questions = Question::active()->get();
        $parents = $questions->pluck('parent_code')->filter()->unique();

        return $questions->reject(fn ($q) => $q->parent_code === null && $parents->contains($q->item_code))
            ->map(fn (Question $q) => [
                'item_code' => $q->item_code,
                'score' => 0,
                'analysis' => "Item {$q->item_code} is not addressed.",
                'recommendation' => 'Add it.',
                'evidence_sections' => [],
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private function completion(array $content): array
    {
        return [
            'model' => 'gemini-3.5-flash-lite',
            'choices' => [['message' => ['role' => 'assistant', 'content' => json_encode($content)], 'finish_reason' => 'stop']],
        ];
    }
}
