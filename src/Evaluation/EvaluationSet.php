<?php

declare(strict_types=1);

namespace App\Evaluation;

/**
 * The versioned evaluation set of AI Prefill (feature ai-evaluation-set, eval/samples.json,
 * docs/specs/ai-evaluation-set.md). Names, never ids: entities are resolved at run time by
 * EntityResolver. Expected null means the field must stay empty.
 *
 * Rules enforced by fromJson() / load(), each violation an EvaluationException: top-level keys
 * exactly version (1) and samples; ids ^e\d{2}$ unique; each sample exactly id, tags, creator,
 * description, expected; expected exactly the six field keys (string or null); a lower typology
 * level needs the level above; priority is set if and only if level3 is; priority is one of
 * LOW|MEDIUM|HIGH; description non-blank and at most 65535 bytes; tags from TAGS.
 */
final class EvaluationSet
{
    public const VERSION = 1;
    public const MAX_DESCRIPTION_BYTES = 65535;

    /** The six scored fields, in report order. */
    public const FIELDS = ['location', 'level1', 'level2', 'level3', 'priority', 'assignee'];

    public const TAGS = [
        'plain',
        'self_assign',
        'named_technician',
        'ambiguous_technician',
        'unknown_technician',
        'unknown_location',
        'ambiguous_typology',
    ];

    public const PRIORITIES = ['LOW', 'MEDIUM', 'HIGH'];

    private const SAMPLE_KEYS = ['id', 'tags', 'creator', 'description', 'expected'];

    /**
     * @param list<array{id: string, tags: list<string>, creator: string, description: string, expected: array<string, ?string>}> $samples
     */
    private function __construct(public readonly int $version, private readonly array $samples)
    {
    }

    /**
     * @throws EvaluationException
     */
    public static function load(string $path): self
    {
        $json = is_file($path) ? file_get_contents($path) : false;
        if (!is_string($json)) {
            throw new EvaluationException('Evaluation set file not found or unreadable.');
        }
        return self::fromJson($json);
    }

