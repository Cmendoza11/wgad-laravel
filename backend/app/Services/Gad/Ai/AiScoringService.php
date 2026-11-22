<?php

namespace App\Services\Gad\Ai;

use App\Enums\ProposalStatus;
use App\Jobs\ScoreCriterion;
use App\Models\Proposal;
use App\Models\Question;
use App\Models\User;
use App\Notifications\WorkflowNotification;
use App\Services\Gad\DocxSections;
use App\Services\Gad\ProposalGrader;
use App\Support\Audit;
use App\Support\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * AI-first, evaluator-reviewed scoring:
 *  1. start() queues every hand-scored (leaf) checklist item; ScoreCriterion jobs score them, the whole checklist in
 *     one request for providers that can (BatchCriterionScorer), otherwise one item at a time.
 *  2. The AI result is a suggestion only. The evaluator accepts it or picks another score (an override),
 *     which is what lands in proposal_scores and counts toward the total.
 *  3. Finalizing works exactly as before: every leaf item needs an accepted or overridden score.
 */
class AiScoringService
{
    /** A queued/running run that hasn't been touched for this long is treated as stopped (e.g. the worker died). */
    private const STALE_MINUTES = 10;

    public function __construct(
        private AiRunStore $store,
        private ProposalGrader $grader,
        private DocxSections $parser,
    ) {}

    /**
     * The server allows AI scoring (WGAD_AI_ENABLED and an API key) and the administrator has not turned it off.
     */
    public function isConfigured(): bool
    {
        return $this->isAvailable() && Settings::get('ai_enabled');
    }

    /**
     * The server side of isConfigured(): what an administrator cannot change from the app.
     */
    public function isAvailable(): bool
    {
        return config('wgad.ai.enabled') && match (config('wgad.ai.provider')) {
            'claude' => filled(config('services.anthropic.key')),
            'ollama' => filled(config('wgad.ai.ollama.url')),
            'gemini', 'groq', 'openai' => filled(config('wgad.ai.api.key')) && filled(config('wgad.ai.api.url')) && filled(config('wgad.ai.model')),
            default => false,
        };
    }

    /**
     * True when the model runs on the university's own machine (Ollama), so proposal text is not sent to an
     * outside company. Drives the data privacy notice.
     */
    public function runsLocally(): bool
    {
        return config('wgad.ai.provider') === 'ollama';
    }

    /**
     * Who runs the model, for the data privacy notice ("the text of your proposal is sent to ...").
     */
    public function providerName(): string
    {
        return match (config('wgad.ai.provider')) {
            'gemini' => 'Google Gemini',
            'groq' => 'Groq',
            'claude' => 'Anthropic Claude',
            'ollama' => 'a local model on this server',
            default => 'an outside AI service',
        };
    }

    public function supports(Proposal $proposal): bool
    {
        return str_ends_with(strtolower($proposal->original_filename), '.docx');
    }

    /**
     * @return list<array{number: int, title: string, lines: list<string>, line_count: int}>
     */
    public function sections(Proposal $proposal): array
    {
        if (! $this->supports($proposal)) {
            return [];
        }

        try {
            return Cache::remember(
                "docx-sections:{$proposal->id}:".md5($proposal->file_path),
                now()->addDay(),
                fn () => $this->parser->parse(Storage::disk('local')->path($proposal->file_path)),
            );
        } catch (RuntimeException) {
            return [];
        }
    }

