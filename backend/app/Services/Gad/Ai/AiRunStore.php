<?php

namespace App\Services\Gad\Ai;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Persists the AI scoring run of a proposal as JSON on the private disk.
 *
 * TEMPORARY: the database schema for scoring sessions / AI results (scoring_sessions.ai_status,
 * scores.ai_score, ai_analysis, ...) is not final yet. Everything AI-related goes through this class,
 * so moving to tables later only means reimplementing get() and update().
 *
 * Run shape:
 *   run_id, status (queued|running|paused|completed|failed), model, message, started_by,
 *   started_at, finished_at, updated_at,
 *   items: { question_id: { status (pending|scoring|scored|failed), ai_score, analysis, recommendation,
 *            evidence_sections, error, attempts, model, evaluated_at } }
 */
class AiRunStore
{
    /**
     * @return array<string, mixed>|null
     */
    public function get(int $proposalId): ?array
    {
        $path = $this->path($proposalId);
        if (! Storage::disk('local')->exists($path)) {
            return null;
        }

        $run = json_decode((string) Storage::disk('local')->get($path), true);

        return is_array($run) ? $run : null;
    }

    /**
     * Read-modify-write under a lock, so the queue worker and web requests don't overwrite each other.
     *
     * @param  callable(array<string, mixed>|null): (array<string, mixed>|null)  $change  return null to leave the run unchanged
     * @return array<string, mixed>|null the stored run
     */
    public function update(int $proposalId, callable $change): ?array
    {
        return Cache::lock("ai-run:{$proposalId}", 15)->block(10, function () use ($proposalId, $change) {
            $run = $change($this->get($proposalId));
            if ($run === null) {
                return $this->get($proposalId);
            }

            $run['updated_at'] = now()->toIso8601String();
            Storage::disk('local')->put($this->path($proposalId), json_encode($run, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return $run;
        });
    }

    /**
     * Drop the run (a revised document starts over). A job still working on it sees the run gone and stops.
     */
    public function forget(int $proposalId): void
    {
        Cache::lock("ai-run:{$proposalId}", 15)->block(10, fn () => Storage::disk('local')->delete($this->path($proposalId)));
    }

    private function path(int $proposalId): string
    {
        return "ai-scoring/proposal_{$proposalId}.json";
    }
}
