<?php
// Tests for eval/samples.json, App\Evaluation\EvaluationSet and EntityResolver (feature
// ai-evaluation-set, docs/specs/ai-evaluation-set.md). Offline except the last tests, which run
// only against the disposable hm_* database named in config/config.php (otherwise one SKIP line):
// they seed a fresh schema (random passwords, never the configured ones) and re-apply
// db/schema.sql at the end. Zero LLM calls.

declare(strict_types=1);

use App\Evaluation\EntityResolver;
use App\Evaluation\EvaluationException;
use App\Evaluation\EvaluationSet;

const EVAL_SET_PATH = APP_ROOT . '/eval/samples.json';

/**
 * A valid one-sample set as a decoded array, with $override merged into the sample.
 *
 * @param array<string, mixed> $override
 * @return array<string, mixed>
 */
function eval_set_doc(array $override = []): array
{
    $sample = [
        'id' => 'e01', 'tags' => ['plain'], 'creator' => 'Pablo Vázquez González',
        'description' => 'El aire de la 214 no enfría.',
        'expected' => ['location' => '214', 'level1' => 'Avería', 'level2' => 'Climatización', 'level3' => 'AC no enfría', 'priority' => 'HIGH', 'assignee' => null],
    ];
    return ['version' => 1, 'samples' => [array_replace($sample, $override)]];
}

/**
 * @param array<string, string|null> $expected
 * @return array<string, mixed>
 */
function eval_set_doc_expected(array $expected): array
{
    $base = eval_set_doc();
    $base['samples'][0]['expected'] = array_replace($base['samples'][0]['expected'], $expected);
    return $base;
}

$loaded = static fn (): EvaluationSet => EvaluationSet::load(EVAL_SET_PATH);
$encode = static fn (mixed $value): string => json_encode($value, JSON_UNESCAPED_UNICODE);