    /**
     * @param  'all'|'unscored'|int  $target  every item, the items without an AI score yet (failed or never reached), or one question id
     */
    public function start(Proposal $proposal, ?User $user, string|int $target = 'all'): void
    {
        if (! $this->isAvailable()) {
            throw ValidationException::withMessages([
                'ai' => 'AI scoring is not configured. In the .env file set WGAD_AI_PROVIDER=gemini with WGAD_AI_API_KEY (free key from Google AI Studio), ANTHROPIC_API_KEY for Claude, or WGAD_AI_PROVIDER=ollama for a local model.',
            ]);
        }
        if (! $this->isConfigured()) {
            throw ValidationException::withMessages(['ai' => 'AI scoring is turned off by the administrator (Admin → Settings).']);
        }
        if (! $this->supports($proposal)) {
            throw ValidationException::withMessages(['ai' => 'AI scoring needs a .docx file. Score this proposal manually.']);
        }

        $text = DocxSections::toText($this->sections($proposal));
        if (trim($text) === '') {
            throw ValidationException::withMessages(['ai' => 'No readable text was found in the document.']);
        }
        $limit = config('wgad.ai.max_document_chars');
        if (mb_strlen($text) > $limit) {
            throw ValidationException::withMessages([
                'ai' => 'The document is too long for AI scoring ('.number_format(mb_strlen($text)).' characters; the limit is '.number_format($limit).'). Score it manually.',
            ]);
        }

        $questions = $this->grader->questions();
        $leafIds = $questions->filter(fn (Question $q) => $this->grader->isLeaf($q, $questions))->pluck('id')->all();
        $runId = (string) Str::uuid();
        $queue = [];

        $this->store->update($proposal->id, function (?array $run) use ($target, $leafIds, $runId, $user, &$queue) {
            if ($this->isActive($run)) {
                throw ValidationException::withMessages(['ai' => 'AI scoring is already running for this proposal.']);
            }

            $items = $run['items'] ?? [];
            $queue = match (true) {
                is_int($target) => in_array($target, $leafIds, true) ? [$target] : [],
                $target === 'unscored' => array_values(array_filter($leafIds, fn ($id) => ($items[$id]['status'] ?? null) !== 'scored')),
                default => $leafIds,
            };
            if (! $queue) {
                throw ValidationException::withMessages(['ai' => 'There is nothing left for the AI to score.']);
            }

            foreach ($queue as $id) {
                $items[$id] = self::blankItem();
            }

            return [
                'run_id' => $runId,
                'status' => 'queued',
                'model' => config('wgad.ai.model'),
                'message' => null,
                'started_by' => $user?->id,
                'started_at' => now()->toIso8601String(),
                'finished_at' => null,
                'items' => $items,
            ];
        });

        Audit::log('ai_scoring_started', 'AI scoring queued for '.count($queue).' item(s) using '.config('wgad.ai.model'), $proposal, $user?->id);

        ScoreCriterion::dispatch($proposal->id, $runId, $queue);
    }

    /**
     * Start AI scoring when a proposal enters grading, unless it already has AI results. Never blocks the caller.
     */
    public function startIfNew(Proposal $proposal, ?User $user): void
    {
        if (! $this->isConfigured() || ! $this->supports($proposal) || $this->store->get($proposal->id) !== null) {
            return;
        }

        try {
            $this->start($proposal, $user);
        } catch (ValidationException) {
            // The scorer sees the reason on the scoring page and can start it by hand.
        }
    }

    /**
     * Score the first criterion in the queue, then hand the rest of the queue to the next job.
     *
     * @param  list<int>  $queue
     */
    public function step(int $proposalId, string $runId, array $queue, int $attempt, CriterionScorer $scorer): void
    {
        $run = $this->store->get($proposalId);
        if (! $run || $run['run_id'] !== $runId) {
            return; // superseded by a newer run
        }

        $proposal = Proposal::find($proposalId);
        if (! $proposal || $proposal->status !== ProposalStatus::NowGrading) {
            $this->setRun($proposalId, $runId, ['status' => 'paused', 'message' => 'Stopped because the proposal is no longer being graded.']);

            return;
        }

        if (! $queue) {
            $this->finish($proposal, $runId);

            return;
        }

        // Fast hosted models get the whole checklist in one request, once per run; leftovers go one at a time below.
        if ($scorer instanceof BatchCriterionScorer && config('wgad.ai.api.batch') && count($queue) > 1 && empty($run['batch_done'])) {
            $this->stepBatch($proposal, $runId, $queue, $scorer);

            return;
        }

        $questionId = $queue[0];
        $rest = array_slice($queue, 1);
        $question = Question::find($questionId);

        if (! $question || ! $question->is_active) {
            $this->setItem($proposalId, $runId, $questionId, ['status' => 'failed', 'error' => 'This checklist item no longer exists.']);
            ScoreCriterion::dispatch($proposalId, $runId, $rest);

            return;
        }

        if (! $this->setItem($proposalId, $runId, $questionId, ['status' => 'scoring', 'attempts' => $attempt, 'error' => null], ['status' => 'running'])) {
            return;
        }

        try {
            $result = $scorer->score($question, $proposal->title, DocxSections::toText($this->sections($proposal)));
        } catch (AiScoringException $e) {
            $this->handleFailure($proposal, $runId, $queue, $attempt, $e);

            return;
        } catch (Throwable $e) {
            report($e);
            $this->setItem($proposalId, $runId, $questionId, ['status' => 'failed', 'error' => 'Unexpected error while scoring this item.']);
            ScoreCriterion::dispatch($proposalId, $runId, $rest);

            return;
        }

        $saved = $this->setItem($proposalId, $runId, $questionId, [
            'status' => 'scored',
            'ai_score' => $result['score'],
            'analysis' => $result['analysis'],
            'recommendation' => $result['recommendation'],
            'form_comment' => $result['form_comment'] ?? null,
            'evidence_sections' => $result['evidence_sections'],
            'error' => null,
            'model' => $result['model'],
            'evaluated_at' => now()->toIso8601String(),
        ]);

        if ($saved) {
            ScoreCriterion::dispatch($proposalId, $runId, $rest);
        }
    }

