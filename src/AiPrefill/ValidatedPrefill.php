<?php

declare(strict_types=1);

namespace App\AiPrefill;

/**
 * The result of validating one AI Prefill answer against the database
 * (feature api-work-order-inference, docs/specs/api-work-order-inference.md).
 *
 * Every value is either a row read from the database (names never come from the LLM) or null.
 * The priority is the validated L3's default priority, never a value from the model.
 * $notes holds the validator's prefill notes only: they go to the AI Prefill log, never to a
 * response.
 */
final readonly class ValidatedPrefill
{
    /**
     * @param array{id: int, name: string, location_type: array{id: int, name: string}}|null $location
     * @param array{id: int, name: string}|null $level1Typology
     * @param array{id: int, name: string}|null $level2Typology
     * @param array{id: int, name: string}|null $level3Typology
     * @param array{code: string, name: string}|null $priority
     * @param array{id: int, first_name: string, last_names: string}|null $assignee
     * @param list<string> $notes validator notes, one per blanked value, in rule order
     */
    public function __construct(
        public ?array $location,
        public ?array $level1Typology,
        public ?array $level2Typology,
        public ?array $level3Typology,
        public ?array $priority,
        public ?array $assignee,
        public array $notes,
    ) {
    }

    /**
     * The `prefill` object of the endpoint response: exactly six keys, in this order.
     * Never notes, raw output, trace or provider data.
     *
     * @return array{location: ?array, level1_typology: ?array, level2_typology: ?array,
     *               level3_typology: ?array, priority: ?array, assignee: ?array}
     */
    public function toResponse(): array
    {
        return [
            'location' => $this->location,
            'level1_typology' => $this->level1Typology,
            'level2_typology' => $this->level2Typology,
            'level3_typology' => $this->level3Typology,
            'priority' => $this->priority,
            'assignee' => $this->assignee,
        ];
    }

    /**
     * The ai_prefill_log.validated_result object: ids (or null) and the priority code (or null).
     *
     * @return array{location_id: ?int, level1_typology_id: ?int, level2_typology_id: ?int,
     *               level3_typology_id: ?int, assignee_user_id: ?int, priority: ?string}
     */
    public function toLogResult(): array
    {
        return [
            'location_id' => $this->location['id'] ?? null,
            'level1_typology_id' => $this->level1Typology['id'] ?? null,
            'level2_typology_id' => $this->level2Typology['id'] ?? null,
            'level3_typology_id' => $this->level3Typology['id'] ?? null,
            'assignee_user_id' => $this->assignee['id'] ?? null,
            'priority' => $this->priority['code'] ?? null,
        ];
    }
}
