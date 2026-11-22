<?php

namespace App\Services\Gad\Ai;

use App\Models\Question;
use App\Services\Gad\ChecklistTemplate;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Scores HGDG checklist items through an OpenAI-compatible chat completions API: Google Gemini, Groq, OpenRouter or
 * a campus inference server. Same rubric and answer checks as the other providers (ScoringPrompt).
 *
 * Hosted models read the whole proposal in a second, so the run asks for the entire checklist in one request
 * (scoreMany) and only falls back to one item per request for answers that come back unusable.
 */
class OpenAiCompatibleScorer implements BatchCriterionScorer
{
    /** Answer budget for one item; the whole checklist gets this much per item, capped below. */
    private const TOKENS_PER_ITEM = 700;

    private const MAX_ANSWER_TOKENS = 16000;

    public function score(Question $question, string $proposalTitle, string $documentText): array
    {
        // JSON mode does not carry a schema, so the shape of the answer is spelled out in the request.
        $prompt = ScoringPrompt::item($question)."\n\nAnswer with JSON only, of the form\n"
            .'{"score": 0, "analysis": "...", "recommendation": "...", "form_comment": "...", "evidence_sections": [1]}';
        $response = $this->chat($proposalTitle, $documentText, $prompt, self::TOKENS_PER_ITEM);

        $answer = $this->answer($response);
        // Some models answer a single item in the whole-checklist shape anyway.
        if (is_array($answer) && ! isset($answer['score']) && isset($answer['items'][0]) && is_array($answer['items'][0])) {
            $answer = $answer['items'][0];
        }

        return [
            ...ScoringPrompt::validate($question, $answer),
            'model' => $this->modelOf($response),
        ];
    }

    public function scoreMany(Collection $questions, string $proposalTitle, string $documentText): array
    {
        $response = $this->chat(
            $proposalTitle,
            $documentText,
            ScoringPrompt::items($questions),
            min(self::MAX_ANSWER_TOKENS, self::TOKENS_PER_ITEM * max(1, $questions->count())),
        );

        $entries = $this->entries($this->answer($response));
        $byCode = [];
        foreach ($entries as $entry) {
            $code = self::itemCode($entry['item_code'] ?? $entry['code'] ?? $entry['item'] ?? null);
            if ($code !== null) {
                $byCode[$code] ??= $entry;
            }
        }
        // Without usable codes, a complete list in the order asked for still lines up item by item.
        $byPosition = count($entries) === $questions->count() ? array_values($entries) : [];
        $model = $this->modelOf($response);

        $results = [];
        $unusable = 0;
        foreach ($questions->values() as $position => $question) {
            try {
                $entry = $byCode[$question->item_code] ?? $byPosition[$position] ?? null;
                $results[$question->id] = [...ScoringPrompt::validate($question, $entry), 'model' => $model];
            } catch (AiScoringException) {
                $results[$question->id] = null; // scored again on its own
                $unusable++;
            }
        }

        if ($unusable > 0) {
            Log::warning("AI batch answer: {$unusable} of {$questions->count()} item(s) unusable, scoring them one at a time.", [
                'model' => $model,
                'answer' => Str::limit((string) $response->json('choices.0.message.content'), 500),
            ]);
        }

        return $results;
    }

    /**
     * The per-item entries of a whole-checklist answer, whatever wrapper the model chose:
     * {"items": [...]}, another single key holding a list, a bare list, or an object keyed by item code.
     *
     * @return list<array<string, mixed>>
     */
    private function entries(mixed $answer): array
    {
        if (! is_array($answer)) {
            return [];
        }
        if (array_is_list($answer)) {
            return array_values(array_filter($answer, 'is_array'));
        }
        foreach (['items', 'results', 'criteria', 'scores'] as $key) {
            if (isset($answer[$key]) && is_array($answer[$key]) && array_is_list($answer[$key])) {
                return array_values(array_filter($answer[$key], 'is_array'));
            }
        }
        if (count($answer) === 1 && is_array(reset($answer)) && array_is_list(reset($answer))) {
            return array_values(array_filter(reset($answer), 'is_array'));
        }

        $entries = [];
        foreach ($answer as $code => $entry) {
            if (is_array($entry)) {
                $entries[] = ['item_code' => (string) $code, ...$entry];
            }
        }

        return $entries;
    }

    /**
     * "4.1", 4.1, "Item 4.1" and "4.10" all mean checklist item 4.1.
     */
    private static function itemCode(mixed $value): ?string
    {
        if (! is_scalar($value) || ! preg_match('/\d+(?:\.\d+)?/', (string) $value, $m)) {
            return null;
        }

        return ChecklistTemplate::normalizeItemCode($m[0]);
    }

    private function chat(string $proposalTitle, string $documentText, string $userPrompt, int $maxTokens): Response
    {
        $model = (string) config('wgad.ai.model');

        try {
            $response = Http::baseUrl(rtrim((string) config('wgad.ai.api.url'), '/'))
                ->withToken((string) config('wgad.ai.api.key'))
                ->timeout((int) ceil(config('wgad.ai.timeout')))
                ->acceptJson()
                ->post('/chat/completions', [
                    'model' => $model,
                    // Temperature 0: the same proposal should get the same suggestion every time.
                    'temperature' => 0,
                    'max_tokens' => $maxTokens,
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [
                        ['role' => 'system', 'content' => ScoringPrompt::instructions()."\n\n".ScoringPrompt::proposal($proposalTitle, $documentText)],
                        ['role' => 'user', 'content' => $userPrompt],
                    ],
                ]);
        } catch (ConnectionException $e) {
            throw new AiScoringException(AiScoringException::RETRYABLE, 'Could not reach the AI service (timeout or network error).', $e);
        }

        if ($response->failed()) {
            throw $this->failure($response, $model);
        }

        $finish = $response->json('choices.0.finish_reason');
        if ($finish === 'content_filter') {
            throw new AiScoringException(AiScoringException::REFUSED, 'The AI declined to score this item. Score it manually.');
        }
        if ($finish === 'length') {
            throw new AiScoringException(AiScoringException::RETRYABLE, 'The AI answer was cut off.');
        }

        return $response;
    }

    private function answer(Response $response): mixed
    {
        $content = trim((string) $response->json('choices.0.message.content'));
        // Some models wrap JSON in a Markdown code fence even when asked for JSON only.
        $content = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $content) ?? $content;

        return json_decode($content, true);
    }

    private function modelOf(Response $response): string
    {
        return (string) ($response->json('model') ?: config('wgad.ai.model'));
    }

    private function failure(Response $response, string $model): AiScoringException
    {
        $error = Str::limit((string) ($response->json('error.message') ?: $response->json('0.error.message') ?: $response->body()), 300);

        return match (true) {
            $response->status() === 429 => new AiScoringException(AiScoringException::RATE_LIMITED, 'The AI service usage limit was reached. '.$error),
            in_array($response->status(), [401, 403], true) => new AiScoringException(
                AiScoringException::FATAL,
                'The AI service rejected the API key. Check WGAD_AI_API_KEY. ('.$error.')',
            ),
            $response->status() === 404 => new AiScoringException(
                AiScoringException::FATAL,
                "The AI model \"{$model}\" was not found. Check WGAD_AI_MODEL. ({$error})",
            ),
            $response->serverError() => new AiScoringException(AiScoringException::RETRYABLE, 'The AI service is temporarily unavailable. '.$error),
            default => new AiScoringException(AiScoringException::FATAL, 'The AI service rejected the request: '.$error),
        };
    }
}
