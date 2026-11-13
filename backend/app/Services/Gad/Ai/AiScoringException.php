<?php

namespace App\Services\Gad\Ai;

use RuntimeException;
use Throwable;

/**
 * A failed attempt to score one criterion. The kind decides what the scoring run does next.
 */
class AiScoringException extends RuntimeException
{
    /** Timeouts, 5xx and malformed answers: try the same criterion again. */
    public const RETRYABLE = 'retryable';

    /** 429: back off, and pause the run if it keeps happening. */
    public const RATE_LIMITED = 'rate_limited';

    /** The model declined this criterion: mark it failed and move on. */
    public const REFUSED = 'refused';

    /** Bad key, unknown model, rejected request: every criterion would fail the same way, so stop the run. */
    public const FATAL = 'fatal';

    public function __construct(public readonly string $kind, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
