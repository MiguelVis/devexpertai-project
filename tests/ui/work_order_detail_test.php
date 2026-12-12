<?php
// Connection-free static checks of the work order detail dialog and the status history component (feature
// ui-work-order-detail): public/work-order.html no longer exists and nothing references it, the list page's
// script order, the source rules of status-history.js and work-order-detail.js, and the detail / history
// section of app.css. The helpers are local (wodet_*) so the file also runs alone
// (`php tests/run.php work_order_detail`).

declare(strict_types=1);

function wodet_source(string $path): string
{
    return str_replace("\r\n", "\n", (string) file_get_contents($path));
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

return [
    '(a) public/work-order.html does not exist and nothing in public/ references it, ?id= or a page navigation for Ver' => function (): void {
        assert_true(!file_exists(APP_ROOT . '/public/work-order.html'), 'public/work-order.html must be deleted (the detail is a dialog).');
        $files = array_merge(glob(APP_ROOT . '/public/*.html') ?: [], glob(APP_ROOT . '/public/assets/js/*.js') ?: []);
        assert_true(count($files) >= 8, 'Expected the public pages and scripts to be scanned.');
        foreach ($files as $file) {
            $source = wodet_source($file);
            foreach (['work-order.html', '?id='] as $forbidden) {
                assert_true(!str_contains($source, $forbidden), basename($file) . " references '{$forbidden}'.");
            }
        }
    },

    '(b) work-orders.html head scripts in order: auth.js guard (no defer), shell, work-order-form, status-history, work-order-detail, work-orders, ai-prefill (all defer); no row-button markup' => function (): void {
        $html = wodet_source(APP_ROOT . '/public/work-orders.html');
        $xpath = new DOMXPath(wodet_dom($html));
        $scripts = $xpath->query('//head/script');
        $srcs = [];
        foreach ($scripts as $script) {
            $srcs[] = $script->getAttribute('src');
        }
        assert_same(
            ['assets/js/auth.js', 'assets/js/shell.js', 'assets/js/work-order-form.js', 'assets/js/status-history.js', 'assets/js/work-order-detail.js', 'assets/js/work-orders.js', 'assets/js/ai-prefill.js'],
            $srcs,
            'work-orders.html head scripts:'
        );
        assert_true($scripts->item(0)->hasAttribute('data-require-session'), 'auth.js lacks data-require-session.');
        assert_true(!$scripts->item(0)->hasAttribute('defer') && !$scripts->item(0)->hasAttribute('async'), 'auth.js must not be deferred.');
        for ($i = 1; $i < count($srcs); $i++) {
            assert_true($scripts->item($i)->hasAttribute('defer') && !$scripts->item($i)->hasAttribute('async'), 'Script ' . $srcs[$i] . ' must be deferred.');
        }
        assert_same(0, $xpath->query('//body//script')->length, 'No scripts in <body>:');
        assert_same(1, substr_count($html, 'status-history.js'), 'work-orders.html loads status-history.js once:');
        assert_same(1, substr_count($html, 'work-order-detail.js'), 'work-orders.html loads work-order-detail.js once:');
        // The buttons are built by JS; none of their markup or text is in the page.
        foreach (['view-work-order', 'view-history', 'Histórico', 'hm-sh-', 'hm-wod-'] as $forbidden) {
            assert_true(!str_contains($html, $forbidden), "work-orders.html contains '{$forbidden}'.");
        }
        foreach (['index.html', 'login.html'] as $other) {
            $source = wodet_source(APP_ROOT . '/public/' . $other);
            assert_true(!str_contains($source, 'work-order-detail.js'), "{$other} must not load work-order-detail.js.");
            assert_true(!str_contains($source, 'status-history.js'), "{$other} must not load status-history.js.");
        }
    },

    '(c) status-history.js and work-order-detail.js sources: HM.api.post, branches on codes, textContent only, shared dialog slot, no storage, no navigation, no sorting outside the one reverse, no names' => function (): void {
        $files = [
            'status-history.js' => wodet_source(APP_ROOT . '/public/assets/js/status-history.js'),
            'work-order-detail.js' => wodet_source(APP_ROOT . '/public/assets/js/work-order-detail.js'),
        ];
        // The detail dialog builds its nodes with HM.statusHistory.dom (el / icon / clear / focusNode), so
        // createElement and textContent live in status-history.js only.
        foreach (['HM.api.post', 'get-work-order', "'UNAUTHENTICATED'", "'WORK_ORDER_NOT_FOUND'", 'role', 'aria-modal', 'claimDialog'] as $needle) {
            foreach ($files as $name => $js) {
                assert_contains($needle, $js, "{$name}:");
            }
        }
        foreach (['textContent', 'doc.createElement', 'dom: {'] as $needle) {
            assert_contains($needle, $files['status-history.js']);
        }
        assert_contains('HM.statusHistory.dom', $files['work-order-detail.js']);
        assert_contains('HM.workOrders.formatDate', $files['work-order-detail.js']);
        foreach ($files as $name => $js) {
            foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'error.message', '.status ===', '.status ==', '.status !==', 'Storage', 'fetch(', 'XMLHttpRequest', 'http://', 'https://', "'/api", '"/api', 'getUTC', 'Intl', 'console.', 'setInterval', '.sort(', '.filter(', '.reduce(', 'history.pushState', 'location.assign', 'location.href', 'location.search', 'parseId', 'work-order.html'] as $forbidden) {
                assert_true(!str_contains($js, $forbidden), "{$name} contains '{$forbidden}'.");
            }
            assert_same(0, preg_match('/\blocation\./', $js), "{$name} touches location.");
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
        // Neither file parses a date itself: it comes from work-orders.js.
        foreach (['new Date', 'getHours', 'getDate', 'toISOString'] as $dateWork) {
            foreach ($files as $name => $js) {
                assert_true(!str_contains($js, $dateWork), "{$name} parses or formats a date itself ('{$dateWork}').");
            }
        }
        // Both dialogs have the same five listeners: close, footer close, Reintentar, Escape, overlay.
        assert_same(5, substr_count($files['status-history.js'], 'addEventListener'), 'status-history.js listeners:');
        assert_same(5, substr_count($files['work-order-detail.js'], 'addEventListener'), 'work-order-detail.js listeners:');
        // Each dialog claims the shared slot once and releases it on close.
        assert_same(1, substr_count($files['work-order-detail.js'], 'claimDialog()'), 'work-order-detail.js claims the slot once:');
        assert_same(1, substr_count($files['work-order-detail.js'], "release();\n      if (trigger"), 'work-order-detail.js releases the slot in close():');
        assert_same(1, substr_count($files['status-history.js'], 'const release = claimDialog();'), 'status-history.js claims the slot once (in open):');
        assert_contains('claimDialog: claimDialog', $files['status-history.js']);
        assert_same(1, substr_count($files['status-history.js'], "release();\n      if (trigger"), 'status-history.js releases the slot in close():');
        foreach (['hm-fab-ai', 'new-ai', 'workOrderForm', 'update-work-order', 'create-work-order'] as $forbidden) {
            foreach ($files as $name => $js) {
                assert_true(!str_contains($js, $forbidden), "{$name} contains '{$forbidden}'.");
            }
        }
        // The two dialogs must not share element ids.
        assert_contains("'hm-sh-title'", $files['status-history.js']);
        assert_contains("'hm-wod-title'", $files['work-order-detail.js']);
    },

    '(d) app.css has the detail dialog and history rules: .hm-wod-dialog, fields, pre-wrap description, status-coloured cards, 993px table switch, two-button row actions; .hm-back is gone' => function (): void {
        $css = wodet_source(APP_ROOT . '/public/assets/css/app.css');
        foreach (['.hm-wod-dialog', '.hm-wod-body', '.hm-detail-fields', '.hm-detail-field', '.hm-detail-description', '.hm-sh-cards', '.hm-sh-card', '.hm-sh-table-wrap', '.hm-sh-table', '.hm-sh-empty', '.hm-sh-dialog'] as $needle) {
            assert_contains($needle, $css);
        }
        assert_true(!str_contains($css, '.hm-back'), 'The page-only back link rules (.hm-back) must be gone.');
        assert_true(!str_contains($css, '#detail-'), 'No page-only #detail-* selectors.');
        assert_same(1, preg_match('/\.hm-wod-dialog\s*\{[^}]*max-width:\s*720px/s', $css), 'The detail dialog is at most 720px wide.');
        assert_same(1, preg_match('/\.hm-detail-description\s*\{[^}]*white-space:\s*pre-wrap/s', $css), 'The description keeps its line breaks (pre-wrap).');
        assert_same(1, preg_match('/\.hm-detail-description\s*\{[^}]*overflow-wrap:\s*anywhere/s', $css), 'Long words in the description wrap.');
        assert_same(1, preg_match('/\.hm-sh-table-wrap\s*\{[^}]*display:\s*none/s', $css), 'The history table is hidden by default (cards below 993px).');
        $found = false;
        $twoColumns = false;
        preg_match_all('/@media\s*\(min-width:\s*993px\)\s*\{(.*?)\n\}/s', $css, $blocks);
        foreach ($blocks[1] as $block) {
            if (preg_match('/\.hm-sh-table-wrap\s*\{[^}]*display:\s*block/s', $block) && preg_match('/\.hm-sh-cards\s*\{[^}]*display:\s*none/s', $block)) {
                $found = true;
            }
            if (preg_match('/\.hm-detail-fields\s*\{[^}]*repeat\(2/s', $block)) {
                $twoColumns = true;
            }
        }
        assert_true($found, 'No @media (min-width: 993px) block that shows the history table and hides the cards.');
        assert_true($twoColumns, 'No @media (min-width: 993px) block with two detail columns.');
        $tones = ['PENDING' => '#616161', 'ASSIGNED' => '#1976D2', 'SOLVING' => '#00796B', 'SOLVED' => '#2E7D32', 'CANCELLED' => '#455A64'];
        foreach ($tones as $code => $colour) {
            $pattern = '/\.hm-sh-card\[data-code="' . $code . '"\]\s*\{[^}]*border-left-color:\s*' . preg_quote($colour, '/') . '/i';
            assert_same(1, preg_match($pattern, $css), "History card border of {$code}:");
            // The same hex as the status tag.
            assert_same(1, preg_match('/\.hm-tag\[data-code="' . $code . '"\]\s*\{[^}]*background-color:\s*' . preg_quote($colour, '/') . '/i', $css), "Tag tone of {$code}:");
        }
        assert_same(1, preg_match('/\.hm-sh-card\s*\{[^}]*border-left:\s*4px solid/s', $css), 'The history card has a 4px left border.');
        assert_same(1, preg_match('/\.hm-wo-card-foot\s*\{[^}]*gap:\s*8px/s', $css), 'Two row buttons in the card foot need a gap.');
    },

    '(e) the list builds both row buttons with a tooltip, opens the dialogs through HM.workOrderDetail / HM.statusHistory and never navigates' => function (): void {
        $js = wodet_source(APP_ROOT . '/public/assets/js/work-orders.js');
        foreach (["'view-work-order'", "'view-history'", "'Histórico del parte #'", "'history'", 'HM.statusHistory.open', 'HM.workOrderDetail.open', 'closest('] as $needle) {
            assert_contains($needle, $js);
        }
        foreach (['location.assign', 'location.href', 'work-order.html', 'HM.appUrl'] as $forbidden) {
            assert_true(!str_contains($js, $forbidden), "work-orders.js contains '{$forbidden}'.");
        }
        // Tooltips: each builder sets a title next to its aria-label (the test fails if either is missing).
        // ui-edit-work-order added the third (Editar) builder, which sets its title too.
        assert_same(3, substr_count($js, "setAttribute('title'"), "title attributes in work-orders.js:");
        assert_same(1, preg_match("/'aria-label', 'Ver parte #' \+ r\.id\);\s*button\.setAttribute\('title', 'Ver parte #' \+ r\.id\);/", $js), 'The Ver button title equals its aria-label.');
        assert_same(1, preg_match("/'aria-label', 'Histórico del parte #' \+ r\.id\);\s*button\.setAttribute\('title', 'Histórico del parte #' \+ r\.id\);/", $js), 'The Histórico button title equals its aria-label.');
    },
];
