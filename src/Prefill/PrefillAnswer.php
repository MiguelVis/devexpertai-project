<?php

declare(strict_types=1);

namespace App\Prefill;

use stdClass;

/**
 * The fixed JSON answer of AI Prefill, parsed leniently from the model's final text.
 *
 * The ids are only what the model proposed: they are not checked against the database here
 * (the inference endpoint validates them). Each id is a JSON integer >= 1 or null.
 */
final readonly class PrefillAnswer
{
    /** The five id keys, in answer order. */
    public const ID_KEYS = [
        'location_id',
        'level1_typology_id',
        'level2_typology_id',
        'level3_typology_id',
        'assignee_user_id',
    ];

    private const DECODE_DEPTH = 32;

    /**
     * @param list<string> $notes
     */
    public function __construct(
        public ?int $locationId,
        public ?int $level1TypologyId,
        public ?int $level2TypologyId,
        public ?int $level3TypologyId,
        public ?int $assigneeUserId,
        public array $notes,
    ) {
    }

    /**
     * Parses the model's final text. Returns null when the text holds no usable JSON object
     * (the caller turns that into PrefillException kind unusable_output).
     *
     * 1. Trim; strip one surrounding Markdown code fence (``` or ```json).
     * 2. Decode as a JSON object; if that fails, retry once on the substring from the first
     *    "{" to the last "}".
     * 3. Per field: a missing key or an invalid value becomes null plus a fixed note; an explicit
     *    null stays null with no note; non-string notes are dropped; extra keys are ignored.
     *    The model's notes come first, then the fixed notes in key order.
     */
    public static function fromModelText(string $text): ?self
    {
        $object = self::decodeObject($text);
        if ($object === null) {
            return null;
        }

        $fields = get_object_vars($object);
        $ids = [];
        $fixedNotes = [];
        foreach (self::ID_KEYS as $key) {
            if (!array_key_exists($key, $fields)) {
                $ids[$key] = null;
                $fixedNotes[] = self::fieldNote($key);
                continue;
            }
            $value = $fields[$key];
            if ($value === null) {
                $ids[$key] = null;
            } elseif (is_int($value) && $value >= 1) {
                $ids[$key] = $value;
            } else {
                $ids[$key] = null;
                $fixedNotes[] = self::fieldNote($key);
            }
        }

        $notes = [];
        $rawNotes = $fields['notes'] ?? null;
        if (is_array($rawNotes) && array_is_list($rawNotes)) {
            foreach ($rawNotes as $note) {
                if (is_string($note)) {
                    $notes[] = $note;
                }
            }
        } else {
            $fixedNotes[] = self::fieldNote('notes');
        }

        return new self(
            $ids['location_id'],
            $ids['level1_typology_id'],
            $ids['level2_typology_id'],
            $ids['level3_typology_id'],
            $ids['assignee_user_id'],
            array_merge($notes, $fixedNotes),
        );
    }

    /**
     * The fixed note for a missing or invalid key (never repeats the received value).
     */
    public static function fieldNote(string $key): string
    {
        return 'Campo ' . $key . ' ausente o no válido en la respuesta de la IA.';
    }

    /**
     * @return array{location_id: ?int, level1_typology_id: ?int, level2_typology_id: ?int,
     *               level3_typology_id: ?int, assignee_user_id: ?int, notes: list<string>}
     */
    public function toArray(): array
    {
        return [
            'location_id' => $this->locationId,
            'level1_typology_id' => $this->level1TypologyId,
            'level2_typology_id' => $this->level2TypologyId,
            'level3_typology_id' => $this->level3TypologyId,
            'assignee_user_id' => $this->assigneeUserId,
            'notes' => $this->notes,
        ];
    }

    private static function decodeObject(string $text): ?stdClass
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        if (preg_match('/\A```(?:json)?[ \t]*\r?\n(.*?)\r?\n?[ \t]*```\z/si', $text, $match) === 1) {
            $text = trim($match[1]);
        }

        $object = self::decode($text);
        if ($object !== null) {
            return $object;
        }

        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        return self::decode(substr($text, $start, $end - $start + 1));
    }

    private static function decode(string $json): ?stdClass
    {
        $decoded = json_decode($json, false, self::DECODE_DEPTH);
        return $decoded instanceof stdClass ? $decoded : null;
    }
}
