<?php
// Connection-free static checks of the work order list (feature ui-work-order-list): public/work-orders.html
// markup outside the shell block, the inert buttons, the head script order, the work-orders.js source
// rules and the Work order list section of app.css. The helpers are local (wolist_*) so the file also
// runs alone (`php tests/run.php work_order_list`).

declare(strict_types=1);

function wolist_source(string $path): string
{
    return str_replace("\r\n", "\n", (string) file_get_contents($path));
}

/** The text between the shell markers of a page (markers excluded); exactly one pair is required. */
function wolist_shell_block(string $path): string
{
    $html = wolist_source($path);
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

function wolist_dom(string $html): DOMDocument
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

function wolist_text(DOMNode $node): string
{
    return trim((string) preg_replace('/\s+/u', ' ', $node->textContent));
}

/** @return list<string> */
function wolist_classes(DOMElement $el): array
{
    return preg_split('/\s+/', trim($el->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
}

function wolist_one(DOMXPath $xpath, string $query, string $where, ?DOMNode $context = null): DOMElement
{
    $nodes = $context === null ? $xpath->query($query) : $xpath->query($query, $context);
    assert_same(1, $nodes->length, "{$where} ({$query}):");
    $node = $nodes->item(0);
    assert_true($node instanceof DOMElement, "{$where} is not an element.");
    return $node;
}

function wolist_last_element(DOMElement $parent): DOMElement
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

/** Whitespace-normalised markup of a node, for comparing the FAB of two pages. */
function wolist_markup(DOMDocument $dom, DOMNode $node): string
{
    return trim((string) preg_replace('/\s+/', ' ', (string) $dom->saveHTML($node)));
}

return [
    '(a) the shell block of work-orders.html equals index.html; data-page work-orders; one h1 "Partes" directly in main' => function (): void {
        assert_same(
            wolist_shell_block(APP_ROOT . '/public/index.html'),
            wolist_shell_block(APP_ROOT . '/public/work-orders.html'),
            'work-orders.html shell block vs index.html:'
        );
        $xpath = new DOMXPath(wolist_dom(wolist_source(APP_ROOT . '/public/work-orders.html')));
        assert_same('work-orders', wolist_one($xpath, '//body', 'body')->getAttribute('data-page'), 'data-page:');
        assert_same(1, $xpath->query('//h1')->length, 'h1 count:');
        $h1 = wolist_one($xpath, '//main[@id="hm-content"]/h1', 'h1 directly in main');
        assert_same('Partes', wolist_text($h1), 'h1 text:');
    },

    '(b) ids and structure: toolbar, loading, error with retry, empty, content with cards and the eight-column table' => function (): void {
        $xpath = new DOMXPath(wolist_dom(wolist_source(APP_ROOT . '/public/work-orders.html')));
        $main = wolist_one($xpath, '//main[@id="hm-content"]', 'main');

        $toolbar = wolist_one($xpath, '//div[contains(concat(" ", normalize-space(@class), " "), " hm-list-toolbar ")]', 'toolbar');
        assert_true($toolbar->parentNode->isSameNode($main), 'The toolbar must be a child of main.');
        $count = wolist_one($xpath, './/span[@id="list-count"]', 'count', $toolbar);
        assert_true($count->hasAttribute('hidden'), 'The count badge must start hidden.');
        assert_true(in_array('hm-count', wolist_classes($count), true), 'count lacks hm-count.');
        $new = wolist_one($xpath, './/button[@id="hm-new-work-order"]', 'Nuevo parte', $toolbar);
        assert_same('add Nuevo parte', wolist_text($new), 'Nuevo parte text:');
        assert_same('new-manual', $new->getAttribute('data-action'), 'Nuevo parte data-action:');
        assert_true(in_array('hm-button-primary', wolist_classes($new), true), 'Nuevo parte must be primary.');

        $loading = wolist_one($xpath, '//div[@id="list-loading"]', 'loading');
        assert_same('status', $loading->getAttribute('role'), 'loading role:');
        assert_true(!$loading->hasAttribute('hidden'), 'The loading state must be visible by default.');
        assert_same('Cargando…', wolist_text($loading), 'loading text:');
        wolist_one($xpath, './/span[@aria-hidden="true"][contains(concat(" ", normalize-space(@class), " "), " hm-spinner ")]', 'spinner', $loading);

        $error = wolist_one($xpath, '//div[@id="list-error"]', 'error panel');
        assert_same('alert', $error->getAttribute('role'), 'error role:');
        assert_true($error->hasAttribute('hidden'), 'The error panel must start hidden.');
        foreach (['w3-panel', 'hm-panel', 'hm-panel-danger'] as $class) {
            assert_true(in_array($class, wolist_classes($error), true), "error panel lacks {$class}.");
        }
        assert_same('error No se pudieron cargar los datos. Reintentar', wolist_text($error), 'error panel text:');
        $retry = wolist_one($xpath, './/button[@id="list-retry"]', 'retry', $error);
        assert_same('button', $retry->getAttribute('type'), 'retry type:');
        assert_same('Reintentar', wolist_text($retry), 'retry text:');

        $empty = wolist_one($xpath, '//div[@id="list-empty"]', 'empty state');
        assert_true($empty->hasAttribute('hidden'), 'The empty state must start hidden.');
        assert_same('assignment Todavía no hay partes de trabajo. add Nuevo parte', wolist_text($empty), 'empty text:');
        $emptyNew = wolist_one($xpath, './/button[@id="list-empty-new"]', 'empty Nuevo parte', $empty);
        assert_same('new-manual', $emptyNew->getAttribute('data-action'), 'empty Nuevo parte data-action:');

        $content = wolist_one($xpath, '//div[@id="list-content"]', 'content');
        assert_true($content->hasAttribute('hidden'), 'The list content must start hidden.');
        $cards = wolist_one($xpath, './/ul[@id="list-cards"]', 'cards', $content);
        assert_true(in_array('hm-wo-cards', wolist_classes($cards), true), 'cards lack hm-wo-cards.');
        assert_same(0, $cards->childNodes->length, 'The card list must be empty in the HTML.');
        $table = wolist_one($xpath, './/div[contains(concat(" ", normalize-space(@class), " "), " hm-wo-table-wrap ")]/table[contains(concat(" ", normalize-space(@class), " "), " hm-wo-table ")]', 'table', $content);
        $headings = [];
        foreach ($xpath->query('.//thead/tr/th', $table) as $th) {
            assert_same('col', $th->getAttribute('scope'), 'th scope:');
            $headings[] = wolist_text($th);
        }
        assert_same(['Parte', 'Fecha', 'Prioridad', 'Ubicación', 'Tipo', 'Técnico', 'Estado', 'Acciones'], $headings, 'table headings:');
        $tbody = wolist_one($xpath, './/tbody[@id="list-rows"]', 'tbody', $table);
        assert_same(0, $tbody->childNodes->length, 'The table body must be empty in the HTML.');
    },

    '(c) Nuevo parte buttons and the FAB are inert buttons; the FAB equals the dashboard FAB and ends main; no links in main' => function (): void {
        $html = wolist_source(APP_ROOT . '/public/work-orders.html');
        $dom = wolist_dom($html);
        $xpath = new DOMXPath($dom);
        $main = wolist_one($xpath, '//main[@id="hm-content"]', 'main');

        $manual = $xpath->query('//main//*[@data-action="new-manual"]');
        assert_same(2, $manual->length, 'new-manual buttons:');
        foreach ($manual as $button) {
            assert_same('button', $button->tagName, 'new-manual element:');
            assert_same('button', $button->getAttribute('type'), 'new-manual type:');
        }
        $fab = wolist_one($xpath, '//button[@id="hm-fab-ai"]', 'FAB');
        foreach ([...$manual, $fab] as $button) {
            assert_true(!$button->hasAttribute('href') && !$button->hasAttribute('disabled') && !$button->hasAttribute('onclick'), 'An inert button has href, disabled or onclick.');
        }
        assert_same('button', $fab->getAttribute('type'), 'FAB type:');
        assert_true($fab->parentNode->isSameNode($main), 'The FAB must be a direct child of main.');
        assert_true(wolist_last_element($main)->isSameNode($fab), 'The FAB must be the last element of main.');
        assert_same(0, $xpath->query('//main//a')->length, 'No links inside main.');

        $dashboardDom = wolist_dom(wolist_source(APP_ROOT . '/public/index.html'));
        $dashboardFab = wolist_one(new DOMXPath($dashboardDom), '//button[@id="hm-fab-ai"]', 'dashboard FAB');
        assert_same(wolist_markup($dashboardDom, $dashboardFab), wolist_markup($dom, $fab), 'FAB markup vs the dashboard FAB:');
    },

    '(d) work-orders.html has no placeholder, edit button, search, filter, sort, pagination or form controls; the row buttons are built by JS' => function (): void {
        $html = wolist_source(APP_ROOT . '/public/work-orders.html');
        // ui-work-order-detail: Ver and Histórico are built by work-orders.js, so neither word may be in the HTML.
        assert_true(!str_contains($html, 'data-action="view-history"') && !str_contains($html, 'data-action="view-work-order"'), 'The row buttons must be built by work-orders.js, not written in the HTML.');
        foreach (['próximamente', 'Histórico', 'Editar', 'Buscar', 'Filtr', 'Ordenar', 'Filas por página', '<input', '<select', '<form', 'Grand Hotel'] as $forbidden) {
            assert_true(stripos($html, $forbidden) === false, "work-orders.html contains '{$forbidden}'.");
        }
    },

    '(e) <head> scripts in order: auth.js guard (no defer), shell.js, work-order-form.js, status-history.js, work-order-detail.js, work-orders.js, ai-prefill.js (all defer); other pages do not load it' => function (): void {
        $xpath = new DOMXPath(wolist_dom(wolist_source(APP_ROOT . '/public/work-orders.html')));
        $scripts = $xpath->query('//head/script');
        $srcs = [];
        foreach ($scripts as $script) {
            $srcs[] = $script->getAttribute('src');
        }
        assert_same(['assets/js/auth.js', 'assets/js/shell.js', 'assets/js/work-order-form.js', 'assets/js/status-history.js', 'assets/js/work-order-detail.js', 'assets/js/work-orders.js', 'assets/js/ai-prefill.js'], $srcs, 'head scripts:');
        assert_true($scripts->item(0)->hasAttribute('data-require-session'), 'auth.js lacks data-require-session.');
        assert_true(!$scripts->item(0)->hasAttribute('defer') && !$scripts->item(0)->hasAttribute('async'), 'auth.js must not be deferred.');
        for ($i = 1; $i <= 6; $i++) {
            assert_true($scripts->item($i)->hasAttribute('defer'), 'shell.js, work-order-form.js, status-history.js, work-order-detail.js, work-orders.js and ai-prefill.js must be deferred.');
        }
        assert_same(0, $xpath->query('//body//script')->length, 'No scripts in <body>:');
        foreach (['index.html', 'login.html'] as $other) {
            assert_true(!str_contains(wolist_source(APP_ROOT . '/public/' . $other), 'work-orders.js'), "{$other} must not load work-orders.js.");
        }
    },

    '(f) work-orders.js source: HM.api.post, branches on codes, textContent only, local time, no status/message use, no sorting, no names' => function (): void {
        $js = wolist_source(APP_ROOT . '/public/assets/js/work-orders.js');
        foreach (['get-work-orders', 'HM.api.post', "'UNAUTHENTICATED'", 'document.createElement', 'textContent', 'removeChild', 'getHours'] as $needle) {
            assert_contains($needle, $js);
        }
        foreach (['.status ===', '.status ==', '.status !==', 'error.message', 'fetch(', 'setTimeout', 'setInterval', 'Storage', 'XMLHttpRequest', '.sort(', '.reverse(', '.filter(', '.reduce(', "'/api", '"/api', 'http://', 'https://', 'innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'getUTC', 'Intl'] as $forbidden) {
            assert_true(!str_contains($js, $forbidden), "work-orders.js contains '{$forbidden}'.");
        }
        foreach (['Pendiente', 'Asignado', 'En resolución', 'Resuelto', 'Cancelado', 'Alta', 'Media', 'Baja'] as $name) {
            assert_true(!str_contains($js, $name), "work-orders.js hard-codes the name '{$name}'.");
        }
        // ui-create-work-order-manual: Reintentar plus one listener per "Nuevo parte" button ([data-action="new-manual"]);
        // ui-work-order-detail: one delegated click listener on #list-content for the row buttons.
        assert_same(3, substr_count($js, 'addEventListener'), 'Only Reintentar, the new-manual wiring and the delegated row-action listener may have a listener in work-orders.js.');
        assert_contains('[data-action="new-manual"]', $js);
        assert_contains("'view-work-order'", $js);
        assert_contains("'view-history'", $js);
        assert_contains('content.addEventListener', $js);
        // Change 2026-12-09: Ver opens the detail dialog (no page navigation); both row buttons get a tooltip.
        assert_contains('HM.workOrderDetail', $js);
        assert_true(!str_contains($js, 'location.assign') && !str_contains($js, 'work-order.html'), 'work-orders.js must not navigate for Ver.');
        // ui-edit-work-order added the third (Editar) builder, which sets its title too.
        assert_same(3, substr_count($js, "setAttribute('title'"), 'All three row button builders must set a title (tooltip).');
    },

    '(g) app.css has the list rules: cards, table, tags in all eight tones, row button, unassigned, 993px switch, padding' => function (): void {
        $css = wolist_source(APP_ROOT . '/public/assets/css/app.css');
        foreach (['.hm-wo-cards', '.hm-wo-card', '.hm-wo-table', '.hm-tag', '.hm-row-button', '.hm-unassigned', '.hm-list-toolbar', '.hm-count', '.hm-empty'] as $needle) {
            assert_contains($needle, $css);
        }
        assert_same(1, preg_match('/body\[data-page="work-orders"\]\s*\.hm-content\s*\{[^}]*padding-bottom:\s*96px/s', $css), 'Bottom padding for the FAB on the list page.');
        assert_same(1, preg_match('/\.hm-wo-table-wrap\s*\{[^}]*display:\s*none/s', $css), 'The table is hidden by default (cards below 993px).');
        $found = false;
        preg_match_all('/@media\s*\(min-width:\s*993px\)\s*\{(.*?)\n\}/s', $css, $blocks);
        foreach ($blocks[1] as $block) {
            if (preg_match('/\.hm-wo-table-wrap\s*\{[^}]*display:\s*block/s', $block) && preg_match('/\.hm-wo-cards\s*\{[^}]*display:\s*none/s', $block)) {
                $found = true;
            }
        }
        assert_true($found, 'No @media (min-width: 993px) block that shows the table and hides the cards.');
        $tones = [
            'PENDING' => ['#616161', '#ffffff'], 'ASSIGNED' => ['#1976D2', '#ffffff'], 'SOLVING' => ['#00796B', '#ffffff'],
            'SOLVED' => ['#2E7D32', '#ffffff'], 'CANCELLED' => ['#455A64', '#ffffff'], 'HIGH' => ['#C62828', '#ffffff'],
            'MEDIUM' => ['#FFC107', '#282A35'], 'LOW' => ['#ffffff', '#282A35'],
        ];
        foreach ($tones as $code => [$background, $text]) {
            $pattern = '/\.hm-tag\[data-code="' . $code . '"\]\s*\{[^}]*background-color:\s*' . preg_quote($background, '/') . '[^}]*color:\s*' . preg_quote($text, '/') . '/i';
            assert_same(1, preg_match($pattern, $css), "Tone of {$code}:");
        }
        assert_same(1, preg_match('/\.hm-unassigned\s*\{[^}]*color:\s*#C62828/i', $css), 'Unassigned uses the danger colour.');
    },
];
