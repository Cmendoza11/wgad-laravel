<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Services\Gad\Ai\AiScoringException;
use App\Services\Gad\Ai\AiScoringService;
use App\Services\Gad\Ai\ClaudeCriterionScorer;
use App\Services\Gad\Ai\CriterionScorer;
use App\Services\Gad\Ai\OllamaCriterionScorer;
use App\Services\Gad\QuestionSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OllamaScoringTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'http://ollama.test:11434';

    private const DOCUMENT = "[Section 1] Gender Analysis\nWomen are 40% of farm workers but 10% of past trainees.";

    private Question $item;

    protected function setUp(): void
    {
        parent::setUp();

        app(QuestionSync::class)->sync();
        $this->item = Question::query()->where('item_code', '2')->firstOrFail();
        config([
            'wgad.ai.provider' => 'ollama',
            'wgad.ai.model' => 'qwen3:4b',
            'wgad.ai.ollama.url' => self::URL,
            'wgad.ai.ollama.context' => 8192,
            'wgad.ai.ollama.gpu_layers' => null,
        ]);
    }

    public function test_the_provider_setting_picks_the_scorer_and_the_privacy_notice()
    {
        $this->assertInstanceOf(OllamaCriterionScorer::class, app(CriterionScorer::class));
        $this->assertTrue(app(AiScoringService::class)->isAvailable(), 'a local model needs no API key');
        $this->getJson(route('app-info'))->assertOk()->assertJsonPath('aiLocal', true);

        config(['wgad.ai.provider' => 'claude', 'services.anthropic.key' => 'test-key']);
        $this->assertInstanceOf(ClaudeCriterionScorer::class, app(CriterionScorer::class));
        $this->getJson(route('app-info'))->assertOk()->assertJsonPath('aiLocal', false);

        config(['wgad.ai.provider' => 'something-else']);
        $this->assertFalse(app(AiScoringService::class)->isAvailable());
    }

    public function test_a_local_model_scores_an_item_with_the_shared_rubric()
    {
        Http::fake([self::URL.'/api/chat' => Http::response($this->answer(['score' => 1]))]);

        $result = app(OllamaCriterionScorer::class)->score($this->item, 'Organic Farming', self::DOCUMENT);

        $this->assertSame(1.0, $result['score']);
        $this->assertSame('Section 1 has sex-disaggregated data.', $result['analysis']);
        $this->assertSame([1], $result['evidence_sections']);
        $this->assertSame('qwen3:4b', $result['model']);

        Http::assertSent(function (Request $request) {
            $system = $request['messages'][0]['content'];

            return $request['model'] === 'qwen3:4b'
                && $request['stream'] === false
                && $request['options']['num_ctx'] === 8192
                && $request['options']['temperature'] === 0
                && ! array_key_exists('num_gpu', $request['options'])
                // Length limits keep a small model from repeating itself until it runs out of tokens.
                && $request['format']['properties']['analysis']['maxLength'] === 800
                && str_contains($system, 'Harmonized Gender and Development Guidelines')
                && str_contains($system, '<proposal title="Organic Farming">')
                && str_contains($system, 'Women are 40% of farm workers')
                && str_contains($request['messages'][1]['content'], 'Allowed scores: 0, 1, 2');
        });
    }

    public function test_answers_that_cannot_be_used_are_retried()
    {
        Http::fake([self::URL.'/api/chat' => Http::sequence()
            ->push($this->answer(['score' => 1.5]))
            ->push($this->answer([], 'length'))
            ->push(['model' => 'qwen3:4b', 'message' => ['content' => '{"score": 1'], 'done_reason' => 'stop'])
            ->push(['error' => 'llama runner process has terminated'], 500)]);

        foreach (['not an allowed score', 'cut off', 'incomplete', 'local AI failed'] as $expected) {
            $this->assertFailure(AiScoringException::RETRYABLE, $expected);
        }
    }

    public function test_problems_that_would_fail_every_item_stop_the_run()
    {
        Http::fake([self::URL.'/api/chat' => Http::sequence()
            ->push(['error' => 'model "qwen3:4b" not found, try pulling it first'], 404)
            ->push(['error' => 'llama-server reported out-of-memory during startup: cudaMalloc failed: out of memory'], 500)
            ->push(['error' => 'invalid options'], 400)]);

        $this->assertFailure(AiScoringException::FATAL, 'ollama pull qwen3:4b');
        $this->assertFailure(AiScoringException::FATAL, 'ran out of memory');
        $this->assertFailure(AiScoringException::FATAL, 'rejected the request: invalid options');
    }

    public function test_forcing_the_model_onto_the_gpu_falls_back_when_graphics_memory_is_short()
    {
        config(['wgad.ai.ollama.gpu_layers' => 99]);
        Http::fake([self::URL.'/api/chat' => Http::sequence()
            ->push(['error' => 'llama-server reported out-of-memory during startup: cudaMalloc failed: out of memory'], 500)
            ->push($this->answer(['score' => 1]))]);

        $result = app(OllamaCriterionScorer::class)->score($this->item, 'Organic Farming', self::DOCUMENT);

        $this->assertSame(1.0, $result['score']);
        $sent = Http::recorded()->map(fn (array $pair) => $pair[0]['options']);
        $this->assertCount(2, $sent);
        $this->assertSame(99, $sent[0]['num_gpu']);
        $this->assertArrayNotHasKey('num_gpu', $sent[1], 'the retry lets Ollama place the model');
    }

    public function test_a_proposal_longer_than_the_context_window_is_refused_instead_of_cut()
    {
        Http::fake();
        config(['wgad.ai.ollama.context' => 2048]);

        $this->assertFailure(AiScoringException::FATAL, 'too long for the local AI', str_repeat('Women farmers. ', 1000));
        Http::assertNothingSent();
    }

    public function test_ollama_not_running_is_retried()
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect'));

        $this->assertFailure(AiScoringException::RETRYABLE, 'Could not reach the local AI (Ollama) at '.self::URL);
    }

    private function assertFailure(string $kind, string $message, string $document = self::DOCUMENT): void
    {
        try {
            app(OllamaCriterionScorer::class)->score($this->item, 'Organic Farming', $document);
            $this->fail("Expected a {$kind} failure: {$message}");
        } catch (AiScoringException $e) {
            $this->assertSame($kind, $e->kind, $e->getMessage());
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function answer(array $overrides, string $doneReason = 'stop'): array
    {
        return [
            'model' => 'qwen3:4b',
            'message' => ['role' => 'assistant', 'content' => json_encode([
                'score' => 2,
                'analysis' => 'Section 1 has sex-disaggregated data.',
                'recommendation' => 'Add the data source.',
                'evidence_sections' => [1],
                ...$overrides,
            ])],
            'done' => true,
            'done_reason' => $doneReason,
        ];
    }
}
