<?php
// Tests for the edit hints of get-work-orders / get-work-order (feature ui-edit-work-order,
// docs/specs/ui-edit-work-order.md): the WorkOrderLifecycle helpers, App\Catalog\StatusCatalog and
// App\WorkOrder\WorkOrderEditHints. Connection-free tests always run; the live ones run only against a
// disposable hm_* database named in config/config.php (otherwise one SKIP line). Expected values are
// literals from docs/domain-model.md and db/schema.sql. The MCP read tools and WorkOrderCatalog stay
// byte-identical: asserted here by shape and by source scan.

declare(strict_types=1);

use App\Api\ApiError;
use App\Catalog\StatusCatalog;
use App\Catalog\WorkOrderCatalog;
use App\WorkOrder\WorkOrderEditHints;
use App\WorkOrder\WorkOrderLifecycle;

$schemaPath = APP_ROOT . '/db/schema.sql';
$all = ['PENDING', 'ASSIGNED', 'SOLVING', 'SOLVED', 'CANCELLED'];

/** Runs PHP code in a fresh process; returns its STDOUT. */
$runPhp = static function (string $code): string {
    $outPath = tempnam(sys_get_temp_dir(), 'woh');
    if ($outPath === false) {
        throw new RuntimeException('Could not create a temporary file');
    }
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['file', $null, 'r'], 1 => ['file', $outPath, 'w'], 2 => ['file', $null, 'w']], $pipes);
    if (!is_resource($process)) {
        @unlink($outPath);
        throw new RuntimeException('Could not start php');
    }
    try {
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline && proc_get_status($process)['running']) {
            usleep(20_000);
        }
        if (proc_get_status($process)['running']) {
            proc_terminate($process);
        }
    } finally {
        proc_close($process);
        $output = (string) file_get_contents($outPath);
        @unlink($outPath);
    }
    return $output;
};

/** Source of every PHP file under a directory, by relative name. */
$sources = static function (string $dir): array {
    $out = [];
    foreach (glob($dir . '/*.php') ?: [] as $file) {
        $out[basename($file)] = (string) file_get_contents($file);
    }
    return $out;
};

/** A minimal catalog-shaped work order with the given status code. */
$item = static fn (string $code, string $name = 'x'): array => [
    'id' => 1,
    'created_at' => '2026-01-01T00:00:00Z',
    'status' => ['code' => $code, 'name' => $name],
    'description' => 'd',
];