$tests = [
    'samples.json loads: 20 samples, unique ids e01..e20, version 1' => function () use ($loaded): void {
        $set = $loaded();
        assert_same(1, $set->version);
        assert_same(20, count($set->samples()));
        $expected = [];
        for ($i = 1; $i <= 20; $i++) {
            $expected[] = sprintf('e%02d', $i);
        }
        assert_same($expected, $set->ids());
    },

    'every required tag is covered' => function () use ($loaded): void {
        $used = [];
        foreach ($loaded()->samples() as $sample) {
            foreach ($sample['tags'] as $tag) {
                $used[$tag] = true;
            }
        }
        foreach (EvaluationSet::TAGS as $tag) {
            assert_true(isset($used[$tag]), "tag {$tag} is used.");
        }
    },

    'self_assign samples expect the creator as assignee, ambiguous_technician ones none' => function () use ($loaded): void {
        $selfAssign = 0;
        foreach ($loaded()->samples() as $sample) {
            if (in_array('self_assign', $sample['tags'], true)) {
                $selfAssign++;
                assert_same($sample['creator'], $sample['expected']['assignee'], $sample['id']);
            }
            if (in_array('ambiguous_technician', $sample['tags'], true) || in_array('unknown_technician', $sample['tags'], true)) {
                assert_same(null, $sample['expected']['assignee'], $sample['id']);
            }
            if (in_array('unknown_location', $sample['tags'], true)) {
                assert_same(null, $sample['expected']['location'], $sample['id']);
            }
        }
        assert_true($selfAssign >= 3, 'at least three self-assignment samples.');
    },

    'expected typology names appear in docs/seed-data.md' => function () use ($loaded): void {
        $seedDoc = (string) file_get_contents(APP_ROOT . '/docs/seed-data.md');
        foreach ($loaded()->samples() as $sample) {
            foreach (['level1', 'level2', 'level3'] as $level) {
                if ($sample['expected'][$level] !== null) {
                    assert_contains($sample['expected'][$level], $seedDoc, $sample['id'] . ' ' . $level);
                }
            }
        }
    },

    'select: subset in file order, null = all, unknown and duplicate ids throw' => function () use ($loaded): void {
        $set = $loaded();
        $subset = $set->select(['e05', 'e02']);
        assert_same(['e02', 'e05'], array_map(static fn (array $s): string => $s['id'], $subset));
        assert_same(20, count($set->select(null)));
        assert_throws(static fn () => $set->select(['e99']), EvaluationException::class);
        assert_throws(static fn () => $set->select(['e01', 'e01']), EvaluationException::class);
    },

    'schema violations each throw EvaluationException' => function () use ($encode): void {
        $valid = eval_set_doc();
        $cases = [
            'bad JSON' => '{not json',
            'list at the top' => '[]',
            'extra top-level key' => $encode($valid + ['extra' => 1]),
            'missing samples' => $encode(['version' => 1]),
            'version 2' => $encode(['version' => 2, 'samples' => $valid['samples']]),
            'version as string' => $encode(['version' => '1', 'samples' => $valid['samples']]),
            'empty samples' => $encode(['version' => 1, 'samples' => []]),
            'duplicate id' => $encode(['version' => 1, 'samples' => [$valid['samples'][0], $valid['samples'][0]]]),
            'bad id' => $encode(eval_set_doc(['id' => 'x1'])),
            'three-digit id' => $encode(eval_set_doc(['id' => 'e100'])),
            'extra sample key' => $encode(eval_set_doc(['extra' => 'x'])),
            'unknown tag' => $encode(eval_set_doc(['tags' => ['nope']])),
            'empty tags' => $encode(eval_set_doc(['tags' => []])),
            'blank creator' => $encode(eval_set_doc(['creator' => ' '])),
            'blank description' => $encode(eval_set_doc(['description' => " \n"])),
            'description too long' => $encode(eval_set_doc(['description' => str_repeat('a', 65536)])),
            'extra expected key' => $encode(eval_set_doc_expected(['extra' => null])),
            'level2 without level1' => $encode(eval_set_doc_expected(['level1' => null, 'level2' => 'Climatización', 'level3' => null, 'priority' => null])),
            'level3 without level2' => $encode(eval_set_doc_expected(['level2' => null])),
            'priority without level3' => $encode(eval_set_doc_expected(['level3' => null])),
            'level3 without priority' => $encode(eval_set_doc_expected(['priority' => null])),
            'bad priority code' => $encode(eval_set_doc_expected(['priority' => 'URGENT'])),
            'blank expected value' => $encode(eval_set_doc_expected(['location' => ''])),
            'non-string expected value' => $encode(eval_set_doc_expected(['location' => 214])),
        ];
        foreach ($cases as $label => $json) {
            try {
                EvaluationSet::fromJson($json);
            } catch (EvaluationException) {
                continue;
            }
            throw new TestFailure("Expected EvaluationException for: {$label}");
        }
        assert_same(1, count(EvaluationSet::fromJson($encode($valid))->samples()), 'the valid document loads.');
    },

    'a missing file throws EvaluationException' => function (): void {
        assert_throws(static fn () => EvaluationSet::load(APP_ROOT . '/eval/missing.json'), EvaluationException::class);
    },

    'EntityResolver::fromData resolves names, reports problems and checks returned ids' => function (): void {
        $resolver = EntityResolver::fromData(
            [['id' => 1, 'name' => '214'], ['id' => 2, 'name' => 'Piscina']],
            [['id' => 1, 'name' => 'Avería'], ['id' => 2, 'name' => 'Preventivo']],
            [['id' => 10, 'name' => 'Climatización', 'level1_typology_id' => 1], ['id' => 11, 'name' => 'Piscina', 'level1_typology_id' => 2]],
            [
                ['id' => 100, 'name' => 'AC no enfría', 'level2_typology_id' => 10, 'default_priority' => ['code' => 'HIGH']],
                ['id' => 101, 'name' => 'Vaciado', 'level2_typology_id' => 11, 'default_priority' => ['code' => 'LOW']],
            ],
            [['id' => 7, 'first_name' => 'Pablo', 'last_names' => 'Vázquez González'], ['id' => 8, 'first_name' => 'Juan', 'last_names' => 'García Solo']],
        );
        $good = eval_set_doc()['samples'][0];
        assert_same([], $resolver->problems([$good]));
        $resolved = $resolver->resolve($good);
        assert_same(['location' => 1, 'level1' => 1, 'level2' => 10, 'level3' => 100, 'priority' => 'HIGH', 'assignee' => null], $resolved->expected);
        assert_same(7, $resolved->creator->id);
        assert_same('Pablo', $resolved->creator->firstName);

        $bad = $good;
        $bad['id'] = 'e09';
        $bad['creator'] = 'Nadie Nadie';
        $bad['expected']['location'] = '421';
        $bad['expected']['priority'] = 'LOW';
        $bad['expected']['assignee'] = 'Luis';
        $problems = $resolver->problems([$bad]);
        assert_same(['e09: creator "Nadie Nadie"', 'e09: location "421"', 'e09: priority "LOW" is not the default of level3 "AC no enfría"', 'e09: assignee "Luis"'], $problems);
        assert_throws(static fn () => $resolver->resolve($bad), EvaluationException::class);

        // The same L2 name under the other L1 does not resolve (level 2 is keyed by its level 1).
        $wrongParent = $good;
        $wrongParent['expected']['level1'] = 'Preventivo';
        assert_same(['e01: level2 "Climatización"', 'e01: level3 "AC no enfría"'], $resolver->problems([$wrongParent]));

        $ok = ['location' => ['id' => 1], 'level1_typology' => ['id' => 1], 'level2_typology' => ['id' => 10],
            'level3_typology' => ['id' => 100], 'priority' => ['code' => 'HIGH'], 'assignee' => ['id' => 7]];
        assert_same(0, $resolver->returnedInvalidIds($ok));
        assert_same(1, $resolver->returnedInvalidIds(['location' => ['id' => 999]] + $ok));
        assert_same(1, $resolver->returnedInvalidIds(['priority' => ['code' => 'LOW']] + $ok));
        assert_same(2, $resolver->returnedInvalidIds(['level2_typology' => ['id' => 11]] + $ok), 'an L2 under another L1 and the L3 below it.');
        assert_same('Climatización', $resolver->label('level2', 10));
        assert_same('#999', $resolver->label('location', 999));
        assert_same('HIGH', $resolver->label('priority', 'HIGH'));
        assert_same(null, $resolver->label('assignee', null));
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/evaluation/evaluation_set_test.php (live tests): {$skipReason}\n";
    return $tests;
}

$tests['live: every reference of the 20 samples resolves on the seeded database'] = function () use ($loaded): void {
    $pdo = eval_test_seeded_pdo();
    try {
        $resolver = eval_test_resolver($pdo);
        $samples = $loaded()->samples();
        assert_same([], $resolver->problems($samples));
        foreach ($samples as $sample) {
            $resolved = $resolver->resolve($sample);
            assert_true($resolved->creator->id >= 1, $sample['id'] . ' creator.');
            foreach (EvaluationSet::FIELDS as $field) {
                assert_same($sample['expected'][$field] === null, $resolved->expected[$field] === null, $sample['id'] . ' ' . $field);
            }
        }
    } finally {
        eval_test_reset_schema($pdo);
    }
};

$tests['live: deliberate non-matches ("421", "Luis", "Juan") resolve to nothing'] = function (): void {
    $pdo = eval_test_seeded_pdo();
    try {
        $resolver = eval_test_resolver($pdo);
        $probe = eval_set_doc()['samples'][0];
        foreach (['location' => '421', 'assignee' => 'Luis'] as $field => $name) {
            $sample = $probe;
            $sample['expected'][$field] = $name;
            assert_true(count($resolver->problems([$sample])) === 1, "{$name} does not resolve.");
        }
        $sample = $probe;
        $sample['expected']['assignee'] = 'Juan';
        assert_true(count($resolver->problems([$sample])) === 1, 'Juan alone does not resolve.');
        $sample = $probe;
        $sample['creator'] = 'Juan';
        assert_true(count($resolver->problems([$sample])) === 1, 'Juan alone is not a creator.');
    } finally {
        eval_test_reset_schema($pdo);
    }
};

$tests['live: the database is left at the baseline schema'] = function (): void {
    $pdo = test_db_connect();
    eval_test_reset_schema($pdo);
    $count = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    assert_same(0, $count, 'no seeded rows remain.');
};

return $tests;
