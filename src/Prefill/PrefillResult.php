<?php

declare(strict_types=1);

namespace App\Prefill;

/**
 * Successful AI Prefill run: the parsed answer (ids not yet validated) and the run's trace.
 */
final readonly class PrefillResult
{
    public function __construct(
        public PrefillAnswer $answer,
        public PrefillTrace $trace,
    ) {
    }
}
