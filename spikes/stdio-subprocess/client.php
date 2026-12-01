<?php
// Spike (spike-stdio-subprocess-windows): parent-side helpers that drive child.php
// over stdin/stdout with newline-delimited JSON (NDJSON). Functions only, no side effects.
//
// Two transports for the child's stdin/stdout:
//   pipe   -> ['pipe', 'r'] / ['pipe', 'w'] (anonymous Windows pipes)
//   socket -> ['socket'] / ['socket'] (socket pair, PHP >= 8.0)
//
// Measured on XAMPP PHP 8.2 Windows (see docs/risks-and-open-questions.md):
//   - pipe: stream_select() always reports the stdout pipe readable and
//     stream_set_blocking(false) fails, so fgets() on an empty pipe blocks forever.
//     The only safe read is polling fstat()['size'] (bytes waiting) and reading
//     exactly that many bytes, with a deadline.
//   - socket: stream_select() and non-blocking mode work, so reads and writes
//     have native timeouts.
//
// Throwaway spike code: never served, never used by app code. Since ADR 0002 the app
// has no MCP client; these parent-side rules apply to tests that start mcp/server.php.

declare(strict_types=1);

/**
 * Starts child.php with the array form of proc_open.
 *
 * @param 'pipe'|'socket' $transport
 * @param array<string, string> $extraEnv merged over the parent environment
 * @return array<string, mixed>
 */
function spike_stdio_start(string $transport, array $extraEnv = []): array
{
    if ($transport === 'pipe') {
        $in = ['pipe', 'r'];
        $out = ['pipe', 'w'];
    } elseif ($transport === 'socket') {
        $in = ['socket'];
        $out = ['socket'];
    } else {
        throw new InvalidArgumentException("Unknown transport '{$transport}' (use pipe or socket)");
    }

    // stderr goes to a temporary file: an unread stderr pipe can fill up and block the child.
    $stderrPath = tempnam(sys_get_temp_dir(), 'spk');
    if ($stderrPath === false) {
        throw new RuntimeException('Could not create the stderr temporary file');
    }

    // Merge, never replace: on Windows a bare environment loses SystemRoot and friends.
    $env = array_merge(getenv(), $extraEnv);

    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/child.php'],
        [0 => $in, 1 => $out, 2 => ['file', $stderrPath, 'w']],
        $pipes,
        null,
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
        'transport' => $transport,
        'stderr_path' => $stderrPath,
        'buffer' => '',
        'exitcode' => null,
        'stopped' => false,
    ];
    if ($status['running'] === false) {
        $child['exitcode'] = (int) $status['exitcode'];
    }

    if ($transport === 'socket') {
        stream_set_blocking($child['stdin'], false);
        stream_set_blocking($child['stdout'], false);
    }

    return $child;
}

/**
 * proc_get_status() reports a real exit code only on the first call that sees the
 * process stopped; keep it.
 *
 * @param array<string, mixed> $child
 */
function spike_stdio_running(array &$child): bool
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
 * Sends one JSON line and reads one response line within $timeoutSeconds.
 * Throws RuntimeException on timeout ("timeout after N s") or EOF ("child exited").
 *
 * @param array<string, mixed> $child
 * @param array<string, mixed> $message
 * @return array<string, mixed>
 */
function spike_stdio_request(array &$child, array $message, float $timeoutSeconds): array
{
    $deadline = microtime(true) + $timeoutSeconds;
    $line = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

    spike_stdio_write($child, $line, $deadline, $timeoutSeconds);
    $response = spike_stdio_read_line($child, $deadline, $timeoutSeconds);

    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Invalid JSON response line from the child');
    }
    return $decoded;
}

/**
 * @param array<string, mixed> $child
 */
