<?php
// Connection-free static checks of the dashboard (feature ui-dashboard): public/index.html markup
// outside the shell block, the head script order, the dashboard.js source rules and the Dashboard
// section of app.css. The small helpers are local (dashboard_*) so the file also runs alone
// (`php tests/run.php dashboard`), without tests/ui/app_shell_test.php loaded first.

declare(strict_types=1);

function dashboard_source(string $path): string
{
    return str_replace("\r\n", "\n", (string) file_get_contents($path));
}

/** The text between the shell markers of a page (markers excluded); exactly one pair is required. */
function dashboard_shell_block(string $path): string
{
    $html = dashboard_source($path);
    $name = basename($path);
    $start = '<!-- hm-shell:start -->';
    $end = '<!-- hm-shell:end -->';
    assert_same(1, substr_count($html, $start), "{$name}: start markers:");
    assert_same(1, substr_count($html, $end), "{$name}: end markers:");
    $from = strpos($html, $start) + strlen($start);
    $to = strpos($html, $end);
    assert_true($to > $from, "{$name}: the end marker comes before the start marker.");
    $block = substr($html, $from, $to - $from);
    assert_true(strlen($block) > 500, "{$name}: the shell block is suspiciously short.");
    return $block;
}

function dashboard_dom(string $html): DOMDocument
{
    $dom = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $loaded = $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if ($loaded !== true) {
        throw new TestFailure('Could not parse HTML.');
    }
    return $dom;
}

function dashboard_text(DOMNode $node): string
{
    return trim((string) preg_replace('/\s+/u', ' ', $node->textContent));
}