$tests = [
    'lifecycle helpers agree with resolve() for all five statuses' => function () use ($all): void {
        $table = [
            'PENDING' => [['ASSIGNED', 'CANCELLED'], 'forbidden', 'ASSIGNED', null],
            'ASSIGNED' => [['PENDING', 'SOLVING', 'CANCELLED'], 'required', null, 'PENDING'],
            'SOLVING' => [['SOLVED', 'CANCELLED'], 'required', null, null],
            'SOLVED' => [[], 'required', null, null],
            'CANCELLED' => [[], 'any', null, null],
        ];
        foreach ($all as $code) {
            [$next, $rule, $assign, $unassign] = $table[$code];
            assert_same($next, WorkOrderLifecycle::nextStatuses($code), "{$code} nextStatuses:");
            assert_same($rule, WorkOrderLifecycle::assigneeRule($code), "{$code} assigneeRule:");
            assert_same($assign, WorkOrderLifecycle::implicitOnAssign($code), "{$code} implicitOnAssign:");
            assert_same($unassign, WorkOrderLifecycle::implicitOnUnassign($code), "{$code} implicitOnUnassign:");
            // Cross-check against resolve() with a fitting assignee.
            foreach ($next as $target) {
                $assignee = WorkOrderLifecycle::assigneeRule($target) === 'forbidden' ? null : 7;
                assert_same($target, WorkOrderLifecycle::resolve($code, $target, $assignee), "{$code} -> {$target} resolves:");
            }
            // Every other status is rejected by resolve().
            foreach ($all as $other) {
                if ($other !== $code && !in_array($other, $next, true)) {
                    $assignee = WorkOrderLifecycle::assigneeRule($other) === 'forbidden' ? null : 7;
                    assert_throws(static fn () => WorkOrderLifecycle::resolve($code, $other, $assignee), ApiError::class, "{$code} -> {$other} rejected:");
                }
            }
        }
        assert_same([], WorkOrderLifecycle::nextStatuses('NOPE'), 'unknown nextStatuses:');
        assert_same('any', WorkOrderLifecycle::assigneeRule('NOPE'), 'unknown assigneeRule:');
        assert_same(null, WorkOrderLifecycle::implicitOnAssign('NOPE'), 'unknown implicitOnAssign:');
        assert_same(null, WorkOrderLifecycle::implicitOnUnassign('NOPE'), 'unknown implicitOnUnassign:');
    },

    'routes.php stays lazy: requiring it loads neither WorkOrderEditHints nor StatusCatalog nor config' => function () use ($runPhp): void {
        $code = 'require ' . var_export(APP_ROOT . '/src/bootstrap.php', true) . ';'
            . '$r = require APP_ROOT . "/src/Api/routes.php";'
            . 'echo json_encode(["hints" => class_exists("App\\\\WorkOrder\\\\WorkOrderEditHints", false),'
            . ' "status" => class_exists("App\\\\Catalog\\\\StatusCatalog", false), "config" => class_exists("App\\\\Config", false), "routes" => count($r)]);';
        $result = json_decode($runPhp($code), true);
        assert_same(['hints' => false, 'status' => false, 'config' => false, 'routes' => 15], $result, 'loaded state:');
    },

    'source scan: StatusCatalog and WorkOrderEditHints only read, with explicit columns, no I/O and no Spanish status names' => function () use ($sources): void {
        $files = [
            'StatusCatalog' => (string) file_get_contents(APP_ROOT . '/src/Catalog/StatusCatalog.php'),
            'WorkOrderEditHints' => (string) file_get_contents(APP_ROOT . '/src/WorkOrder/WorkOrderEditHints.php'),
        ];
        assert_contains('SELECT id, code, name, is_closed FROM statuses ORDER BY sort_order', $files['StatusCatalog'], 'status query:');
        assert_same(1, preg_match_all('/->query\s*\(/', $files['StatusCatalog']), 'one query call:');
        foreach ($files as $label => $code) {
            foreach (['/SELECT\s+\*/i', '/\.\*/', '/\bINSERT\b/', '/\bUPDATE\b/', '/\bDELETE\b/', '/\bREPLACE\b/', '/\bDROP\b/', '/\bALTER\b/',
                '/\bTRUNCATE\b/', '/\becho\b/', '/\bprint\b/', '/\bprint_r\b/', '/\bvar_dump\b/', '/\berror_log\s*\(/', '/\bheader\s*\(/', '/\bexit\b/', '/\bdie\b/',
                '/\bexec\s*\(/', '/\bprepare\s*\(/', '/\bfopen\s*\(/', '/file_put_contents/', '/php:\/\//', '/\bstatic\s+\$/'] as $pattern) {
                assert_true(preg_match($pattern, preg_replace('/\/\*.*?\*\//s', '', $code) ?? $code) !== 1, "{$label}: no match for {$pattern}:");
            }
            foreach (['Pendiente', 'Asignado', 'En resolución', 'Resuelto', 'Cancelado'] as $name) {
                assert_true(!str_contains($code, $name), "{$label}: no {$name}:");
            }
        }
        foreach (['PENDING', 'ASSIGNED', 'SOLVING', 'SOLVED', 'CANCELLED'] as $status) {
            assert_true(!str_contains($files['WorkOrderEditHints'], $status), "hints name no {$status}:");
        }
        // Catalog, tools and MCP stay free of the hints.
        $catalog = $sources(APP_ROOT . '/src/Catalog')['WorkOrderCatalog.php'];
        assert_true(!str_contains($catalog, "'lifecycle'") && !str_contains($catalog, 'WorkOrderEditHints'), 'WorkOrderCatalog has no hints:');
        assert_true(!str_contains($catalog, "'is_closed' =>"), 'WorkOrderCatalog adds no is_closed key:');
        foreach (['src/Tools', 'src/Mcp', 'mcp'] as $dir) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . '/' . $dir, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                    $code = (string) file_get_contents($file->getPathname());
                    assert_true(!str_contains($code, 'WorkOrderEditHints') && !str_contains($code, 'StatusCatalog') && !str_contains($code, 'is_closed'), "{$dir}/" . $file->getFilename() . ' has no hints:');
                }
            }
        }
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/api/work_order_edit_hints_test.php (live tests): {$skipReason}\n";
    return $tests;
}

$liveStatuses = static fn (): StatusCatalog => new StatusCatalog(static fn (): PDO => test_db_connect());
$liveHints = static fn (): WorkOrderEditHints => new WorkOrderEditHints($liveStatuses());