function spike_stdio_write(array &$child, string $data, float $deadline, float $timeoutSeconds): void
{
    $length = strlen($data);
    $written = 0;
    while ($written < $length) {
        if ($child['transport'] === 'socket') {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new RuntimeException("timeout after {$timeoutSeconds} s (writing)");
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
        }
        // pipe: blocking write (non-blocking mode is not available on Windows pipes).
        // It returns as soon as the child has read the bytes; a child that never
        // reads its stdin would block here. Acceptable for the spike, see findings.
        $n = @fwrite($child['stdin'], substr($data, $written, 65536));
        if ($n === false) {
            throw new RuntimeException('child exited (write to stdin failed)');
        }
        if ($n === 0 && $child['transport'] === 'pipe') {
            throw new RuntimeException('child exited (write to stdin returned 0)');
        }
        $written += $n;
    }
    @fflush($child['stdin']);
}

/**
 * @param array<string, mixed> $child
 */
function spike_stdio_read_line(array &$child, float $deadline, float $timeoutSeconds): string
{
    while (true) {
        $pos = strpos($child['buffer'], "\n");
        if ($pos !== false) {
            $line = substr($child['buffer'], 0, $pos);
            $child['buffer'] = (string) substr($child['buffer'], $pos + 1);
            return $line;
        }

        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException("timeout after {$timeoutSeconds} s (reading)");
        }

        if ($child['transport'] === 'socket') {
            $read = [$child['stdout']];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, (int) $remaining, (int) (fmod($remaining, 1.0) * 1_000_000));
            if ($ready === false) {
                throw new RuntimeException('stream_select failed while reading');
            }
            if ($ready === 0) {
                continue; // deadline check at the top of the loop
            }
            $chunk = fread($child['stdout'], 65536);
            if ($chunk === false || ($chunk === '' && feof($child['stdout']))) {
                spike_stdio_running($child);
                throw new RuntimeException('child exited (EOF on stdout)');
            }
            $child['buffer'] .= $chunk;
            continue;
        }

        // pipe: never fgets()/fread() more than is waiting; poll the byte count.
        $available = spike_stdio_pipe_available($child['stdout']);
        if ($available > 0) {
            $chunk = fread($child['stdout'], min($available, 1 << 20));
            if ($chunk === false) {
                throw new RuntimeException('fread failed on the stdout pipe');
            }
            $child['buffer'] .= $chunk;
            continue;
        }
        if (!spike_stdio_running($child)) {
            // The child may have written its last bytes just before exiting.
            if (spike_stdio_pipe_available($child['stdout']) > 0) {
                continue;
            }
            throw new RuntimeException('child exited (EOF on stdout)');
        }
        usleep(10_000);
    }
}

/**
 * Bytes waiting in a Windows pipe, as reported by fstat()['size'].
 *
 * @param resource $pipe
 */
function spike_stdio_pipe_available($pipe): int
{
    $stat = @fstat($pipe);
    return is_array($stat) ? (int) $stat['size'] : 0;
}

/**
 * Closes stdin, waits up to $graceSeconds for the child to exit by itself, otherwise
 * terminates it. Returns the exit code. Safe to call twice.
 *
 * @param array<string, mixed> $child
 */
function spike_stdio_stop(array &$child, float $graceSeconds = 2.0): int
{
    if ($child['stopped']) {
        return (int) $child['exitcode'];
    }

    if (is_resource($child['stdin'])) {
        fclose($child['stdin']);
    }

    $deadline = microtime(true) + $graceSeconds;
    while (spike_stdio_running($child) && microtime(true) < $deadline) {
        usleep(10_000);
    }

    if (spike_stdio_running($child)) {
        // Required: proc_close() waits for the child to exit, so without this a hung
        // child would block the parent.
        proc_terminate($child['process']);
        $killDeadline = microtime(true) + 5.0;
        while (spike_stdio_running($child) && microtime(true) < $killDeadline) {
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

    if (is_file($child['stderr_path'])) {
        @unlink($child['stderr_path']);
    }
    $child['stopped'] = true;

    return (int) $child['exitcode'];
}

/**
 * True only if tasklist lists a process with this PID. Matches the quoted PID in the
 * CSV row, never the (localized) "no tasks" message.
 */
function spike_stdio_pid_running(int $pid): bool
{
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open(
        ['tasklist', '/FI', "PID eq {$pid}", '/FO', 'CSV', '/NH'],
        [0 => ['file', $null, 'r'], 1 => ['pipe', 'w'], 2 => ['file', $null, 'w']],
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
