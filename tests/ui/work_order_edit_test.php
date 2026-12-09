<?php
// Connection-free static checks of the work order edit screen (feature ui-edit-work-order,
// docs/specs/ui-edit-work-order.md): the Editar row button and its delegated wiring in work-orders.js, the
// edit mode of work-order-form.js, the rule that neither file names a status code or status name (the
// lifecycle and the closed flag come from the API), the HTML and the CSS. The behaviour is covered by the
// node harnesses (work_orders_harness.js, work_order_edit_harness.js). Helpers are local (woedit_*).

declare(strict_types=1);

function woedit_source(string $relative): string
{
    $path = APP_ROOT . '/' . $relative;
    assert_true(is_file($path), "{$relative} is missing.");
    return str_replace("\r\n", "\n", (string) file_get_contents($path));
}

return [
    '(a) work-orders.js: Editar button, delegated wiring, reload promise and focus helper' => function (): void {
        $js = woedit_source('public/assets/js/work-orders.js');
        foreach ([
            "'edit-work-order'", "'Editar parte #'", "'edit'", "setAttribute('title', 'Editar parte #' + r.id)", "setAttribute('aria-label', 'Editar parte #' + r.id)",
            'HM.workOrderForm', "mode: 'edit'", 'workOrderId: id', 'trigger: button', 'onStale', 'onSaved', 'focusAction', 'reloadAfterSave', 'is_closed !== false', '!r.closed',
        ] as $needle) {
            assert_contains($needle, $js);
        }
        assert_same(3, substr_count($js, 'addEventListener'), 'work-orders.js listeners (Reintentar, new-manual and the one delegated row-action listener):');
        assert_same(3, substr_count($js, "setAttribute('title'"), 'three row buttons, each with a tooltip:');
        assert_same(2, substr_count($js, '!r.closed'), 'Editar is appended in the card and in the table row only for open orders:');
        assert_true(preg_match('/function reloadAfterSave\(\) \{.*?return new Promise\(.*?return load\(\);/s', $js) === 1, 'reloadAfterSave must return a promise in both branches.');
    },

    '(b) neither frontend file names a status code or a status name, nor reads error.message, storage, cookies, console or fetch' => function (): void {
        foreach (['public/assets/js/work-orders.js', 'public/assets/js/work-order-form.js'] as $file) {
            $js = woedit_source($file);
            foreach (['PENDING', 'ASSIGNED', 'SOLVING', 'SOLVED', 'CANCELLED', 'Pendiente', 'Asignado', 'En resolución', 'Resuelto', 'Cancelado'] as $name) {
                assert_true(!str_contains($js, $name), "{$file} names the status '{$name}': the lifecycle comes from the API.");
            }
            foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'error.message', 'Storage', 'console.', 'fetch(', "'/api", '"/api', '`/api', 'http://', 'https://', 'eval('] as $forbidden) {
                assert_true(!str_contains($js, $forbidden), "{$file} contains '{$forbidden}'.");
            }
            assert_true(stripos($js, 'cookie') === false, "{$file} mentions cookies.");
        }
    },

    '(c) work-order-form.js: edit mode endpoints, slot, copy, helpers and callbacks' => function (): void {
        $js = woedit_source('public/assets/js/work-order-form.js');
        foreach ([
            "'update-work-order'", "'get-work-order'", 'claimDialog', 'titleEdit', "'Editar parte'", "'Parte #' + id + ' actualizado'", 'onStale', 'workOrderId', 'statusRules', 'buildPatch',
            'EDIT_ORDER', "'WORK_ORDER_CLOSED'", "'INVALID_STATUS_TRANSITION'", "'WORK_ORDER_NOT_FOUND'", "'Recargar'", 'El parte está cerrado y ya no se puede modificar.',
            'No se encontró el parte de trabajo.', 'Algunos estados dependen de que haya un técnico asignado o no.', "'Creado por'", 'lifecycle', 'is_closed',
        ] as $needle) {
            assert_contains($needle, $js);
        }
        // The server text is never shown: the copy is chosen from error.code only.
        assert_true(!str_contains($js, '.message'), 'work-order-form.js must not read any .message.');
        // The only vocabulary the file knows about assignee rules.
        foreach (["'required'", "'forbidden'", "'any'"] as $rule) {
            assert_contains($rule, $js);
        }
    },

    '(d) the description is a read-only block in edit mode: no textarea outside the create branch, the read-only class exists' => function (): void {
        $js = woedit_source('public/assets/js/work-order-form.js');
        assert_same(1, substr_count($js, "'textarea'"), 'exactly one textarea builder (create mode):');
        assert_same(1, preg_match("/\\} else \\{\\s*description = el\\('textarea'/", $js), 'the textarea is created only in the create branch.');
        assert_contains("'hm-wof-readonly", $js);
        assert_contains('hm-wof-readonly-text', $js);
        assert_contains('Shown, never sent', $js);
        // The edit save path builds its body with buildPatch only.
        assert_true(preg_match("/if \\(edit\\) \\{\\s*endpoint = 'update-work-order';\\s*request = buildPatch\\(/", $js) === 1, 'edit save must use buildPatch.');
    },

    '(e) work-orders.html has no Editar markup and no form controls; the head scripts keep their order' => function (): void {
        $html = woedit_source('public/work-orders.html');
        assert_true(!str_contains($html, 'edit-work-order'), 'the Editar buttons are built by the script.');
        foreach (['<input', '<select', '<form', '<textarea'] as $forbidden) {
            assert_true(stripos($html, $forbidden) === false, "work-orders.html contains '{$forbidden}'.");
        }
        $order = ['auth.js" data-require-session', 'shell.js" defer', 'work-order-form.js" defer', 'status-history.js" defer', 'work-order-detail.js" defer', 'work-orders.js" defer'];
        $last = -1;
        foreach ($order as $needle) {
            $at = strpos($html, 'assets/js/' . $needle);
            assert_true($at !== false && $at > $last, "script order broken at {$needle}.");
            $last = $at;
        }
        foreach (['public/index.html', 'public/login.html'] as $other) {
            assert_true(!str_contains(woedit_source($other), 'edit-work-order'), "{$other} has no Editar markup.");
        }
    },

    '(f) app.css has the read-only and hint classes, keeps the 44px row button and fits three row buttons' => function (): void {
        $css = woedit_source('public/assets/css/app.css');
        foreach (['.hm-wof-readonly', '.hm-wof-readonly-value', '.hm-wof-readonly-text', '.hm-wof-hint'] as $needle) {
            assert_contains($needle, $css);
        }
        assert_same(1, preg_match('/\.hm-row-button\s*\{[^}]*width:\s*44px[^}]*height:\s*44px/s', $css), 'row buttons stay 44px:');
        assert_same(1, preg_match('/\.hm-wo-card-foot\s*\{[^}]*display:\s*flex[^}]*gap:\s*8px/s', $css), 'the card foot is a flex row with a gap:');
        assert_same(1, preg_match('/\.hm-wo-table td\.hm-wo-actions \.hm-row-button \+ \.hm-row-button\s*\{[^}]*margin-left:\s*8px/s', $css), 'adjacent table row buttons are spaced:');
        assert_same(1, preg_match('/\.hm-wof-readonly-text\s*\{[^}]*white-space:\s*pre-wrap/s', $css), 'the description keeps its line breaks:');
        assert_same(1, preg_match('/\.hm-row-button:focus-visible\s*\{[^}]*outline/s', $css), 'row button focus-visible:');
    },

    '(g) edit mode touches no create-mode contract: the create body builder and defaults are unchanged' => function (): void {
        $js = woedit_source('public/assets/js/work-order-form.js');
        assert_contains("let endpoint = 'create-work-order';", $js);
        assert_contains('function buildBody(values)', $js);
        assert_contains('request = buildBody(values);', $js);
        assert_true(preg_match('/function outcome\(result, mode\)/', $js) === 1, 'outcome takes the mode as an optional second argument.');
        assert_true(preg_match('/function validate\(values, mode\)/', $js) === 1, 'validate takes the mode as an optional second argument.');
    },
];
