<?php
// MCP stdio transport (ADR 0002): newline-delimited JSON-RPC 2.0 on STDIN/STDOUT.
// STDOUT carries only JSON-RPC lines; diagnostics go to STDERR. Never started by the app.
// Usage (from any directory): php <repo>/mcp/server.php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

// Config and the database are loaded only when a tool runs (script-relative via APP_ROOT).
$server = new App\Mcp\Server(App\Tools\ToolRegistry::fromDefaultConfig(), static function (string $line): void {
    fwrite(STDERR, $line . "\n");
});

while (($line = fgets(STDIN)) !== false) {
    if (str_ends_with($line, "\n")) {
        $line = substr($line, 0, -1);
        if (str_ends_with($line, "\r")) {
            $line = substr($line, 0, -1);
        }
    }
    if (trim($line) === '') {
        continue;
    }

    $response = $server->handleLine($line);
    if ($response === null) {
        continue;
    }

    $data = $response . "\n";
    $written = 0;
    while ($written < strlen($data)) {
        $n = fwrite(STDOUT, substr($data, $written));
        if ($n === false || $n === 0) {
            fwrite(STDERR, "mcp/server.php: write to STDOUT failed\n");
            exit(1);
        }
        $written += $n;
    }
    fflush(STDOUT);
}

exit(0);
