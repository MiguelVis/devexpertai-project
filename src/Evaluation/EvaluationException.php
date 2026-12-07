<?php

declare(strict_types=1);

namespace App\Evaluation;

use RuntimeException;

/**
 * Controlled failure of the evaluation tooling (feature ai-evaluation-set): an invalid
 * evaluation set, bad command line options, unresolved references or unmergeable reports.
 * Messages are fixed texts that name sample ids and references, never config values or keys.
 */
final class EvaluationException extends RuntimeException
{
}
