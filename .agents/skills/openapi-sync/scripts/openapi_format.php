<?php
// Re-encodes docs/openapi.json (or the given file) in its canonical format: 2-space indentation,
// unescaped slashes and Unicode, LF, final newline. Usage (repo root):
//   php .agents/skills/openapi-sync/scripts/openapi_format.php [docs/openapi.json] [--check]
// --check writes nothing and exits 1 when the file is not in canonical format.
// To edit structurally, decode with json_decode($raw, true), change the array, then call
// openapi_encode() from a scratch script that requires this file, or edit and re-run this.

declare(strict_types=1);

/** @param array<string, mixed> $doc */
function openapi_encode(array $doc): string
{
    $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    // json_encode indents with 4 spaces; the file uses 2.
    $json = preg_replace_callback('/^( +)/m', static fn (array $m): string => str_repeat(' ', intdiv(strlen($m[1]), 2)), $json);
    return $json . "\n";
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $args = array_slice($argv, 1);
    $check = in_array('--check', $args, true);
    $files = array_values(array_filter($args, static fn (string $a): bool => $a !== '--check'));
    $file = $files[0] ?? 'docs/openapi.json';
    $raw = @file_get_contents($file);
    if ($raw === false) {
        fwrite(STDERR, "Cannot read {$file}\n");
        exit(2);
    }
    $doc = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($doc)) {
        fwrite(STDERR, "{$file} is not a JSON object\n");
        exit(2);
    }
    $out = openapi_encode($doc);
    if ($check) {
        echo $out === $raw ? "{$file}: canonical\n" : "{$file}: NOT canonical\n";
        exit($out === $raw ? 0 : 1);
    }
    file_put_contents($file, $out);
    echo $out === $raw ? "{$file}: unchanged\n" : "{$file}: reformatted\n";
}