    /**
     * Score every queued item in one request. Items without a usable answer, and every item when the request
     * fails for a reason that may pass (rate limit, timeout, refusal), continue one at a time with the usual retries.
     *
     * @param  list<int>  $queue
     */
    private function stepBatch(Proposal $proposal, string $runId, array $queue, BatchCriterionScorer $scorer): void
    {
        $questions = Question::query()->whereIn('id', $queue)->where('is_active', true)->orderBy('sort_order')->get();

        $started = $this->store->update($proposal->id, function (?array $run) use ($runId, $queue) {
            if (($run['run_id'] ?? null) !== $runId) {
                return null;
            }
            foreach ($queue as $id) {
                $run['items'][$id] = [...($run['items'][$id] ?? self::blankItem()), 'status' => 'scoring', 'attempts' => 1, 'error' => null];
            }

            return [...$run, 'status' => 'running', 'batch_done' => true];
        });
        if (($started['run_id'] ?? null) !== $runId) {
            return;
        }

        try {
            $results = $scorer->scoreMany($questions, $proposal->title, DocxSections::toText($this->sections($proposal)));
        } catch (AiScoringException $e) {
            if ($e->kind === AiScoringException::FATAL) {
                $this->handleFailure($proposal, $runId, $queue, 1, $e);

                return;
            }
            $this->store->update($proposal->id, function (?array $run) use ($runId, $queue) {
                if (($run['run_id'] ?? null) !== $runId) {
                    return null;
                }
                foreach ($queue as $id) {
                    $run['items'][$id] = [...$run['items'][$id], 'status' => 'pending', 'attempts' => 0];
                }

                return $run;
            });
            $next = ScoreCriterion::dispatch($proposal->id, $runId, $queue);
            if ($e->kind === AiScoringException::RATE_LIMITED) {
                $next->delay(now()->addSeconds(30));
            }

            return;
        } catch (Throwable $e) {
            report($e);
            $results = [];
        }

        $now = now()->toIso8601String();
        $leftover = [];
        $this->store->update($proposal->id, function (?array $run) use ($runId, $queue, $results, $now, &$leftover) {
            if (($run['run_id'] ?? null) !== $runId) {
                return null;
            }
            foreach ($queue as $id) {
                $result = $results[$id] ?? null;
                if ($result === null) {
                    $leftover[] = $id;
                    $run['items'][$id] = [...$run['items'][$id], 'status' => 'pending', 'attempts' => 0];

                    continue;
                }
                $run['items'][$id] = [
                    ...$run['items'][$id],
                    'status' => 'scored',
                    'ai_score' => $result['score'],
                    'analysis' => $result['analysis'],
                    'recommendation' => $result['recommendation'],
                    'form_comment' => $result['form_comment'] ?? null,
                    'evidence_sections' => $result['evidence_sections'],
                    'error' => null,
                    'model' => $result['model'],
                    'evaluated_at' => $now,
                ];
            }

            return $run;
        });

        ScoreCriterion::dispatch($proposal->id, $runId, $leftover);
    }

