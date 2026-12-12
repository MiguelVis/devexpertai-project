<?php
// Frontend JS checks (features ui-login, ui-app-shell): `node --check` on every
// public/assets/js/*.js and the vm harnesses tests/fixtures/ui/auth_harness.js (auth.js + login.js)
// and tests/fixtures/ui/shell_harness.js (shell.js on the real pages), no browser.
// Node is optional test tooling: without node on PATH this file prints one SKIP line.

declare(strict_types=1);

/** Finds node by scanning the PATH directories (no shell). */
function frontend_find_node(): ?string
{
    $names = PHP_OS_FAMILY === 'Windows' ? ['node.exe', 'node'] : ['node'];
    foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
        $dir = trim($dir, " \t\"");
        if ($dir === '') {
            continue;
        }
        foreach ($names as $name) {
            $candidate = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name;
            if (is_file($candidate) && (PHP_OS_FAMILY === 'Windows' || is_executable($candidate))) {
                return $candidate;
            }
        }
    }
    return null;
}

/**
 * Runs a command (array form, no shell) with stdout/stderr to temp files and a deadline.
 *
 * @param list<string> $command
 * @return array{exit: int, stdout: string, stderr: string}
 */
function frontend_run(array $command, float $timeoutSeconds = 30.0): array
{
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $outPath = (string) tempnam(sys_get_temp_dir(), 'hmjs');
    $errPath = (string) tempnam(sys_get_temp_dir(), 'hmjs');
    try {
        $process = proc_open(
            $command,
            [0 => ['file', $null, 'r'], 1 => ['file', $outPath, 'w'], 2 => ['file', $errPath, 'w']],
            $pipes,
            APP_ROOT,
            getenv()
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start ' . basename($command[0]));
        }
        $deadline = microtime(true) + $timeoutSeconds;
        $status = proc_get_status($process);
        while ($status['running'] && microtime(true) < $deadline) {
            usleep(20_000);
            $status = proc_get_status($process);
        }
        if ($status['running']) {
            proc_terminate($process);
            proc_close($process);
            throw new TestFailure(basename($command[0]) . ' did not finish within ' . $timeoutSeconds . ' s');
        }
        proc_close($process);
        return [
            'exit' => (int) $status['exitcode'],
            'stdout' => (string) file_get_contents($outPath),
            'stderr' => (string) file_get_contents($errPath),
        ];
    } finally {
        @unlink($outPath);
        @unlink($errPath);
    }
}

$node = frontend_find_node();
if ($node === null) {
    echo "SKIP tests/ui/frontend_js_test.php: node not found on PATH\n";
    return [];
}

