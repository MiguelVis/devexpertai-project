<?php
// Connection-free static checks of the AI Prefill dialog (feature ui-ai-prefill): the ai-prefill.js source
// rules, the head scripts of index.html and work-orders.html, the unchanged FAB markup, the reloadAfterSave
// exposure in work-orders.js and the AI Prefill section of app.css. The helpers are local (aip_*) so the file
// also runs alone (`php tests/run.php ai_prefill`). The behaviour is covered by ai_prefill_harness.js.

declare(strict_types=1);

function aip_source(string $path): string
{
    return str_replace("\r\n", "\n", (string) file_get_contents($path));
}

function aip_js(): string
{
    $path = APP_ROOT . '/public/assets/js/ai-prefill.js';
    assert_true(is_file($path), 'public/assets/js/ai-prefill.js is missing.');
    return aip_source($path);
}

/** @return list<string> the src of every <head> script of a page */
function aip_head_scripts(string $page): array
{
    $dom = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML(aip_source(APP_ROOT . '/public/' . $page), LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $srcs = [];
    foreach ((new DOMXPath($dom))->query('//head/script') as $script) {
        /** @var DOMElement $script */
        $srcs[] = $script->getAttribute('src');
    }
    return $srcs;
}

return [
    '(a) ai-prefill.js source: HM.api.post, the inference endpoint, textContent, UNAUTHENTICATED, markDirty, the FAB selector' => function (): void {
        $js = aip_js();
        foreach (['HM.api.post', "'get-work-order-inference'", 'textContent', 'createElement', "'UNAUTHENTICATED'", 'markDirty', '[data-action="new-ai"]', 'HM.workOrderForm.open', 'reloadAfterSave', 'HM.dashboard'] as $needle) {
            assert_contains($needle, $js);
        }
        assert_same(1, substr_count($js, "call('get-work-order-inference'"), 'the inference endpoint is called once:');
    },

    '(b) ai-prefill.js forbids innerHTML, server text, status branching, storage, console, cookies, absolute URLs and forbidden body keys' => function (): void {
        $js = aip_js();
        foreach ([
            'innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'error.message', '.status ===', '.status !==', '.status ==',
            'fetch(', 'Storage', 'XMLHttpRequest', 'console', 'cookie', "'/api", '"/api', '`/api', 'http://', 'https://',
            'status_id', 'creator', 'priority_id', 'eval(',
        ] as $forbidden) {
            assert_true(stripos($js, $forbidden) === false, "ai-prefill.js contains '{$forbidden}'.");
        }
        // The only user id the script may name is the assignee the form understands.
        assert_same(0, preg_match('/(?<!assignee_)user_id/', $js), 'ai-prefill.js names a user id other than assignee_user_id.');
        assert_true(!str_contains($js, 'document.getElementById'), 'ai-prefill.js reads the page by id.');
    },

    '(c) head scripts: ai-prefill.js is the last script of index.html and work-orders.html, loaded once and deferred; login.html does not load it' => function (): void {
        $expected = [
            'index.html' => ['assets/js/auth.js', 'assets/js/shell.js', 'assets/js/dashboard.js', 'assets/js/work-order-form.js', 'assets/js/ai-prefill.js'],
            'work-orders.html' => ['assets/js/auth.js', 'assets/js/shell.js', 'assets/js/work-order-form.js', 'assets/js/status-history.js', 'assets/js/work-order-detail.js', 'assets/js/work-orders.js', 'assets/js/ai-prefill.js'],
        ];
        foreach ($expected as $page => $srcs) {
            assert_same($srcs, aip_head_scripts($page), "{$page} head scripts:");
            $html = aip_source(APP_ROOT . '/public/' . $page);
            assert_same(1, substr_count($html, 'ai-prefill.js'), "{$page} loads ai-prefill.js once:");
            assert_same(1, substr_count($html, '<script src="assets/js/ai-prefill.js" defer></script>'), "{$page} loads ai-prefill.js deferred:");
            assert_same(1, substr_count($html, 'work-order-form.js'), "{$page} loads work-order-form.js once:");
            foreach (['<input', '<textarea', '<form', '<select'] as $forbidden) {
                assert_true(stripos($html, $forbidden) === false, "{$page} contains '{$forbidden}': the dialog is built by the script.");
            }
        }
        assert_true(!str_contains(aip_source(APP_ROOT . '/public/login.html'), 'ai-prefill.js'), 'login.html must not load ai-prefill.js.');
    },

    '(d) the FAB markup is unchanged on both pages: a button with data-action="new-ai", no href, disabled or onclick' => function (): void {
        foreach (['index.html', 'work-orders.html'] as $page) {
            $dom = new DOMDocument();
            $previous = libxml_use_internal_errors(true);
            $dom->loadHTML(aip_source(APP_ROOT . '/public/' . $page), LIBXML_NONET);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            $fabs = (new DOMXPath($dom))->query('//button[@id="hm-fab-ai"]');
            assert_same(1, $fabs->length, "{$page}: one FAB:");
            /** @var DOMElement $fab */
            $fab = $fabs->item(0);
            assert_same('button', $fab->getAttribute('type'), "{$page}: FAB type:");
            assert_same('new-ai', $fab->getAttribute('data-action'), "{$page}: FAB data-action:");
            assert_true(!$fab->hasAttribute('href') && !$fab->hasAttribute('disabled') && !$fab->hasAttribute('onclick'), "{$page}: the FAB takes no href, disabled or onclick.");
            assert_same(1, (new DOMXPath($dom))->query('//*[@data-action="new-ai"]')->length, "{$page}: one new-ai element:");
        }
    },

    '(e) work-orders.js exposes reloadAfterSave without a new listener and still never mentions the FAB' => function (): void {
        $js = aip_source(APP_ROOT . '/public/assets/js/work-orders.js');
        assert_contains('HM.workOrders.reloadAfterSave = reloadAfterSave;', $js);
        assert_same(3, substr_count($js, 'addEventListener'), 'work-orders.js listeners (Reintentar, new-manual and the delegated row actions):');
        foreach (['hm-fab-ai', 'new-ai'] as $forbidden) {
            assert_true(!str_contains($js, $forbidden), "work-orders.js contains '{$forbidden}'.");
        }
        $dashboard = aip_source(APP_ROOT . '/public/assets/js/dashboard.js');
        assert_contains('HM.dashboard.load = load;', $dashboard);
        assert_true(!str_contains($dashboard, 'new-ai'), 'dashboard.js must not wire the FAB.');
    },

    '(f) app.css has the AI Prefill classes, a white spinner in the primary button and a 560px dialog' => function (): void {
        $css = aip_source(APP_ROOT . '/public/assets/css/app.css');
        foreach (['.hm-aip-dialog', '.hm-aip-hint', '.hm-aip-description', '.hm-aip-send .hm-spinner', '.hm-aip-description:focus-visible'] as $needle) {
            assert_contains($needle, $css);
        }
        assert_same(1, preg_match('/\.hm-aip-dialog\s*\{[^}]*max-width:\s*560px/s', $css), 'The dialog is at most 560px wide.');
        assert_same(1, preg_match('/\.hm-aip-description\s*\{[^}]*min-height:\s*120px/s', $css), 'The textarea is at least 120px tall.');
        assert_same(1, preg_match('/\.hm-aip-send \.hm-spinner\s*\{[^}]*border-top-color:\s*#ffffff/is', $css), 'The spinner inside Enviar is white.');
    },
];
