<?php

namespace App\Services\Gad\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\NotFoundException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Models\Question;

/**
 * Scores one HGDG checklist item with Claude.
 *
 * The system prompt (rubric + full proposal) is identical for every item of a proposal and is cached,
 * so only the short per-item question is billed at the full input rate after the first call.
 * The output schema is fixed for the same reason; ScoringPrompt::validate() checks the allowed score values instead.
 */
class ClaudeCriterionScorer implements CriterionScorer
{
    private const OUTPUT_SCHEMA = ['type' => 'json_schema', 'schema' => ScoringPrompt::SCHEMA];

    public function __construct(private Client $client) {}

    public function score(Question $question, string $proposalTitle, string $documentText): array
    {
        try {
            $message = $this->client->beta->messages->create(
                model: config('wgad.ai.model'),
                maxTokens: 16000,
                system: [
                    ['type' => 'text', 'text' => ScoringPrompt::instructions()],
                    [
                        'type' => 'text',
                        'text' => ScoringPrompt::proposal($proposalTitle, $documentText),
                        'cacheControl' => ['type' => 'ephemeral'],
                    ],
                ],
                messages: [['role' => 'user', 'content' => ScoringPrompt::item($question)]],
                outputConfig: ['format' => self::OUTPUT_SCHEMA, 'effort' => config('wgad.ai.effort')],
                // If the model declines for policy reasons, the API retries on its default fallback model.
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
                // Retries are handled per criterion by the scoring run, so the SDK should fail fast.
                requestOptions: ['timeout' => config('wgad.ai.timeout'), 'maxRetries' => 0],
            );
        } catch (RateLimitException $e) {
            throw new AiScoringException(AiScoringException::RATE_LIMITED, 'The AI service usage limit was reached.', $e);
        } catch (AuthenticationException|PermissionDeniedException $e) {
            throw new AiScoringException(AiScoringException::FATAL, 'The AI service rejected the API key. Check ANTHROPIC_API_KEY.', $e);
        } catch (NotFoundException $e) {
            throw new AiScoringException(AiScoringException::FATAL, 'The configured AI model was not found. Check WGAD_AI_MODEL.', $e);
        } catch (BadRequestException $e) {
            throw new AiScoringException(AiScoringException::FATAL, 'The AI service rejected the request: '.$e->getMessage(), $e);
        } catch (InternalServerException $e) {
            throw new AiScoringException(AiScoringException::RETRYABLE, 'The AI service is temporarily unavailable.', $e);
        } catch (APIStatusException $e) {
            throw new AiScoringException(AiScoringException::RETRYABLE, 'The AI service returned an error: '.$e->getMessage(), $e);
        } catch (APIConnectionException $e) {
            throw new AiScoringException(AiScoringException::RETRYABLE, 'Could not reach the AI service (timeout or network error).', $e);
        }

        if ($message->stopReason === 'refusal') {
            throw new AiScoringException(AiScoringException::REFUSED, 'The AI declined to score this item. Score it manually.');
        }
        if ($message->stopReason === 'max_tokens') {
            throw new AiScoringException(AiScoringException::RETRYABLE, 'The AI answer was cut off.');
        }

        $text = '';
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        return [...ScoringPrompt::validate($question, json_decode($text, true)), 'model' => $message->model];
    }
}
