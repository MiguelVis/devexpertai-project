<?php
// Connection-free static checks of the work order detail page and the status history component (feature
// ui-work-order-detail): public/work-order.html markup outside the shell block, the head scripts, the source
// rules of status-history.js and work-order-detail.js, the detail / history section of app.css and the
// list page's script order. The helpers are local (wodet_*) so the file also runs alone
// (`php tests/run.php work_order_detail`).

declare(strict_types=1);

function wodet_source(string $path): string
{
    return str_replace("\r\n", "\n", (string) file_get_contents($path));
}

/** The text between the shell markers of a page (markers excluded); exactly one pair is required. */
function wodet_shell_block(string $path): string
{
    $html = wodet_source($path);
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

function wodet_dom(string $html): DOMDocument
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

function wodet_text(DOMNode $node): string
{
    return trim((string) preg_replace('/\s+/u', ' ', $node->textContent));
}

/** @return list<string> */
function wodet_classes(DOMElement $el): array
{
    return preg_split('/\s+/', trim($el->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
}

function wodet_one(DOMXPath $xpath, string $query, string $where, ?DOMNode $context = null): DOMElement
{
    $nodes = $context === null ? $xpath->query($query) : $xpath->query($query, $context);
    assert_same(1, $nodes->length, "{$where} ({$query}):");
    $node = $nodes->item(0);
    assert_true($node instanceof DOMElement, "{$where} is not an element.");
    return $node;
}

return [
    '(a) the shell block of work-order.html equals index.html; data-page work-orders; one h1 directly in main' => function (): void {
        assert_same(
            wodet_shell_block(APP_ROOT . '/public/index.html'),
            wodet_shell_block(APP_ROOT . '/public/work-order.html'),
            'work-order.html shell block vs index.html:'
        );
        $xpath = new DOMXPath(wodet_dom(wodet_source(APP_ROOT . '/public/work-order.html')));
        assert_same('work-orders', wodet_one($xpath, '//body', 'body')->getAttribute('data-page'), 'data-page:');
        assert_same('hotel-maintenance', wodet_one($xpath, '//body', 'body')->getAttribute('data-app'), 'data-app:');
        assert_same(1, $xpath->query('//h1')->length, 'h1 count:');
        $h1 = wodet_one($xpath, '//main[@id="hm-content"]/h1', 'h1 directly in main');
        assert_same('Detalle del parte', wodet_text($h1), 'h1 text:');
    },

    '(b) ids and structure: back link, loading, error with retry, not found, content with the fields in 5b order and the history' => function (): void {
        $xpath = new DOMXPath(wodet_dom(wodet_source(APP_ROOT . '/public/work-order.html')));
        $main = wodet_one($xpath, '//main[@id="hm-content"]', 'main');

        // Only one link in main: the back link, relative.
        $links = $xpath->query('//main//a');
        assert_same(1, $links->length, 'links in main:');
        /** @var DOMElement $back */
        $back = $links->item(0);
        assert_same('work-orders.html', $back->getAttribute('href'), 'back link href:');
        assert_true(in_array('hm-back', wodet_classes($back), true), 'The back link lacks hm-back.');
        assert_same('arrow_back Volver a la lista', wodet_text($back), 'back link text:');
        assert_true($back->parentNode->isSameNode($main), 'The back link must be a child of main.');

        $loading = wodet_one($xpath, '//div[@id="detail-loading"]', 'loading');
        assert_same('status', $loading->getAttribute('role'), 'loading role:');
        assert_true(!$loading->hasAttribute('hidden'), 'The loading state must be visible by default.');
        assert_same('Cargando…', wodet_text($loading), 'loading text:');
        wodet_one($xpath, './/span[@aria-hidden="true"][contains(concat(" ", normalize-space(@class), " "), " hm-spinner ")]', 'spinner', $loading);

        $error = wodet_one($xpath, '//div[@id="detail-error"]', 'error panel');
        assert_same('alert', $error->getAttribute('role'), 'error role:');
        assert_true($error->hasAttribute('hidden'), 'The error panel must start hidden.');
        foreach (['w3-panel', 'hm-panel', 'hm-panel-danger'] as $class) {
            assert_true(in_array($class, wodet_classes($error), true), "error panel lacks {$class}.");
        }
        assert_same('error No se pudieron cargar los datos. Reintentar', wodet_text($error), 'error panel text:');
        $retry = wodet_one($xpath, './/button[@id="detail-retry"]', 'retry', $error);
        assert_same('button', $retry->getAttribute('type'), 'retry type:');

        $notFound = wodet_one($xpath, '//div[@id="detail-notfound"]', 'not found panel');
        assert_same('alert', $notFound->getAttribute('role'), 'not found role:');
        assert_true($notFound->hasAttribute('hidden'), 'The not found panel must start hidden.');
        assert_same('error No se encontró el parte de trabajo.', wodet_text($notFound), 'not found text:');
        assert_same(0, $xpath->query('.//button', $notFound)->length, 'The not found panel has no button.');

        $content = wodet_one($xpath, '//div[@id="detail-content"]', 'content');
        assert_true($content->hasAttribute('hidden'), 'The detail content must start hidden.');
        foreach (['detail-id', 'detail-date', 'detail-status'] as $id) {
            wodet_one($xpath, './/*[@id="' . $id . '"]', $id, $content);
        }
        $labels = [];
        $ids = [];
        foreach ($xpath->query('.//dl[contains(concat(" ", normalize-space(@class), " "), " hm-detail-fields ")]/div/dt', $content) as $dt) {
            $labels[] = wodet_text($dt);
            $ids[] = $xpath->query('following-sibling::dd[1]', $dt)->item(0)->getAttribute('id');
        }
        assert_same(['Tipología 1', 'Tipología 2', 'Tipología 3', 'Ubicación', 'Prioridad', 'Técnico', 'Creado por', 'Descripción'], $labels, 'field labels in order:');
        assert_same(['detail-level1', 'detail-level2', 'detail-level3', 'detail-location', 'detail-priority', 'detail-assignee', 'detail-creator', 'detail-description'], $ids, 'field ids in order:');
        $description = wodet_one($xpath, './/dd[@id="detail-description"]', 'description', $content);
        assert_true(in_array('hm-detail-description', wodet_classes($description), true), 'The description lacks hm-detail-description.');
        foreach ($xpath->query('.//dd', $content) as $dd) {
            assert_same('', $dd->textContent, 'A value cell must be empty in the HTML (filled by the script).');
        }

        $history = wodet_one($xpath, './/section', 'history section', $content);
        assert_same('Histórico de cambios', wodet_text(wodet_one($xpath, './/h2', 'history title', $history)), 'history title:');
        $target = wodet_one($xpath, './/div[@id="detail-history"]', 'history container', $history);
        assert_same(0, $target->childNodes->length, 'The history container must be empty in the HTML.');

        // States, in order, right after the back link.
        $order = [];
        foreach ($main->childNodes as $child) {
            if ($child instanceof DOMElement && $child->hasAttribute('id')) {
                $order[] = $child->getAttribute('id');
            }
        }
        assert_same(['detail-loading', 'detail-error', 'detail-notfound', 'detail-content'], $order, 'ids directly in main:');
    },

    '(c) no form controls, no Editar, no FAB, no AI or Nuevo parte buttons, nothing other than the back link is a link' => function (): void {
        $html = wodet_source(APP_ROOT . '/public/work-order.html');
        foreach (['<input', '<select', '<form', '<textarea', 'Editar', 'hm-fab', 'new-ai', 'new-manual', 'Nuevo parte', 'próximamente', 'onclick'] as $forbidden) {
            assert_true(stripos($html, $forbidden) === false, "work-order.html contains '{$forbidden}'.");
        }
        $xpath = new DOMXPath(wodet_dom($html));
        assert_same(0, $xpath->query('//main//button[not(@id="detail-retry")]')->length, 'The only button in main is Reintentar.');
        assert_same(0, $xpath->query('//main//*[@href][not(self::a)]')->length, 'href on a non-link.');
    },

    '(d) <head> scripts in order: auth.js guard (no defer), shell.js, work-orders.js, status-history.js, work-order-detail.js (all defer); none in <body>' => function (): void {
        $xpath = new DOMXPath(wodet_dom(wodet_source(APP_ROOT . '/public/work-order.html')));
        $scripts = $xpath->query('//head/script');
        $srcs = [];
        foreach ($scripts as $script) {
            $srcs[] = $script->getAttribute('src');
        }
        assert_same(['assets/js/auth.js', 'assets/js/shell.js', 'assets/js/work-orders.js', 'assets/js/status-history.js', 'assets/js/work-order-detail.js'], $srcs, 'head scripts:');
        assert_true($scripts->item(0)->hasAttribute('data-require-session'), 'auth.js lacks data-require-session.');
        assert_true(!$scripts->item(0)->hasAttribute('defer') && !$scripts->item(0)->hasAttribute('async'), 'auth.js must not be deferred.');
        for ($i = 1; $i <= 4; $i++) {
            assert_true($scripts->item($i)->hasAttribute('defer') && !$scripts->item($i)->hasAttribute('async'), 'Script ' . $srcs[$i] . ' must be deferred.');
        }
        assert_same(0, $xpath->query('//body//script')->length, 'No scripts in <body>:');
        foreach (['index.html', 'login.html'] as $other) {
            $source = wodet_source(APP_ROOT . '/public/' . $other);
            assert_true(!str_contains($source, 'work-order-detail.js'), "{$other} must not load work-order-detail.js.");
            assert_true(!str_contains($source, 'status-history.js'), "{$other} must not load status-history.js.");
        }
    },

    '(e) status-history.js and work-order-detail.js sources: HM.api.post, branches on codes, textContent only, no storage, no sorting outside the one reverse, no names' => function (): void {
        $files = [
            'status-history.js' => wodet_source(APP_ROOT . '/public/assets/js/status-history.js'),
            'work-order-detail.js' => wodet_source(APP_ROOT . '/public/assets/js/work-order-detail.js'),
        ];
        foreach ($files as $name => $js) {
            $create = $name === 'status-history.js' ? 'doc.createElement' : 'document.createElement';
            foreach (['HM.api.post', 'get-work-order', "'UNAUTHENTICATED'", "'WORK_ORDER_NOT_FOUND'", 'textContent', $create, 'HM.workOrders.formatDate'] as $needle) {
                assert_contains($needle, $js);
            }
            foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'error.message', '.status ===', '.status ==', '.status !==', 'Storage', 'fetch(', 'XMLHttpRequest', 'http://', 'https://', "'/api", '"/api', 'getUTC', 'Intl', 'console.', 'setInterval', '.sort(', '.filter(', '.reduce('] as $forbidden) {
                assert_true(!str_contains($js, $forbidden), "{$name} contains '{$forbidden}'.");
            }
            assert_same(0, preg_match('/cookie/i', $js), "{$name} mentions a cookie.");
            foreach (['Pendiente', 'Asignado', 'En resolución', 'Resuelto', 'Cancelado', 'Alta', 'Media', 'Baja'] as $word) {
                assert_true(!str_contains($js, $word), "{$name} hard-codes the name '{$word}'.");
            }
            // Only the get-work-order endpoint is called.
            assert_same(1, preg_match_all("/HM\.api\.post\('([a-z-]+)'/", $js, $m), "{$name}: HM.api.post calls:");
            assert_same(['get-work-order'], $m[1], "{$name} endpoints:");
        }
        // The one reversed copy lives in the shared component only.
        assert_same(1, substr_count($files['status-history.js'], '.reverse('), 'status-history.js reverses once.');
        assert_true(!str_contains($files['work-order-detail.js'], '.reverse('), 'work-order-detail.js must not reverse.');
        assert_contains('slice().reverse()', $files['status-history.js']);
        // Neither the detail nor the history parses a date itself: it comes from work-orders.js.
        foreach (['new Date', 'getHours', 'getDate', 'toISOString'] as $dateWork) {
            foreach ($files as $name => $js) {
                assert_true(!str_contains($js, $dateWork), "{$name} parses or formats a date itself ('{$dateWork}').");
            }
        }
        // Listeners: the history dialog has its own buttons; the detail page only Reintentar.
        assert_same(1, substr_count($files['work-order-detail.js'], 'addEventListener'), 'work-order-detail.js listeners (Reintentar):');
        foreach (['hm-fab-ai', 'new-ai', 'workOrderForm', 'update-work-order', 'create-work-order'] as $forbidden) {
            foreach ($files as $name => $js) {
                assert_true(!str_contains($js, $forbidden), "{$name} contains '{$forbidden}'.");
            }
        }
    },

    '(f) app.css has the detail and history rules: back link, fields, pre-wrap description, status-coloured cards, 993px table switch, two-button row actions' => function (): void {
        $css = wodet_source(APP_ROOT . '/public/assets/css/app.css');
        foreach (['.hm-back', '.hm-detail', '.hm-detail-fields', '.hm-detail-description', '.hm-sh-cards', '.hm-sh-card', '.hm-sh-table-wrap', '.hm-sh-table', '.hm-sh-empty', '.hm-sh-dialog'] as $needle) {
            assert_contains($needle, $css);
        }
        assert_same(1, preg_match('/\.hm-detail-description\s*\{[^}]*white-space:\s*pre-wrap/s', $css), 'The description keeps its line breaks (pre-wrap).');
        assert_same(1, preg_match('/\.hm-detail-description\s*\{[^}]*overflow-wrap:\s*anywhere/s', $css), 'Long words in the description wrap.');
        assert_same(1, preg_match('/\.hm-sh-table-wrap\s*\{[^}]*display:\s*none/s', $css), 'The history table is hidden by default (cards below 993px).');
        $found = false;
        preg_match_all('/@media\s*\(min-width:\s*993px\)\s*\{(.*?)\n\}/s', $css, $blocks);
        foreach ($blocks[1] as $block) {
            if (preg_match('/\.hm-sh-table-wrap\s*\{[^}]*display:\s*block/s', $block) && preg_match('/\.hm-sh-cards\s*\{[^}]*display:\s*none/s', $block)) {
                $found = true;
            }
        }
        assert_true($found, 'No @media (min-width: 993px) block that shows the history table and hides the cards.');
        $tones = ['PENDING' => '#616161', 'ASSIGNED' => '#1976D2', 'SOLVING' => '#00796B', 'SOLVED' => '#2E7D32', 'CANCELLED' => '#455A64'];
        foreach ($tones as $code => $colour) {
            $pattern = '/\.hm-sh-card\[data-code="' . $code . '"\]\s*\{[^}]*border-left-color:\s*' . preg_quote($colour, '/') . '/i';
            assert_same(1, preg_match($pattern, $css), "History card border of {$code}:");
            // The same hex as the status tag.
            assert_same(1, preg_match('/\.hm-tag\[data-code="' . $code . '"\]\s*\{[^}]*background-color:\s*' . preg_quote($colour, '/') . '/i', $css), "Tag tone of {$code}:");
        }
        assert_same(1, preg_match('/\.hm-sh-card\s*\{[^}]*border-left:\s*4px solid/s', $css), 'The history card has a 4px left border.');
        assert_same(1, preg_match('/\.hm-wo-card-foot\s*\{[^}]*gap:\s*8px/s', $css), 'Two row buttons in the card foot need a gap.');
        assert_same(1, preg_match('/\.hm-back:focus-visible\s*\{/', $css), 'The back link needs a visible focus.');
    },

    '(g) work-orders.html loads status-history.js before work-orders.js and writes no history markup; the list builds the Histórico button' => function (): void {
        $html = wodet_source(APP_ROOT . '/public/work-orders.html');
        $history = strpos($html, '<script src="assets/js/status-history.js" defer></script>');
        $list = strpos($html, '<script src="assets/js/work-orders.js" defer></script>');
        assert_true($history !== false && $list !== false && $history < $list, 'status-history.js must be loaded before work-orders.js.');
        assert_same(1, substr_count($html, 'status-history.js'), 'work-orders.html loads status-history.js once:');
        foreach (['view-history', 'Histórico', 'hm-sh-'] as $forbidden) {
            assert_true(!str_contains($html, $forbidden), "work-orders.html contains '{$forbidden}'.");
        }
        $js = wodet_source(APP_ROOT . '/public/assets/js/work-orders.js');
        foreach (["'view-history'", "'Histórico del parte #'", "'history'", 'HM.statusHistory.open', 'work-order.html?id=', 'HM.appUrl', 'closest('] as $needle) {
            assert_contains($needle, $js);
        }
        assert_true(!str_contains($js, 'location.href'), 'work-orders.js must navigate with location.assign.');
    },
];
