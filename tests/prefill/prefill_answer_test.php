<?php
// ai-agent-loop Scenario 6: PrefillAnswer::fromModelText() table (fence strip, object fallback,
// per-field null-plus-note rules, toArray() key order). Connection-free, no LLM.

declare(strict_types=1);

use App\Prefill\PrefillAnswer;

/** @return array<string, mixed> */
function pfans_all_null(array $notes = []): array
{
    return [
        'location_id' => null,
        'level1_typology_id' => null,
        'level2_typology_id' => null,
        'level3_typology_id' => null,
        'assignee_user_id' => null,
        'notes' => $notes,
    ];
}

const PFANS_FULL = '{"location_id": 37, "level1_typology_id": 1, "level2_typology_id": 2, "level3_typology_id": 3, "assignee_user_id": 4, "notes": ["Todo encontrado"]}';

/** @return array<string, mixed> */
function pfans_full_expected(): array
{
    return [
        'location_id' => 37,
        'level1_typology_id' => 1,
        'level2_typology_id' => 2,
        'level3_typology_id' => 3,
        'assignee_user_id' => 4,
        'notes' => ['Todo encontrado'],
    ];
}

return [
    'Scenario 6: plain, fenced and prose-wrapped JSON parse to the same answer' => function (): void {
        $cases = [
            'plain' => PFANS_FULL,
            'padded' => "  \n" . PFANS_FULL . "\n\t ",
            'fence json' => "```json\n" . PFANS_FULL . "\n```",
            'fence plain' => "```\n" . PFANS_FULL . "\n```",
            'fence CRLF + JSON tag' => "```JSON\r\n" . PFANS_FULL . "\r\n```",
            'fence surrounded by spaces' => "\n  ```json\n" . PFANS_FULL . "\n```  \n",
            'prose around' => 'Aquí tienes la respuesta: ' . PFANS_FULL . ' Espero que sirva.',
            'prose + fence' => "Resultado:\n```json\n" . PFANS_FULL . "\n```\nFin.",
        ];
        foreach ($cases as $label => $text) {
            $answer = PrefillAnswer::fromModelText($text);
            assert_true($answer instanceof PrefillAnswer, "[{$label}] parsed:");
            assert_same(pfans_full_expected(), $answer->toArray(), "[{$label}]");
        }
    },
    'Scenario 6: toArray() has exactly the six keys in order; properties match' => function (): void {
        $answer = PrefillAnswer::fromModelText('{"notes":[],"assignee_user_id":4,"level3_typology_id":3,"level2_typology_id":2,"level1_typology_id":1,"location_id":37}');
        assert_same(['location_id', 'level1_typology_id', 'level2_typology_id', 'level3_typology_id', 'assignee_user_id', 'notes'], array_keys($answer->toArray()));
        assert_same(37, $answer->locationId);
        assert_same(1, $answer->level1TypologyId);
        assert_same(2, $answer->level2TypologyId);
        assert_same(3, $answer->level3TypologyId);
        assert_same(4, $answer->assigneeUserId);
        assert_same([], $answer->notes);
    },
    'Scenario 6: explicit nulls stay null with no note' => function (): void {
        $answer = PrefillAnswer::fromModelText('{"location_id":null,"level1_typology_id":null,"level2_typology_id":null,"level3_typology_id":null,"assignee_user_id":null,"notes":["Habitación 999 no encontrada"]}');
        assert_same(pfans_all_null(['Habitación 999 no encontrada']), $answer->toArray());
    },
    'Scenario 6: each invalid id value becomes null plus the fixed note' => function (): void {
        $invalid = [
            'string' => '"37"',
            'float' => '37.0',
            'float fraction' => '3.5',
            'exponent' => '1e2',
            'true' => 'true',
            'false' => 'false',
            'zero' => '0',
            'negative' => '-4',
            'list' => '[37]',
            'empty list' => '[]',
            'object' => '{"id":37}',
            'empty object' => '{}',
            'empty string' => '""',
            'beyond PHP_INT_MAX' => '99999999999999999999',
        ];
        foreach (PrefillAnswer::ID_KEYS as $key) {
            foreach ($invalid as $label => $value) {
                $fields = ['location_id' => '37', 'level1_typology_id' => '1', 'level2_typology_id' => '2', 'level3_typology_id' => '3', 'assignee_user_id' => '4'];
                $fields[$key] = $value;
                $json = '{';
                foreach ($fields as $k => $v) {
                    $json .= '"' . $k . '":' . $v . ',';
                }
                $json .= '"notes":["n1"]}';
                $answer = PrefillAnswer::fromModelText($json)->toArray();
                assert_same(null, $answer[$key], "[{$key} {$label}] null:");
                assert_same(['n1', 'Campo ' . $key . ' ausente o no válido en la respuesta de la IA.'], $answer['notes'], "[{$key} {$label}] note:");
                foreach (PrefillAnswer::ID_KEYS as $other) {
                    if ($other !== $key) {
                        assert_true(is_int($answer[$other]), "[{$key} {$label}] {$other} kept:");
                    }
                }
            }
        }
    },
    'Scenario 6: missing keys become null plus notes in key order; model notes first' => function (): void {
        $answer = PrefillAnswer::fromModelText('{"location_id":37,"notes":["Sin tipología"]}');
        assert_same([
            'location_id' => 37,
            'level1_typology_id' => null,
            'level2_typology_id' => null,
            'level3_typology_id' => null,
            'assignee_user_id' => null,
            'notes' => [
                'Sin tipología',
                'Campo level1_typology_id ausente o no válido en la respuesta de la IA.',
                'Campo level2_typology_id ausente o no válido en la respuesta de la IA.',
                'Campo level3_typology_id ausente o no válido en la respuesta de la IA.',
                'Campo assignee_user_id ausente o no válido en la respuesta de la IA.',
            ],
        ], $answer->toArray());

        $empty = PrefillAnswer::fromModelText('{}');
        $expectedNotes = [];
        foreach ([...PrefillAnswer::ID_KEYS, 'notes'] as $key) {
            $expectedNotes[] = PrefillAnswer::fieldNote($key);
        }
        assert_same(pfans_all_null($expectedNotes), $empty->toArray(), '{} gives six notes:');
    },
    'Scenario 6: notes drop non-strings; missing or non-list notes give [] plus the notes note' => function (): void {
        $mixed = PrefillAnswer::fromModelText('{"location_id":null,"level1_typology_id":null,"level2_typology_id":null,"level3_typology_id":null,"assignee_user_id":null,"notes":["a",1,null,true,["b"],{"c":"d"},"e",""]}');
        assert_same(['a', 'e', ''], $mixed->notes);
        $noteNote = 'Campo notes ausente o no válido en la respuesta de la IA.';
        $base = '"location_id":null,"level1_typology_id":null,"level2_typology_id":null,"level3_typology_id":null,"assignee_user_id":null';
        foreach (['missing' => '', 'string' => ',"notes":"texto"', 'object' => ',"notes":{"0":"a"}', 'null' => ',"notes":null', 'number' => ',"notes":3'] as $label => $notes) {
            $answer = PrefillAnswer::fromModelText('{' . $base . $notes . '}');
            assert_same([$noteNote], $answer->notes, "[{$label}]");
        }
    },
    'Scenario 6: extra keys (priority, status, ...) are ignored' => function (): void {
        $answer = PrefillAnswer::fromModelText('{"location_id":37,"level1_typology_id":1,"level2_typology_id":2,"level3_typology_id":3,"assignee_user_id":4,"notes":["Todo encontrado"],"priority":"HIGH","status":"PENDING","priority_id":3}');
        assert_same(pfans_full_expected(), $answer->toArray());
    },
    'Scenario 6: unusable texts return null' => function (): void {
        $cases = [
            'empty' => '',
            'whitespace' => " \n\t ",
            'list' => '[]',
            'string' => '"x"',
            'number' => '42',
            'null' => 'null',
            'markdown without object' => "# Resultado\n\n- Habitación 214\n- Aire acondicionado",
            'fenced list' => "```json\n[1,2]\n```",
            'broken' => '{bad',
            'truncated (max_tokens)' => '{"location_id": 37, "level1_typology_id": 1, "notes": ["Habitac',
            'braces without JSON' => 'usa {esto} y {aquello}',
            'reversed braces' => '} texto {',
            'too deep' => str_repeat('{"a":', 40) . '1' . str_repeat('}', 40),
        ];
        foreach ($cases as $label => $text) {
            assert_same(null, PrefillAnswer::fromModelText($text), "[{$label}]");
        }
    },
    'api-work-order-inference Scenario 9: an array-wrapped answer object is rejected (bare, fenced, inside prose); a bare object in prose still parses' => function (): void {
        $rejected = [
            'bare list' => '[' . PFANS_FULL . ']',
            'padded list' => " \n[ " . PFANS_FULL . " ]\n",
            'two objects' => '[' . PFANS_FULL . ',' . PFANS_FULL . ']',
            'object in the middle of a list' => '["Respuesta", ' . PFANS_FULL . ', "fin"]',
            'fenced object in the middle of a list' => "```json\n[1, " . PFANS_FULL . ", 2]\n```",
            'fenced list' => "```json\n[" . PFANS_FULL . "]\n```",
            'fenced plain list' => "```\n[" . PFANS_FULL . "]\n```",
            'prose before' => 'Respuesta: [' . PFANS_FULL . ']',
            'prose after' => '[' . PFANS_FULL . '] fin',
            'prose both sides, spaced' => "Respuesta:\n[\n  " . PFANS_FULL . "\n]\nfin",
            'prose before, unclosed list' => 'Respuesta: [ ' . PFANS_FULL,
            'prose after, unopened list' => PFANS_FULL . ' ] fin',
            'fenced list in prose' => "Resultado:\n```json\n[" . PFANS_FULL . "]\n```\nFin.",
            'string' => json_encode(PFANS_FULL),
        ];
        foreach ($rejected as $label => $text) {
            assert_same(null, PrefillAnswer::fromModelText($text), "[{$label}]");
        }
        $accepted = [
            'prose around' => 'Aquí tienes: ' . PFANS_FULL . ' Fin.',
            'brackets elsewhere in prose' => 'Opciones [a] y [b]: ' . PFANS_FULL . ' (ver [nota]).',
            'list inside the object' => 'Respuesta: ' . PFANS_FULL . "\n",
        ];
        foreach ($accepted as $label => $text) {
            $answer = PrefillAnswer::fromModelText($text);
            assert_true($answer instanceof PrefillAnswer, "[{$label}] parsed:");
            assert_same(pfans_full_expected(), $answer->toArray(), "[{$label}]");
        }
    },
];