    /**
     * Use the AI score as the final score of an item (keeps any comment the evaluator already wrote).
     */
    public function accept(Proposal $proposal, Question $question, User $user): void
    {
        $item = $this->items($proposal)[$question->id] ?? null;
        if (($item['status'] ?? null) !== 'scored') {
            throw ValidationException::withMessages(['score' => 'There is no AI score to accept for item '.$question->item_code.'.']);
        }

        $comment = $proposal->scores()->where('question_id', $question->id)->value('comment');
        $this->grader->saveScore($proposal, $question, (float) $item['ai_score'], $comment, $user);
    }

    /**
     * Accept the AI score of every item the evaluator hasn't scored yet. Returns how many were accepted.
     */
    public function acceptAll(Proposal $proposal, User $user): int
    {
        $items = $this->items($proposal);
        $saved = $this->grader->savedScores($proposal);
        $accepted = 0;

        foreach ($this->grader->questions() as $question) {
            $item = $items[$question->id] ?? null;
            if (($item['status'] ?? null) === 'scored' && ($saved[$question->id]['score'] ?? null) === null) {
                $this->grader->saveScore($proposal, $question, (float) $item['ai_score'], $saved[$question->id]['comment'] ?? null, $user);
                $accepted++;
            }
        }

        return $accepted;
    }

    /**
     * Undo the evaluator's changes to an item: back to the AI score (or unscored) with no comment.
     */
    public function reset(Proposal $proposal, Question $question, User $user): void
    {
        $item = $this->items($proposal)[$question->id] ?? null;
        $score = ($item['status'] ?? null) === 'scored' ? (float) $item['ai_score'] : null;

        $this->grader->saveScore($proposal, $question, $score, null, $user);
    }

    /**
     * @return array<int, array<string, mixed>> keyed by question id
     */
    public function items(Proposal $proposal): array
    {
        return $this->store->get($proposal->id)['items'] ?? [];
    }

    /**
     * AI comments for the GAD Score Form keyed by question id, used where the evaluator left no comment: the AI's
     * short form comment, or, for runs made before it existed, the recommendation shortened (ProposalGrader::brief).
     *
     * @return array<int, string>
     */
    public function recommendations(Proposal $proposal): array
    {
        return collect($this->items($proposal))
            ->filter(fn ($item) => $item['status'] === 'scored')
            ->map(fn ($item) => ($item['form_comment'] ?? null) ?: ProposalGrader::brief((string) $item['recommendation']))
            ->all();
    }