    /**
     * @throws EvaluationException
     */
    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true, 16);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data) || array_is_list($data)) {
            throw new EvaluationException('Evaluation set is not a valid JSON object.');
        }
        $keys = array_keys($data);
        sort($keys);
        if ($keys !== ['samples', 'version']) {
            throw new EvaluationException('Evaluation set top-level keys must be exactly version and samples.');
        }
        if ($data['version'] !== self::VERSION) {
            throw new EvaluationException('Evaluation set version must be the integer ' . self::VERSION . '.');
        }
        $rawSamples = $data['samples'];
        if (!is_array($rawSamples) || !array_is_list($rawSamples) || $rawSamples === []) {
            throw new EvaluationException('Evaluation set samples must be a non-empty list.');
        }

        $samples = [];
        $seen = [];
        foreach ($rawSamples as $index => $raw) {
            $sample = self::validateSample($raw, (int) $index);
            if (isset($seen[$sample['id']])) {
                throw new EvaluationException('Duplicate sample id ' . $sample['id'] . '.');
            }
            $seen[$sample['id']] = true;
            $samples[] = $sample;
        }
        return new self(self::VERSION, $samples);
    }

    /**
     * @return list<array{id: string, tags: list<string>, creator: string, description: string, expected: array<string, ?string>}>
     */
    public function samples(): array
    {
        return $this->samples;
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return array_map(static fn (array $sample): string => $sample['id'], $this->samples);
    }

    /**
     * The samples with these ids, in file order. null selects every sample.
     *
     * @param list<string>|null $ids
     * @return list<array{id: string, tags: list<string>, creator: string, description: string, expected: array<string, ?string>}>
     * @throws EvaluationException for an unknown or duplicated id
     */
    public function select(?array $ids): array
    {
        if ($ids === null) {
            return $this->samples;
        }
        $known = array_flip($this->ids());
        $wanted = [];
        foreach ($ids as $id) {
            if (!isset($known[$id])) {
                throw new EvaluationException('Unknown sample id ' . self::printable($id) . '.');
            }
            if (isset($wanted[$id])) {
                throw new EvaluationException('Duplicate sample id ' . $id . ' in the selection.');
            }
            $wanted[$id] = true;
        }
        return array_values(array_filter(
            $this->samples,
            static fn (array $sample): bool => isset($wanted[$sample['id']])
        ));
    }

    /**
     * @return array{id: string, tags: list<string>, creator: string, description: string, expected: array<string, ?string>}
     */
    private static function validateSample(mixed $raw, int $index): array
    {
        $where = 'Sample #' . ($index + 1);
        if (!is_array($raw) || array_is_list($raw)) {
            throw new EvaluationException($where . ' is not an object.');
        }
        $keys = array_keys($raw);
        sort($keys);
        $expectedKeys = self::SAMPLE_KEYS;
        sort($expectedKeys);
        if ($keys !== $expectedKeys) {
            throw new EvaluationException($where . ' keys must be exactly id, tags, creator, description, expected.');
        }

        $id = $raw['id'];
        if (!is_string($id) || preg_match('/^e\d{2}$/D', $id) !== 1) {
            throw new EvaluationException($where . ' id must match e<two digits>.');
        }
        $where = 'Sample ' . $id;

        $tags = $raw['tags'];
        if (!is_array($tags) || !array_is_list($tags) || $tags === []) {
            throw new EvaluationException($where . ' tags must be a non-empty list.');
        }
        foreach ($tags as $tag) {
            if (!is_string($tag) || !in_array($tag, self::TAGS, true)) {
                throw new EvaluationException($where . ' has an unknown tag.');
            }
        }

        $creator = $raw['creator'];
        if (!is_string($creator) || trim($creator) === '') {
            throw new EvaluationException($where . ' creator must be a non-blank string.');
        }

        $description = $raw['description'];
        if (!is_string($description) || trim($description) === '') {
            throw new EvaluationException($where . ' description must be non-blank.');
        }
        if (strlen($description) > self::MAX_DESCRIPTION_BYTES) {
            throw new EvaluationException($where . ' description is too long.');
        }

        $expected = $raw['expected'];
        if (!is_array($expected) || array_is_list($expected)) {
            throw new EvaluationException($where . ' expected must be an object.');
        }
        $expectedFields = array_keys($expected);
        $fields = self::FIELDS;
        sort($expectedFields);
        sort($fields);
        if ($expectedFields !== $fields) {
            throw new EvaluationException($where . ' expected must have exactly the six field keys.');
        }
        foreach (self::FIELDS as $field) {
            $value = $expected[$field];
            if ($value !== null && (!is_string($value) || trim($value) === '')) {
                throw new EvaluationException($where . ' expected.' . $field . ' must be a non-blank string or null.');
            }
        }
        if ($expected['level2'] !== null && $expected['level1'] === null) {
            throw new EvaluationException($where . ' expected.level2 needs level1.');
        }
        if ($expected['level3'] !== null && $expected['level2'] === null) {
            throw new EvaluationException($where . ' expected.level3 needs level2.');
        }
        if (($expected['priority'] !== null) !== ($expected['level3'] !== null)) {
            throw new EvaluationException($where . ' expected.priority must be set if and only if level3 is.');
        }
        if ($expected['priority'] !== null && !in_array($expected['priority'], self::PRIORITIES, true)) {
            throw new EvaluationException($where . ' expected.priority must be LOW, MEDIUM or HIGH.');
        }

        $ordered = [];
        foreach (self::FIELDS as $field) {
            $ordered[$field] = $expected[$field];
        }
        return [
            'id' => $id,
            'tags' => array_values($tags),
            'creator' => $creator,
            'description' => $description,
            'expected' => $ordered,
        ];
    }

    private static function printable(string $value): string
    {
        return strlen($value) > 40 ? substr($value, 0, 40) . '...' : $value;
    }
}
