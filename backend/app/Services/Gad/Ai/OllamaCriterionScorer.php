<?php

namespace App\Services\Gad\Ai;

use App\Models\Question;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Scores one HGDG checklist item with an open-weight model served by Ollama, so the proposal never leaves the
 * university. Same rubric and answer checks as Claude (ScoringPrompt).
 *
 * Small local models need two guards Claude does not: the answer fields get length limits (without them a 4B model
 * can repeat itself until it runs out of tokens), and the document must fit the context window, because Ollama
 * silently drops whatever does not fit and the model would then score a proposal it has only partly read.
 */
class OllamaCriterionScorer implements CriterionScorer
{
    /** Room for the JSON answer; a complete answer within the limits below is about 200 tokens. */
    private const MAX_ANSWER_TOKENS = 1024;

    /** Deliberately low characters-per-token estimate, so a document is refused rather than cut. */
    private const CHARS_PER_TOKEN = 3;

    private const SCHEMA_LIMITS = [
        'analysis' => ['maxLength' => 800],
        'recommendation' => ['maxLength' => 400],
        'form_comment' => ['maxLength' => 120],
        'evidence_sections' => ['maxItems' => 10],
    ];

    public function score(Question $question, string $proposalTitle, string $documentText): array
    {
        $system = ScoringPrompt::instructions()."\n\n".ScoringPrompt::proposal($proposalTitle, $documentText);
        $user = ScoringPrompt::item($question);
        $this->ensureFits($system.$user);

        $model = config('wgad.ai.model');
        $gpuLayers = config('wgad.ai.ollama.gpu_layers');

        $response = $this->chat($model, $system, $user, $gpuLayers);

        // Forcing every layer onto the GPU fails when other programs hold graphics memory at that moment.
        // Ollama's own placement still works then (slower), so a busy GPU does not fail the item.
        if ($response->failed() && $gpuLayers !== null && $this->isOutOfMemory($response)) {
            $response = $this->chat($model, $system, $user, null);
        }

        if ($response->failed()) {
            throw $this->failure($response, $model);
        }

        if ($response->json('done_reason') === 'length') {
            throw new AiScoringException(AiScoringException::RETRYABLE, 'The AI answer was cut off.');
        }

        return [
            ...ScoringPrompt::validate($question, json_decode((string) $response->json('message.content'), true)),
            'model' => (string) ($response->json('model') ?: $model),
        ];
    }

    /**
     * @param  int|null  $gpuLayers  layers to put on the GPU, or null to let Ollama decide
     */
    private function chat(string $model, string $system, string $user, ?int $gpuLayers): Response
    {
        $options = ['temperature' => 0, 'num_ctx' => config('wgad.ai.ollama.context'), 'num_predict' => self::MAX_ANSWER_TOKENS];
        if ($gpuLayers !== null) {
            $options['num_gpu'] = $gpuLayers;
        }

        try {
            return Http::baseUrl(config('wgad.ai.ollama.url'))
                ->timeout((int) ceil(config('wgad.ai.timeout')))
                ->acceptJson()
                ->post('/api/chat', [
                    'model' => $model,
                    'stream' => false,
                    'think' => false,
                    'format' => $this->schema(),
                    // Temperature 0: the same proposal should get the same suggestion every time.
                    'options' => $options,
                    'messages' => [
                        ['role' => 'system', 'content' => $system],
                        ['role' => 'user', 'content' => $user],
                    ],
                ]);
        } catch (ConnectionException $e) {
            throw new AiScoringException(
                AiScoringException::RETRYABLE,
                'Could not reach the local AI (Ollama) at '.config('wgad.ai.ollama.url').': it is not running, or it took too long.',
                $e,
            );
        }
    }

    private function isOutOfMemory(Response $response): bool
    {
        return str_contains(strtolower((string) ($response->json('error') ?: $response->body())), 'memory');
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        $schema = ScoringPrompt::SCHEMA;
        foreach (self::SCHEMA_LIMITS as $field => $limits) {
            $schema['properties'][$field] += $limits;
        }

        return $schema;
    }

    private function ensureFits(string $prompt): void
    {
        $context = config('wgad.ai.ollama.context');
        $estimate = (int) ceil(mb_strlen($prompt) / self::CHARS_PER_TOKEN) + self::MAX_ANSWER_TOKENS;

        if ($estimate > $context) {
            throw new AiScoringException(
                AiScoringException::FATAL,
                'The proposal is too long for the local AI (about '.number_format($estimate).' tokens; it reads '
                .number_format($context).'). Score it manually, or raise WGAD_OLLAMA_CONTEXT if the server has memory to spare.',
            );
        }
    }

    private function failure(Response $response, string $model): AiScoringException
    {
        $error = Str::limit((string) ($response->json('error') ?: $response->body()), 300);

        return match (true) {
            $response->status() === 404 => new AiScoringException(
                AiScoringException::FATAL,
                "The local AI model \"{$model}\" is not installed. Run: ollama pull {$model}",
            ),
            $this->isOutOfMemory($response) => new AiScoringException(
                AiScoringException::FATAL,
                'The local AI ran out of memory. Close other programs, use a smaller model, or lower WGAD_OLLAMA_CONTEXT. ('.$error.')',
            ),
            $response->serverError() => new AiScoringException(AiScoringException::RETRYABLE, 'The local AI failed: '.$error),
            default => new AiScoringException(AiScoringException::FATAL, 'The local AI rejected the request: '.$error),
        };
    }
}