return [
    'node --check accepts every public/assets/js/*.js file' => function () use ($node): void {
        $files = glob(APP_ROOT . '/public/assets/js/*.js') ?: [];
        assert_true(count($files) >= 3, 'Expected auth.js, login.js, shell.js and dashboard.js.');
        foreach ($files as $file) {
            $run = frontend_run([$node, '--check', $file]);
            $detail = str_replace(["\r", "\n"], ' ', substr($run['stderr'], 0, 300));
            assert_same(0, $run['exit'], 'node --check ' . basename($file) . ': ' . $detail);
        }
    },

    'auth.js / login.js harness passes (guard, session, api.post, outcome table)' => function () use ($node): void {
        $run = frontend_run([$node, APP_ROOT . '/tests/fixtures/ui/auth_harness.js', APP_ROOT . '/public']);
        $out = trim($run['stdout']);
        $detail = str_replace(["\r", "\n"], ' ', substr($out . ' ' . $run['stderr'], 0, 500));
        assert_same(0, $run['exit'], 'harness: ' . $detail);
        assert_same(1, preg_match('/^OK (\d+)$/m', $out, $m), 'harness output: ' . $detail);
        assert_true((int) $m[1] >= 100, 'harness ran only ' . $m[1] . ' assertions.');
    },

    'shell.js harness passes (initials, user text, aria-current, menu open/close, no storage/cookie)' => function () use ($node): void {
        $run = frontend_run([$node, APP_ROOT . '/tests/fixtures/ui/shell_harness.js', APP_ROOT . '/public']);
        $out = trim($run['stdout']);
        $detail = str_replace(["\r", "\n"], ' ', substr($out . ' ' . $run['stderr'], 0, 500));
        assert_same(0, $run['exit'], 'shell harness: ' . $detail);
        assert_same(1, preg_match('/^OK (\d+)$/m', $out, $m), 'shell harness output: ' . $detail);
        assert_true((int) $m[1] >= 30, 'shell harness ran only ' . $m[1] . ' assertions.');
    },

    'dashboard.js harness passes (parse/view tables, tiles in API order, loading/error/retry, text only)' => function () use ($node): void {
        $run = frontend_run([$node, APP_ROOT . '/tests/fixtures/ui/dashboard_harness.js', APP_ROOT . '/public']);
        $out = trim($run['stdout']);
        $detail = str_replace(["\r", "\n"], ' ', substr($out . ' ' . $run['stderr'], 0, 500));
        assert_same(0, $run['exit'], 'dashboard harness: ' . $detail);
        assert_same(1, preg_match('/^OK (\d+)$/m', $out, $m), 'dashboard harness output: ' . $detail);
        assert_true((int) $m[1] >= 40, 'dashboard harness ran only ' . $m[1] . ' assertions.');
    },

    'work-orders.js harness passes (parse/view/formatDate tables, rows in API order, local time, states, delegated Ver / Histórico wiring, text only)' => function () use ($node): void {
        $run = frontend_run([$node, APP_ROOT . '/tests/fixtures/ui/work_orders_harness.js', APP_ROOT . '/public']);
        $out = trim($run['stdout']);
        $detail = str_replace(["\r", "\n"], ' ', substr($out . ' ' . $run['stderr'], 0, 500));
        assert_same(0, $run['exit'], 'work orders harness: ' . $detail);
        assert_same(1, preg_match('/^OK (\d+)$/m', $out, $m), 'work orders harness output: ' . $detail);
        assert_true((int) $m[1] >= 50, 'work orders harness ran only ' . $m[1] . ' assertions.');
    },

    'work-order-form.js harness passes (helpers, options, cascade, priority, save, errors, discard, initial values, text only)' => function () use ($node): void {
        $run = frontend_run([$node, APP_ROOT . '/tests/fixtures/ui/work_order_form_harness.js', APP_ROOT . '/public']);
        $out = trim($run['stdout']);
        $detail = str_replace(["\r", "\n"], ' ', substr($out . ' ' . $run['stderr'], 0, 500));
        assert_same(0, $run['exit'], 'work order form harness: ' . $detail);
        assert_same(1, preg_match('/^OK (\d+)$/m', $out, $m), 'work order form harness output: ' . $detail);
        assert_true((int) $m[1] >= 80, 'work order form harness ran only ' . $m[1] . ' assertions.');
    },

    'work-order-form.js edit-mode harness passes (statusRules / buildPatch / validate / outcome tables, prefill, status options from the lifecycle, patch bodies, conflicts, load failures, discard, dialog slot, text only)' => function () use ($node): void {
        $run = frontend_run([$node, APP_ROOT . '/tests/fixtures/ui/work_order_edit_harness.js', APP_ROOT . '/public']);
        $out = trim($run['stdout']);
        $detail = str_replace(["\r", "\n"], ' ', substr($out . ' ' . $run['stderr'], 0, 700));
        assert_same(0, $run['exit'], 'work order edit harness: ' . $detail);
        assert_same(1, preg_match('/^OK (\d+)$/m', $out, $m), 'work order edit harness output: ' . $detail);
        assert_true((int) $m[1] >= 400, 'work order edit harness ran only ' . $m[1] . ' assertions.');
    },

    'status-history.js harness passes (parse/view tables, newest first, cards and table, history dialog, retry, focus, close paths, text only)' => function () use ($node): void {
        $run = frontend_run([$node, APP_ROOT . '/tests/fixtures/ui/status_history_harness.js', APP_ROOT . '/public']);
        $out = trim($run['stdout']);
        $detail = str_replace(["\r", "\n"], ' ', substr($out . ' ' . $run['stderr'], 0, 500));
        assert_same(0, $run['exit'], 'status history harness: ' . $detail);
        assert_same(1, preg_match('/^OK (\d+)$/m', $out, $m), 'status history harness output: ' . $detail);
        assert_true((int) $m[1] >= 60, 'status history harness ran only ' . $m[1] . ' assertions.');
    },

    'work-order-detail.js harness passes: dialog (parse/view tables, every field in order, history, states, retry, focus, one dialog at a time, text only)' => function () use ($node): void {
        $run = frontend_run([$node, APP_ROOT . '/tests/fixtures/ui/work_order_detail_harness.js', APP_ROOT . '/public']);
        $out = trim($run['stdout']);
        $detail = str_replace(["\r", "\n"], ' ', substr($out . ' ' . $run['stderr'], 0, 500));
        assert_same(0, $run['exit'], 'work order detail harness: ' . $detail);
        assert_same(1, preg_match('/^OK (\d+)$/m', $out, $m), 'work order detail harness output: ' . $detail);
        assert_true((int) $m[1] >= 50, 'work order detail harness ran only ' . $m[1] . ' assertions.');
    },

    'ai-prefill.js harness passes (validate/outcome/toInitial tables, dialog, analysing lock, form hand-off, failure paths, discard, text only)' => function () use ($node): void {
        $run = frontend_run([$node, APP_ROOT . '/tests/fixtures/ui/ai_prefill_harness.js', APP_ROOT . '/public']);
        $out = trim($run['stdout']);
        $detail = str_replace(["\r", "\n"], ' ', substr($out . ' ' . $run['stderr'], 0, 500));
        assert_same(0, $run['exit'], 'ai prefill harness: ' . $detail);
        assert_same(1, preg_match('/^OK (\d+)$/m', $out, $m), 'ai prefill harness output: ' . $detail);
        assert_true((int) $m[1] >= 60, 'ai prefill harness ran only ' . $m[1] . ' assertions.');
    },
];
