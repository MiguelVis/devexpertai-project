<?php
// Frontend over php -S -t public (feature ui-login, no database): pages and every asset they
// reference are served with the right type; api/login errors that need no DB keep their codes.

declare(strict_types=1);

/** @return list<string> local asset URLs referenced by a served page (href/src), deduplicated */
function frontend_served_refs(string $html): array
{
    $dom = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML($html, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $refs = [];
    foreach ((new DOMXPath($dom))->query('//*[@href] | //*[@src]') as $node) {
        /** @var DOMElement $node */
        $refs[] = $node->hasAttribute('href') ? $node->getAttribute('href') : $node->getAttribute('src');
    }
    return array_values(array_unique($refs));
}

return [
    'php -S serves /, index.html, work-orders.html, login.html and every referenced asset (work-order-detail.js via work-orders.html; the old work-order.html page is gone)' => function (): void {
        $server = start_dev_server(APP_ROOT . '/public');
        try {
            $base = $server['base_url'];
            $assets = [];
            foreach (['/', '/index.html', '/work-orders.html', '/login.html'] as $page) {
                $res = http_request('GET', $base . $page);
                assert_same(200, $res['status'], "GET {$page}:");
                $type = (string) http_header($res['headers'], 'Content-Type');
                assert_true(str_starts_with($type, 'text/html'), "GET {$page} Content-Type was '{$type}'.");
                foreach (frontend_served_refs($res['body']) as $ref) {
                    $assets[$ref] = true;
                }
            }
            assert_true(isset($assets['assets/js/auth.js'], $assets['assets/js/login.js'], $assets['assets/js/shell.js'], $assets['assets/js/dashboard.js'], $assets['assets/js/work-orders.js'], $assets['assets/js/work-order-form.js'], $assets['assets/js/ai-prefill.js'], $assets['assets/js/status-history.js'], $assets['assets/js/work-order-detail.js'], $assets['assets/css/app.css'], $assets['assets/img/brand/logo-mark.png'], $assets['work-orders.html']), 'Expected app assets not referenced.');
            assert_true(!isset($assets['assets/js/home.js']), 'home.js is still referenced.');
            assert_same(404, http_request('GET', $base . '/work-order.html')['status'], 'GET work-order.html (removed page):');
            assert_same(404, http_request('GET', $base . '/assets/js/home.js')['status'], 'GET assets/js/home.js:');
            foreach (array_keys($assets) as $ref) {
                $res = http_request('GET', $base . '/' . $ref);
                assert_same(200, $res['status'], "GET {$ref}:");
                $type = strtolower((string) http_header($res['headers'], 'Content-Type'));
                if (str_ends_with($ref, '.css')) {
                    assert_true(str_starts_with($type, 'text/css'), "{$ref} Content-Type was '{$type}'.");
                } elseif (str_ends_with($ref, '.js')) {
                    assert_true(
                        str_starts_with($type, 'text/javascript') || str_starts_with($type, 'application/javascript'),
                        "{$ref} Content-Type was '{$type}'."
                    );
                } elseif (str_ends_with($ref, '.png')) {
                    assert_true(str_starts_with($type, 'image/png'), "{$ref} Content-Type was '{$type}'.");
                }
            }
        } finally {
            stop_dev_server($server);
        }
    },

    'php -S: api/login answers 422 VALIDATION_ERROR for {} and 400 INVALID_JSON for [1]' => function (): void {
        $server = start_dev_server(APP_ROOT . '/public');
        try {
            $base = $server['base_url'];
            $empty = http_request('POST', $base . '/api/login', '{}');
            assert_same(422, $empty['status'], 'POST {}:');
            $json = json_decode($empty['body'], true);
            assert_same('VALIDATION_ERROR', $json['error']['code'] ?? null);
            assert_same(['password', 'username'], (static function (array $f): array { $k = array_keys($f); sort($k); return $k; })($json['error']['fields'] ?? []));

            $list = http_request('POST', $base . '/api/login', '[1]');
            assert_same(400, $list['status'], 'POST [1]:');
            assert_same('INVALID_JSON', json_decode($list['body'], true)['error']['code'] ?? null);
        } finally {
            stop_dev_server($server);
        }
    },
];