/** @return list<string> */
function dashboard_classes(DOMElement $el): array
{
    return preg_split('/\s+/', trim($el->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
}

function dashboard_one(DOMXPath $xpath, string $query, string $where, ?DOMNode $context = null): DOMElement
{
    $nodes = $context === null ? $xpath->query($query) : $xpath->query($query, $context);
    assert_same(1, $nodes->length, "{$where} ({$query}):");
    $node = $nodes->item(0);
    assert_true($node instanceof DOMElement, "{$where} is not an element.");
    return $node;
}

function dashboard_last_element(DOMElement $parent): DOMElement
{
    $last = null;
    foreach ($parent->childNodes as $child) {
        if ($child instanceof DOMElement) {
            $last = $child;
        }
    }
    assert_true($last !== null, 'No child element.');
    return $last;
}

return [
    '(a) the shell block of index.html equals work-orders.html; data-page dashboard; one h1 "Dashboard"' => function (): void {
        assert_same(
            dashboard_shell_block(APP_ROOT . '/public/work-orders.html'),
            dashboard_shell_block(APP_ROOT . '/public/index.html'),
            'index.html shell block vs work-orders.html:'
        );
        $xpath = new DOMXPath(dashboard_dom(dashboard_source(APP_ROOT . '/public/index.html')));
        assert_same('dashboard', dashboard_one($xpath, '//body', 'body')->getAttribute('data-page'), 'data-page:');
        $h1 = $xpath->query('//h1');
        assert_same(1, $h1->length, 'h1 count:');
        assert_same('Dashboard', dashboard_text($h1->item(0)), 'h1 text:');
    },

    '(b) ids and structure: loading, error with retry, tiles with both groups, inert FAB' => function (): void {
        $xpath = new DOMXPath(dashboard_dom(dashboard_source(APP_ROOT . '/public/index.html')));
        $main = dashboard_one($xpath, '//main[@id="hm-content"]', 'main');

        $loading = dashboard_one($xpath, '//div[@id="dashboard-loading"]', 'loading');
        assert_same('status', $loading->getAttribute('role'), 'loading role:');
        assert_true(!$loading->hasAttribute('hidden'), 'The loading state must be visible by default.');
        assert_same('Cargando…', dashboard_text($loading), 'loading text:');
        assert_true($loading->parentNode->isSameNode($main), 'loading must be a child of main.');
        dashboard_one($xpath, './/span[@aria-hidden="true"][contains(concat(" ", normalize-space(@class), " "), " hm-spinner ")]', 'spinner', $loading);

        $error = dashboard_one($xpath, '//div[@id="dashboard-error"]', 'error panel');
        assert_same('alert', $error->getAttribute('role'), 'error role:');
        assert_true($error->hasAttribute('hidden'), 'The error panel must start hidden.');
        foreach (['w3-panel', 'hm-panel', 'hm-panel-danger'] as $class) {
            assert_true(in_array($class, dashboard_classes($error), true), "error panel lacks {$class}.");
        }
        assert_same('error No se pudieron cargar los datos. Reintentar', dashboard_text($error), 'error panel text:');
        $retry = dashboard_one($xpath, './/button[@id="dashboard-retry"]', 'retry', $error);
        assert_same('button', $retry->getAttribute('type'), 'retry type:');
        assert_same('Reintentar', dashboard_text($retry), 'retry text:');
        assert_true(in_array('hm-retry', dashboard_classes($retry), true), 'retry lacks hm-retry.');

        $tiles = dashboard_one($xpath, '//div[@id="dashboard-tiles"]', 'tiles');
        assert_true($tiles->hasAttribute('hidden'), 'The tiles area must start hidden.');
        $titles = $xpath->query('.//section/h2[contains(concat(" ", normalize-space(@class), " "), " hm-section-title ")]', $tiles);
        assert_same(2, $titles->length, 'group titles:');
        assert_same('Por estado', dashboard_text($titles->item(0)), 'first group:');
        assert_same('Abiertos por prioridad', dashboard_text($titles->item(1)), 'second group:');
        $status = dashboard_one($xpath, './/section[1]/ul[@id="tiles-status"]', 'status list', $tiles);
        $priority = dashboard_one($xpath, './/section[2]/ul[@id="tiles-priority"]', 'priority list', $tiles);
        foreach ([[$status, 'hm-tiles-status'], [$priority, 'hm-tiles-priority']] as [$ul, $extra]) {
            assert_true(in_array('hm-tiles', dashboard_classes($ul), true) && in_array($extra, dashboard_classes($ul), true), "list lacks hm-tiles / {$extra}.");
            assert_same(0, $ul->childNodes->length, 'The tile lists must be empty in the HTML (filled by dashboard.js).');
        }

        $fab = dashboard_one($xpath, '//button[@id="hm-fab-ai"]', 'FAB');
        assert_same('button', $fab->getAttribute('type'), 'FAB type:');
        assert_same('new-ai', $fab->getAttribute('data-action'), 'FAB data-action:');
        assert_true(in_array('hm-fab', dashboard_classes($fab), true), 'FAB lacks hm-fab.');
        assert_true(!$fab->hasAttribute('href') && !$fab->hasAttribute('disabled') && !$fab->hasAttribute('onclick'), 'The FAB must be inert: no href, disabled or onclick.');
        assert_same('auto_awesome Nuevo con IA', dashboard_text($fab), 'FAB text:');
        $icon = dashboard_one($xpath, './/span[contains(concat(" ", normalize-space(@class), " "), " material-symbols-outlined ")]', 'FAB icon', $fab);
        assert_same('true', $icon->getAttribute('aria-hidden'), 'FAB icon aria-hidden:');
        assert_true($fab->parentNode->isSameNode($main), 'The FAB must be a direct child of main.');
        assert_true($main->lastChild !== null && dashboard_last_element($main)->isSameNode($fab), 'The FAB must be the last element of main.');
        assert_same(0, $xpath->query('//a[@href="/ai"] | //main//a')->length, 'No links inside main (no tile links, no FAB link).');
    },

    '(c) index.html has no placeholder, activity list or Stitch-only extras' => function (): void {
        $html = dashboard_source(APP_ROOT . '/public/index.html');
        foreach (['próximamente', 'actividad', 'Histórico', 'Crítica', 'Material', 'Nuevo parte'] as $forbidden) {
            assert_true(!str_contains($html, $forbidden), "index.html contains '{$forbidden}'.");
        }
    },

    '(d) <head> scripts in order: auth.js guard (no defer), shell.js, dashboard.js, work-order-form.js, ai-prefill.js defer' => function (): void {
        $xpath = new DOMXPath(dashboard_dom(dashboard_source(APP_ROOT . '/public/index.html')));
        $scripts = $xpath->query('//head/script');
        $srcs = [];
        foreach ($scripts as $script) {
            $srcs[] = $script->getAttribute('src');
        }
        assert_same(['assets/js/auth.js', 'assets/js/shell.js', 'assets/js/dashboard.js', 'assets/js/work-order-form.js', 'assets/js/ai-prefill.js'], $srcs, 'head scripts:');
        assert_true($scripts->item(0)->hasAttribute('data-require-session'), 'auth.js lacks data-require-session.');
        assert_true(!$scripts->item(0)->hasAttribute('defer') && !$scripts->item(0)->hasAttribute('async'), 'auth.js must not be deferred.');
        for ($i = 1; $i <= 4; $i++) {
            assert_true($scripts->item($i)->hasAttribute('defer'), 'Script ' . $i . ' of the head must be deferred.');
        }
        assert_same(0, $xpath->query('//body//script')->length, 'No scripts in <body>:');
        foreach (['work-orders.html', 'login.html'] as $other) {
            assert_true(!str_contains(dashboard_source(APP_ROOT . '/public/' . $other), 'dashboard.js'), "{$other} must not load dashboard.js.");
        }
    },

    '(e) dashboard.js source: API call by HM.api.post, branches on codes, no status/message use, no names, no timers' => function (): void {
        $js = dashboard_source(APP_ROOT . '/public/assets/js/dashboard.js');
        foreach (['get-work-orders-summary', 'HM.api.post', "'UNAUTHENTICATED'", 'document.createElement', 'textContent', 'removeChild'] as $needle) {
            assert_contains($needle, $js);
        }
        foreach (['.status ===', '.status ==', '.status !==', 'error.message', 'fetch(', 'setTimeout', 'setInterval', 'Storage', 'XMLHttpRequest', '.sort(', '.reduce(', "'/api", '"/api', 'http://', 'https://'] as $forbidden) {
            assert_true(!str_contains($js, $forbidden), "dashboard.js contains '{$forbidden}'.");
        }
        // Names come from the API, never from the client.
        foreach (['Pendiente', 'Asignado', 'En resolución', 'Resuelto', 'Cancelado', 'Alta', 'Media', 'Baja'] as $name) {
            assert_true(!str_contains($js, $name), "dashboard.js hard-codes the name '{$name}'.");
        }
    },

    '(f) app.css has the Dashboard rules: tiles, FAB, reduced motion, 993px 5 / 3 column grids, neutral' => function (): void {
        $css = dashboard_source(APP_ROOT . '/public/assets/css/app.css');
        foreach (['.hm-tiles', '.hm-tile', '.hm-tile-count', '.hm-section-title', '.hm-state', '.hm-spinner', '.hm-fab', '.hm-retry', 'prefers-reduced-motion', '#282A35'] as $needle) {
            assert_contains($needle, $css);
        }
        assert_same(1, preg_match('/\.hm-tiles\s*\{[^}]*grid-template-columns:\s*repeat\(2,\s*1fr\)/s', $css), 'Two columns by default (360px).');
        assert_same(1, preg_match('/\.hm-fab\s*\{[^}]*position:\s*fixed[^}]*min-height:\s*56px/s', $css), 'The FAB is fixed and 56px high.');
        assert_same(1, preg_match('/\.hm-fab\s*\{[^}]*background-color:\s*#00796B/is', $css), 'The FAB uses primaryStrong.');
        $found = false;
        preg_match_all('/@media\s*\(min-width:\s*993px\)\s*\{(.*?)\n\}/s', $css, $blocks);
        foreach ($blocks[1] as $block) {
            if (preg_match('/\.hm-tiles-status\s*\{[^}]*repeat\(5,\s*1fr\)/s', $block) && preg_match('/\.hm-tiles-priority\s*\{[^}]*repeat\(3,\s*1fr\)/s', $block)) {
                $found = true;
            }
        }
        assert_true($found, 'No @media (min-width: 993px) block with the 5 and 3 column grids.');
        foreach (['PENDING' => '#616161', 'ASSIGNED' => '#1976D2', 'SOLVING' => '#00796B', 'SOLVED' => '#2E7D32', 'CANCELLED' => '#455A64', 'HIGH' => '#C62828', 'MEDIUM' => '#FFC107', 'LOW' => '#282A35'] as $code => $color) {
            assert_same(1, preg_match('/\.hm-tile\[data-code="' . $code . '"\]\s*\{\s*border-top-color:\s*' . preg_quote($color, '/') . '/i', $css), "Tone of {$code}:");
        }
    },
];