$tests += [
    'StatusCatalog lists the five statuses in sort order with a boolean is_closed' => function () use ($schemaPath, $liveStatuses): void {
        test_db_apply_sql_file(test_db_connect(), $schemaPath);
        assert_same(
            [
                ['code' => 'PENDING', 'name' => 'Pendiente', 'is_closed' => false],
                ['code' => 'ASSIGNED', 'name' => 'Asignado', 'is_closed' => false],
                ['code' => 'SOLVING', 'name' => 'En resolución', 'is_closed' => false],
                ['code' => 'SOLVED', 'name' => 'Resuelto', 'is_closed' => true],
                ['code' => 'CANCELLED', 'name' => 'Cancelado', 'is_closed' => true],
            ],
            $liveStatuses()->statuses(),
            'statuses:'
        );
        assert_throws(static fn () => StatusCatalog::fromConfig(['db' => ['name' => '']])->statuses(), RuntimeException::class, 'fromConfig connects on call:');
    },

    'forList appends is_closed after name and changes nothing else; an unknown status code is closed' => function () use ($schemaPath, $liveHints, $item): void {
        test_db_apply_sql_file(test_db_connect(), $schemaPath);
        $items = [$item('PENDING', 'Pendiente'), $item('SOLVING', 'En resolución'), $item('SOLVED', 'Resuelto'), $item('CANCELLED', 'Cancelado'), $item('ZZ_UNKNOWN', 'Raro')];
        $out = $liveHints()->forList($items);
        assert_same([false, false, true, true, true], array_column(array_column($out, 'status'), 'is_closed'), 'is_closed flags:');
        foreach ($out as $i => $row) {
            assert_same(['code', 'name', 'is_closed'], array_keys($row['status']), "row {$i} status keys:");
            assert_same(array_keys($items[$i]), array_keys($row), "row {$i} keys unchanged:");
            assert_same($items[$i]['description'], $row['description'], "row {$i} description:");
            assert_same($items[$i]['status']['name'], $row['status']['name'], "row {$i} name kept:");
        }
        assert_same([], $liveHints()->forList([]), 'empty list:');
    },

    'forDetail: lifecycle for PENDING, ASSIGNED and SOLVING exactly; null for SOLVED, CANCELLED and unknown; key order' => function () use ($schemaPath, $liveHints, $item): void {
        test_db_apply_sql_file(test_db_connect(), $schemaPath);
        $expected = [
            'PENDING' => [
                'statuses' => [
                    ['code' => 'PENDING', 'name' => 'Pendiente', 'assignee' => 'forbidden'],
                    ['code' => 'ASSIGNED', 'name' => 'Asignado', 'assignee' => 'required'],
                    ['code' => 'CANCELLED', 'name' => 'Cancelado', 'assignee' => 'any'],
                ],
                'implicit' => ['assign' => 'ASSIGNED', 'unassign' => null],
            ],
            'ASSIGNED' => [
                'statuses' => [
                    ['code' => 'ASSIGNED', 'name' => 'Asignado', 'assignee' => 'required'],
                    ['code' => 'PENDING', 'name' => 'Pendiente', 'assignee' => 'forbidden'],
                    ['code' => 'SOLVING', 'name' => 'En resolución', 'assignee' => 'required'],
                    ['code' => 'CANCELLED', 'name' => 'Cancelado', 'assignee' => 'any'],
                ],
                'implicit' => ['assign' => null, 'unassign' => 'PENDING'],
            ],
            'SOLVING' => [
                'statuses' => [
                    ['code' => 'SOLVING', 'name' => 'En resolución', 'assignee' => 'required'],
                    ['code' => 'SOLVED', 'name' => 'Resuelto', 'assignee' => 'required'],
                    ['code' => 'CANCELLED', 'name' => 'Cancelado', 'assignee' => 'any'],
                ],
                'implicit' => ['assign' => null, 'unassign' => null],
            ],
            'SOLVED' => null,
            'CANCELLED' => null,
            'ZZ_UNKNOWN' => null,
        ];
        foreach ($expected as $code => $lifecycle) {
            $in = $item($code);
            $in['status_history'] = [];
            $out = $liveHints()->forDetail($in);
            assert_same($lifecycle, $out['lifecycle'], "{$code} lifecycle:");
            assert_same(['id', 'created_at', 'status', 'description', 'status_history', 'lifecycle'], array_keys($out), "{$code} lifecycle is the final key:");
            assert_same($lifecycle === null, $out['status']['is_closed'], "{$code} is_closed:");
            if ($lifecycle !== null) {
                assert_same($code, $out['lifecycle']['statuses'][0]['code'], "{$code} current status first:");
            }
        }
    },

    'catalog output carries no hints (the read tools keep their shape) and reading writes nothing' => function () use ($schemaPath): void {
        $pdo = test_db_connect();
        test_db_apply_sql_file($pdo, $schemaPath);
        $catalog = new WorkOrderCatalog(static fn (): PDO => test_db_connect());
        assert_same([], $catalog->workOrders(), 'empty list:');
        assert_same(null, $catalog->workOrder(1), 'no detail:');
        $before = (int) $pdo->query('SELECT COUNT(*) FROM statuses')->fetchColumn();
        (new StatusCatalog(static fn (): PDO => test_db_connect()))->statuses();
        assert_same($before, (int) $pdo->query('SELECT COUNT(*) FROM statuses')->fetchColumn(), 'statuses untouched:');
    },
];

return $tests;
