<?php

declare(strict_types=1);

namespace App\Evaluation;

use App\Auth\AuthenticatedUser;

/**
 * One evaluation sample with its names resolved to the ids of the current database.
 *
 * expected maps each of EvaluationSet::FIELDS to the expected value: a database id (location,
 * level1, level2, level3, assignee), the priority code, or null (the field must stay empty).
 */
final readonly class ResolvedSample
{
    /**
     * @param list<string> $tags
     * @param array{location: ?int, level1: ?int, level2: ?int, level3: ?int, priority: ?string, assignee: ?int} $expected
     */
    public function __construct(
        public string $id,
        public array $tags,
        public string $description,
        public AuthenticatedUser $creator,
        public array $expected,
    ) {
    }
}
