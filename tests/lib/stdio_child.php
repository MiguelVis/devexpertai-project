<?php
// Test helpers for a long-lived stdio child process (e.g. mcp/server.php), following the
// proc_open rules in CONSTRAINTS.md: array-form proc_open, socket descriptors with
// stream_select deadlines, stderr to a temporary file, getenv() merged with extra
// variables, and a stop that closes stdin, waits a grace period, then proc_terminate.
// Adapted from the socket path of spikes/stdio-subprocess/client.php (no dependency on it).

declare(strict_types=1);

/**
 * Starts a child process with socket descriptors for stdin/stdout.
 *
 * @param list<string> $argv e.g. [PHP_BINARY, APP_ROOT . '/mcp/server.php']
 * @param array<string, string> $extraEnv merged over the parent environment
 * @return array<string, mixed>
 */
function stdio_child_start(array $argv, string $cwd, array $extraEnv = []): array
{
    // An unread stderr pipe can fill up and block the child: use a file.
    $stderrPath = tempnam(sys_get_temp_dir(), 'stc');
    if ($stderrPath === false) {
        throw new RuntimeException('Could not create the stderr temporary file');
    }

    // Merge, never replace: on Windows a bare environment loses SystemRoot.
    $env = array_merge(getenv(), $extraEnv);

    $process = proc_open(
        $argv,
        [0 => ['socket'], 1 => ['socket'], 2 => ['file', $stderrPath, 'w']],
        $pipes,
        $cwd,
        $env
    );
    if (!is_resource($process)) {
        @unlink($stderrPath);
        throw new RuntimeException('Could not start the child process');
    }

    $status = proc_get_status($process);
    $child = [
        'process' => $process,
        'stdin' => $pipes[0],
        'stdout' => $pipes[1],
        'pid' => (int) $status['pid'],
        'stderr_path' => $stderrPath,
        'buffer' => '',
        'exitcode' => $status['running'] ? null : (int) $status['exitcode'],
        'stopped' => false,
        'result' => null,
    ];
    stream_set_blocking($child['stdin'], false);
    stream_set_blocking($child['stdout'], false);

    return $child;
}

/**
 * proc_get_status() reports the real exit code only on the first call that sees the
 * process stopped; keep it.
 *
 * @param array<string, mixed> $child
 */
function stdio_child_running(array &$child): bool
{
    if (!is_resource($child['process'])) {
        return false;
    }
    $status = proc_get_status($child['process']);
    if ($status['running'] === false) {
        if ($child['exitcode'] === null) {
            $child['exitcode'] = (int) $status['exitcode'];
        }
        return false;
    }
    return true;
}

/**
 * Writes raw bytes to the child's stdin within $timeout seconds.
 *
 * @param array<string, mixed> $child
 */
function stdio_child_send(array &$child, string $raw, float $timeout = 5.0): void
{
    $deadline = microtime(true) + $timeout;
    $length = strlen($raw);
    $written = 0;
    while ($written < $length) {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException("timeout after {$timeout} s (writing)");
        }
        $read = null;
        $write = [$child['stdin']];
        $except = null;
        $ready = @stream_select($read, $write, $except, (int) $remaining, (int) (fmod($remaining, 1.0) * 1_000_000));
        if ($ready === false) {
            throw new RuntimeException('stream_select failed while writing');
        }
        if ($ready === 0) {
            continue;
        }
        $n = @fwrite($child['stdin'], substr($raw, $written, 65536));
        if ($n === false) {
            throw new RuntimeException('child exited (write to stdin failed)');
        }
        $written += $n;
    }
}

/**
 * Reads one "\n"-terminated line from the child's stdout within $timeout seconds.
 * Returns the line without the "\n" (a "\r" before it is kept, so tests can detect it).
 *
 * @param array<string, mixed> $child
 */
