<?php
// Test-only php -S docroot for tests/llm/curl_transport_test.php (feature ai-messages-adapter).
// Echoes the request method, path, lowercase header NAMES, the content-type and
// anthropic-version values and the body. It never echoes the value of any auth header.
// Query: ?status=<int> sets the status, ?sleep=<seconds> (max 10) delays the answer,
// ?redirect=1 answers 302 with a Location header.

declare(strict_types=1);

$sleep = (int) ($_GET['sleep'] ?? 0);
if ($sleep > 0) {
    sleep(min(10, $sleep));
}

header('Content-Type: application/json');

if (($_GET['redirect'] ?? '') === '1') {
    header('Location: /index.php?status=200&redirected=1', true, 302);
    echo '{"redirect":true}';
    return;
}

$status = (int) ($_GET['status'] ?? 200);
http_response_code($status >= 100 && $status <= 599 ? $status : 200);

$headers = function_exists('getallheaders') ? getallheaders() : [];
$names = [];
$contentType = null;
$version = null;
foreach ($headers as $name => $value) {
    $lower = strtolower((string) $name);
    $names[] = $lower;
    if ($lower === 'content-type') {
        $contentType = $value;
    } elseif ($lower === 'anthropic-version') {
        $version = $value;
    }
}
sort($names);

echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'path' => parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH),
    'header_names' => $names,
    'content_type' => $contentType,
    'anthropic_version' => $version,
    'body' => file_get_contents('php://input'),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