    /**
     * What the scoring page needs to render the AI panel.
     *
     * @return array<string, mixed>
     */
    public function payload(Proposal $proposal): array
    {
        $run = $this->store->get($proposal->id);

        if ($run && in_array($run['status'], ['queued', 'running'], true) && ! $this->isActive($run)) {
            $run['status'] = 'paused';
            $run['message'] = 'The AI run stopped responding (is the queue worker running?). Resume it to score the remaining items.';
        }

        return [
            'configured' => $this->isConfigured(),
            'supported' => $this->supports($proposal),
            'model' => $run['model'] ?? config('wgad.ai.model'),
            'status' => $run['status'] ?? null,
            'message' => $run['message'] ?? null,
            'started_at' => $run['started_at'] ?? null,
            'finished_at' => $run['finished_at'] ?? null,
            'items' => (object) ($run['items'] ?? []),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $run
     */
    private function isActive(?array $run): bool
    {
        return $run !== null
            && in_array($run['status'], ['queued', 'running'], true)
            && Carbon::parse($run['updated_at'])->gt(now()->subMinutes(self::STALE_MINUTES));
    }

    /**
     * @param  list<int>  $queue
     */
    private function handleFailure(Proposal $proposal, string $runId, array $queue, int $attempt, AiScoringException $e): void
    {
        $questionId = $queue[0];
        $rest = array_slice($queue, 1);
        $canRetry = $attempt < config('wgad.ai.max_attempts');

        switch ($e->kind) {
            case AiScoringException::RATE_LIMITED:
                if ($canRetry) {
                    ScoreCriterion::dispatch($proposal->id, $runId, $queue, $attempt + 1)->delay(now()->addSeconds(30 * $attempt));

                    return;
                }
                // Keep everything scored so far and let the evaluator resume later.
                $this->setItem($proposal->id, $runId, $questionId, ['status' => 'pending', 'error' => $e->getMessage()], [
                    'status' => 'paused',
                    'message' => 'Paused: the AI service usage limit was reached. Resume later to score the remaining items.',
                ]);

                return;

            case AiScoringException::FATAL:
                $this->store->update($proposal->id, function (?array $run) use ($runId, $queue, $e) {
                    if (($run['run_id'] ?? null) !== $runId) {
                        return null;
                    }
                    foreach ($queue as $id) {
                        $run['items'][$id] = [...($run['items'][$id] ?? self::blankItem()), 'status' => 'failed', 'error' => $e->getMessage()];
                    }

                    return [...$run, 'status' => 'failed', 'message' => $e->getMessage(), 'finished_at' => now()->toIso8601String()];
                });
                Audit::log('ai_scoring_failed', $e->getMessage(), $proposal, $this->store->get($proposal->id)['started_by'] ?? null);

                return;

            case AiScoringException::RETRYABLE:
                if ($canRetry) {
                    $this->setItem($proposal->id, $runId, $questionId, ['error' => $e->getMessage().' Retrying…']);
                    ScoreCriterion::dispatch($proposal->id, $runId, $queue, $attempt + 1)->delay(now()->addSeconds(5 * $attempt));

                    return;
                }
                // Out of attempts: fall through and mark it failed.

            default: // REFUSED, or RETRYABLE with no attempts left
                $this->setItem($proposal->id, $runId, $questionId, ['status' => 'failed', 'error' => $e->getMessage()]);
                ScoreCriterion::dispatch($proposal->id, $runId, $rest);
        }
    }

    private function finish(Proposal $proposal, string $runId): void
    {
        $run = $this->store->update($proposal->id, function (?array $run) use ($runId) {
            if (($run['run_id'] ?? null) !== $runId) {
                return null;
            }

            $statuses = collect($run['items'])->pluck('status');
            $failed = $statuses->filter(fn ($s) => $s === 'failed')->count();
            $scored = $statuses->filter(fn ($s) => $s === 'scored')->count();

            return [
                ...$run,
                'status' => $scored === 0 && $failed > 0 ? 'failed' : 'completed',
                'message' => $failed > 0 ? "{$failed} item(s) could not be scored by the AI. Re-run them or score them manually." : null,
                'finished_at' => now()->toIso8601String(),
            ];
        });

        if (($run['run_id'] ?? null) !== $runId) {
            return;
        }

        $scored = collect($run['items'])->where('status', 'scored')->count();
        $total = count($run['items']);
        Audit::log('ai_scoring_finished', "AI scored {$scored} of {$total} item(s) using {$run['model']}", $proposal, $run['started_by']);

        $proposal->scorer?->notify(new WorkflowNotification(
            'AI scoring finished',
            "The AI scored {$scored} of {$total} items of '{$proposal->title}'. Review and accept or override each score.",
            $proposal,
            "/scoring/{$proposal->id}",
        ));
    }

    /**
     * Update one item (and optionally run-level fields) if the run hasn't been superseded.
     *
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $runFields
     */
    private function setItem(int $proposalId, string $runId, int $questionId, array $fields, array $runFields = []): bool
    {
        $run = $this->store->update($proposalId, function (?array $run) use ($runId, $questionId, $fields, $runFields) {
            if (($run['run_id'] ?? null) !== $runId) {
                return null;
            }
            $run['items'][$questionId] = [...($run['items'][$questionId] ?? self::blankItem()), ...$fields];

            return [...$run, ...$runFields];
        });

        return ($run['run_id'] ?? null) === $runId;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function setRun(int $proposalId, string $runId, array $fields): void
    {
        $this->store->update($proposalId, fn (?array $run) => ($run['run_id'] ?? null) === $runId ? [...$run, ...$fields] : null);
    }

    /**
     * @return array<string, mixed>
     */
    private static function blankItem(): array
    {
        return [
            'status' => 'pending',
            'ai_score' => null,
            'analysis' => null,
            'recommendation' => null,
            'form_comment' => null,
            'evidence_sections' => [],
            'error' => null,
            'attempts' => 0,
            'model' => null,
            'evaluated_at' => null,
        ];
    }
}