function stdio_child_read_line(array &$child, float $timeout = 5.0): string
{
    $deadline = microtime(true) + $timeout;
    while (true) {
        $pos = strpos($child['buffer'], "\n");
        if ($pos !== false) {
            $line = substr($child['buffer'], 0, $pos);
            $child['buffer'] = (string) substr($child['buffer'], $pos + 1);
            return $line;
        }

        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException("timeout after {$timeout} s (reading)");
        }
        $read = [$child['stdout']];
        $write = null;
        $except = null;
        $ready = @stream_select($read, $write, $except, (int) $remaining, (int) (fmod($remaining, 1.0) * 1_000_000));
        if ($ready === false) {
            throw new RuntimeException('stream_select failed while reading');
        }
        if ($ready === 0) {
            continue;
        }
        $chunk = fread($child['stdout'], 65536);
        if ($chunk === false || ($chunk === '' && feof($child['stdout']))) {
            stdio_child_running($child);
            throw new RuntimeException('child exited (EOF on stdout)');
        }
        $child['buffer'] .= $chunk;
    }
}

/**
 * Closes stdin, drains stdout until EOF within $grace seconds, waits for the exit,
 * terminates the child if it is still running, closes everything and deletes the
 * stderr file. Safe to call twice (returns the first result).
 *
 * @param array<string, mixed> $child
 * @return array{exit: int, leftover: string, stderr: string, terminated: bool}
 */
function stdio_child_stop(array &$child, float $grace = 2.0): array
{
    if ($child['stopped']) {
        return $child['result'];
    }

    if (is_resource($child['stdin'])) {
        fclose($child['stdin']);
    }

    $deadline = microtime(true) + $grace;
    $leftover = $child['buffer'];
    $child['buffer'] = '';

    // Drain stdout to EOF (the child closes it when it exits) within the grace period.
    while (is_resource($child['stdout']) && !feof($child['stdout'])) {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            break;
        }
        $read = [$child['stdout']];
        $write = null;
        $except = null;
        $ready = @stream_select($read, $write, $except, (int) $remaining, (int) (fmod($remaining, 1.0) * 1_000_000));
        if ($ready === false) {
            break;
        }
        if ($ready === 0) {
            continue;
        }
        $chunk = fread($child['stdout'], 65536);
        if ($chunk === false) {
            break;
        }
        $leftover .= $chunk;
    }

    while (stdio_child_running($child) && microtime(true) < $deadline) {
        usleep(10_000);
    }

    $terminated = false;
    if (stdio_child_running($child)) {
        // Required: proc_close() waits for the child, so a hung child would block the parent.
        proc_terminate($child['process']);
        $terminated = true;
        $killDeadline = microtime(true) + 5.0;
        while (stdio_child_running($child) && microtime(true) < $killDeadline) {
            usleep(10_000);
        }
    }

    if (is_resource($child['stdout'])) {
        fclose($child['stdout']);
    }
    $closeCode = is_resource($child['process']) ? proc_close($child['process']) : -1;
    if ($child['exitcode'] === null) {
        $child['exitcode'] = $closeCode;
    }

    $stderr = is_file($child['stderr_path']) ? (string) file_get_contents($child['stderr_path']) : '';
    if (is_file($child['stderr_path'])) {
        @unlink($child['stderr_path']);
    }

    $child['stopped'] = true;
    $child['result'] = [
        'exit' => (int) $child['exitcode'],
        'leftover' => $leftover,
        'stderr' => $stderr,
        'terminated' => $terminated,
    ];
    return $child['result'];
}

/**
 * True only if the OS still lists a process with this PID (tasklist on Windows, /proc elsewhere).
 * Matches the quoted PID in tasklist's CSV row, never its localized "no tasks" message.
 */
function stdio_child_pid_running(int $pid): bool
{
    if (PHP_OS_FAMILY !== 'Windows') {
        return is_dir("/proc/{$pid}");
    }
    $process = proc_open(
        ['tasklist', '/FI', "PID eq {$pid}", '/FO', 'CSV', '/NH'],
        [0 => ['file', 'NUL', 'r'], 1 => ['pipe', 'w'], 2 => ['file', 'NUL', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not run tasklist');
    }
    // tasklist exits on its own; reading to EOF is safe here.
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);

    return str_contains($output, "\"{$pid}\"");
}
