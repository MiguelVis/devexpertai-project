<?php
// Connection-free static checks of the manual work order form (feature ui-create-work-order-manual):
// the work-order-form.js source rules (including no fixed priority list), the head scripts and
// markup of work-orders.html, the new-manual wiring in work-orders.js and the Work order form section of
// app.css. The helpers are local (wof_*) so the file also runs alone (`php tests/run.php work_order_form`).

declare(strict_types=1);

function wof_source(string $path): string
{
    return str_replace("\r\n", "\n", (string) file_get_contents($path));
}

function wof_js(): string
{
    $path = APP_ROOT . '/public/assets/js/work-order-form.js';
    assert_true(is_file($path), 'public/assets/js/work-order-form.js is missing.');
    return wof_source($path);
}

return [
    '(a) work-order-form.js source: HM.api.post, the seven read endpoints and create-work-order, textContent, UNAUTHENTICATED' => function (): void {
        $js = wof_js();
        foreach ([
            'HM.api.post', "'get-location-types'", "'get-locations'", "'get-level-1-typologies'", "'get-level-2-typologies'",
            "'get-level-3-typologies'", "'get-users'", "'get-priorities'", "'create-work-order'", 'textContent', 'createElement', "'UNAUTHENTICATED'",
            "'NETWORK_ERROR'", "'VALIDATION_ERROR'", 'level1_typology_id', 'level2_typology_id', "mode !== 'create'",
        ] as $needle) {
            assert_contains($needle, $js);
        }
    },

    '(b) work-order-form.js forbids innerHTML, server text, status branching, storage, console, cookies, absolute URLs, forbidden body keys and sorting' => function (): void {
        $js = wof_js();
        foreach ([
            'innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'error.message', '.status ===', '.status !==', '.status ==',
            'fetch(', 'Storage', 'XMLHttpRequest', 'console', 'cookie', "'/api", '"/api', '`/api', 'http://', 'https://',
            'status_id', 'priority_id', '.sort(', 'eval(',
        ] as $forbidden) {
            assert_true(stripos($js, $forbidden) === false, "work-order-form.js contains '{$forbidden}'.");
        }
        // ui-edit-work-order: the edit mode reads creator and created_at to show them read-only, so they are
        // no longer banned file-wide; the two request builders still must not mention them (nor, for the
        // PATCH body, the description). The harness proves they are never in a request.
        foreach (['buildBody', 'buildPatch'] as $builder) {
            assert_same(1, preg_match('/function ' . $builder . '\(.*?\n  \}\n/s', $js, $match), "function {$builder} found:");
            foreach (['creator', 'created_at', 'user_id:', 'status_id', 'priority_id'] as $forbidden) {
                assert_true(stripos($match[0], $forbidden) === false, "{$builder} contains '{$forbidden}'.");
            }
        }
        assert_same(1, preg_match('/function buildPatch\(.*?\n  \}\n/s', $js, $patch), 'function buildPatch found:');
        assert_true(stripos($patch[0], 'description') === false, 'buildPatch must never send the description.');
    },

    '(b2) work-order-form.js documents and honours the markDirty option (ui-ai-prefill)' => function (): void {
        $js = wof_js();
        assert_contains('markDirty: true', $js);
        assert_contains('options.markDirty === true', $js);
        assert_true(preg_match('/function isDirty\(\) \{\s*if \(markDirty\) \{\s*return true;/', $js) === 1, 'isDirty must return true when markDirty is set.');
    },

    '(c) work-order-form.js loads the priorities from get-priorities and has no fixed priority list' => function (): void {
        $js = wof_js();
        assert_contains("'get-priorities'", $js);
        assert_same(1, substr_count($js, "call('get-priorities'"), 'get-priorities is called once, with the other option lists:');
        foreach (['PRIORITIES', "'LOW'", "'MEDIUM'", "'HIGH'", '"LOW"', '"MEDIUM"', '"HIGH"', "'Baja'", "'Media'", "'Alta'", '"Baja"', '"Media"', '"Alta"'] as $forbidden) {
            assert_true(!str_contains($js, $forbidden), "work-order-form.js contains the fixed priority value {$forbidden}.");
        }
    },

    '(d) work-orders.html: head scripts in order, form component only on this page, no form controls added' => function (): void {
        $html = wof_source(APP_ROOT . '/public/work-orders.html');
        $position = static fn (string $needle): int|false => strpos($html, $needle);
        $auth = $position('<script src="assets/js/auth.js" data-require-session></script>');
        $shell = $position('<script src="assets/js/shell.js" defer></script>');
        $form = $position('<script src="assets/js/work-order-form.js" defer></script>');
        $history = $position('<script src="assets/js/status-history.js" defer></script>');
        $detail = $position('<script src="assets/js/work-order-detail.js" defer></script>');
        $list = $position('<script src="assets/js/work-orders.js" defer></script>');
        assert_true($auth !== false && $shell !== false && $form !== false && $history !== false && $detail !== false && $list !== false, 'A head script tag is missing.');
        assert_true($auth < $shell && $shell < $form && $form < $history && $history < $detail && $detail < $list, 'Head scripts must be auth, shell, work-order-form, status-history, work-order-detail, work-orders.');
        assert_same(1, substr_count($html, 'work-order-form.js'), 'work-order-form.js is loaded once:');
        // ui-ai-prefill: index.html loads the form once too (the AI dialog opens it from the dashboard).
        assert_same(1, substr_count(wof_source(APP_ROOT . '/public/index.html'), 'work-order-form.js'), 'index.html loads work-order-form.js once:');
        assert_true(!str_contains(wof_source(APP_ROOT . '/public/login.html'), 'work-order-form.js'), 'login.html must not load work-order-form.js.');
        foreach (['<input', '<select', '<form', '<textarea'] as $forbidden) {
            assert_true(stripos($html, $forbidden) === false, "work-orders.html contains '{$forbidden}': the form is built by the script.");
        }
    },

    '(e) work-orders.js opens the form only from [data-action="new-manual"]; the FAB stays unwired ("Ver" goes through the delegated row-action listener)' => function (): void {
        $js = wof_source(APP_ROOT . '/public/assets/js/work-orders.js');
        foreach (['[data-action="new-manual"]', "mode: 'create'", 'trigger: trigger', 'onSaved: reloadAfterSave', 'reloadPending', 'HM.workOrderForm'] as $needle) {
            assert_contains($needle, $js);
        }
        foreach (['hm-fab-ai', 'new-ai', 'initial:'] as $forbidden) {
            assert_true(!str_contains($js, $forbidden), "work-orders.js contains '{$forbidden}'.");
        }
        // ui-edit-work-order: the edit mode is opened only from the row's Editar button (delegated listener).
        foreach (["mode: 'edit'", "'edit-work-order'", 'workOrderId: id', 'onStale', 'focusAction'] as $needle) {
            assert_contains($needle, $js);
        }
        assert_same(3, substr_count($js, 'addEventListener'), 'work-orders.js listeners (Reintentar, new-manual and the delegated row actions):');
    },

    '(f) app.css has the form classes, the required mark, the toast and a 993px block with two columns' => function (): void {
        $css = wof_source(APP_ROOT . '/public/assets/css/app.css');
        foreach (['.hm-wof-modal', '.hm-wof-dialog', '.hm-wof-header', '.hm-wof-body', '.hm-wof-grid', '.hm-wof-footer', '.hm-required', '.hm-toast', '.hm-toast-region', '.hm-wof-confirm', '.hm-field-wide'] as $needle) {
            assert_contains($needle, $css);
        }
        assert_same(1, preg_match('/\.hm-required\s*\{[^}]*color:\s*#C62828/i', $css), 'The required asterisk uses the danger colour.');
        assert_same(1, preg_match('/\.hm-wof-grid\s*\{[^}]*grid-template-columns:\s*minmax\(0,\s*1fr\)\s*;/s', $css), 'One column by default.');
        assert_same(1, preg_match('/\.hm-wof-dialog\s*\{[^}]*max-width:\s*720px/s', $css), 'The dialog is at most 720px wide.');
        $found = false;
        preg_match_all('/@media\s*\(min-width:\s*993px\)\s*\{(.*?)\n\}/s', $css, $blocks);
        foreach ($blocks[1] as $block) {
            if (preg_match('/\.hm-wof-grid\s*\{[^}]*repeat\(2,/s', $block) && preg_match('/\.hm-field-wide\s*\{[^}]*grid-column:\s*1\s*\/\s*-1/s', $block)) {
                $found = true;
            }
        }
        assert_true($found, 'No @media (min-width: 993px) block with two columns and a full-width description.');
        foreach (['.hm-wof-close:focus-visible', '.hm-wof-confirm-modal'] as $needle) {
            assert_contains($needle, $css);
        }
    },
];
