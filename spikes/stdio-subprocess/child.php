<?php
// Spike (spike-stdio-subprocess-windows): NDJSON echo child.
// Reads one JSON object per line from STDIN and answers one JSON line on STDOUT.
// Request: {"id": .., "method": .., "params": {..}}. Methods:
//   echo  -> {"id", "result": params}
//   big   -> {"id", "result": "<params.bytes x 'b'>"}
//   env   -> {"id", "result": {"name", "present", "value"}}
//   sleep -> sleeps params.seconds, then {"id", "result": "slept"}
//   exit  -> exits with params.code without answering
// Unknown method or invalid JSON -> {"id", "error": ".."}. Exits 0 on STDIN EOF.
// Writes nothing else to STDOUT; diagnostics go to STDERR.
// Throwaway spike code: never served, never used by app code.

declare(strict_types=1);

function spike_child_answer(array $response): void
{
    $line = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $length = strlen($line);
    $written = 0;
    while ($written < $length) {
        $n = fwrite(STDOUT, substr($line, $written));
        if ($n === false || $n === 0) {
            fwrite(STDERR, "child: write to STDOUT failed\n");
            exit(1);
        }
        $written += $n;
    }
    fflush(STDOUT);
}

while (($line = fgets(STDIN)) !== false) {
    $line = rtrim($line, "\r\n");
    if ($line === '') {
        continue;
    }

    $request = json_decode($line, true);
    if (!is_array($request)) {
        spike_child_answer(['id' => null, 'error' => 'invalid JSON']);
        continue;
    }

    $id = $request['id'] ?? null;
    $method = $request['method'] ?? null;
    $params = is_array($request['params'] ?? null) ? $request['params'] : [];

    switch ($method) {
        case 'echo':
            spike_child_answer(['id' => $id, 'result' => $params]);
            break;
        case 'big':
            spike_child_answer(['id' => $id, 'result' => str_repeat('b', max(0, (int) ($params['bytes'] ?? 0)))]);
            break;
        case 'env':
            $name = (string) ($params['name'] ?? '');
            $value = $name === '' ? false : getenv($name);
            spike_child_answer([
                'id' => $id,
                'result' => ['name' => $name, 'present' => $value !== false, 'value' => $value === false ? null : $value],
            ]);
            break;
        case 'sleep':
            usleep((int) round(((float) ($params['seconds'] ?? 0)) * 1_000_000));
            spike_child_answer(['id' => $id, 'result' => 'slept']);
            break;
        case 'exit':
            exit((int) ($params['code'] ?? 0));
        default:
            spike_child_answer(['id' => $id, 'error' => 'unknown method']);
    }
}

exit(0);
