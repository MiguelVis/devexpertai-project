<?php
// Connection-free static checks of the app shell (feature ui-app-shell): every guarded page in
// public/ holds the same top bar + side menu block between <!-- hm-shell:start --> and
// <!-- hm-shell:end -->, with the binding structure of docs/specs/ui-app-shell.md, one logout item (ui-logout) and no
// later-feature extras, the active page in body[data-page], and shell.js loaded after the guard.

declare(strict_types=1);

const SHELL_START = '<!-- hm-shell:start -->';
const SHELL_END = '<!-- hm-shell:end -->';

/** @return array<string, string> basename => absolute path of every public/*.html except login.html */
function shell_guarded_pages(): array
{
    $pages = [];
    foreach (glob(APP_ROOT . '/public/*.html') ?: [] as $path) {
        if (basename($path) !== 'login.html') {
            $pages[basename($path)] = $path;
        }
    }
    ksort($pages);
    return $pages;
}

function shell_source(string $path): string
{
    return str_replace("\r\n", "\n", (string) file_get_contents($path));
}

/** The text between the markers (markers excluded); fails unless there is exactly one pair. */
function shell_block(string $path): string
{
    $html = shell_source($path);
    $name = basename($path);
    assert_same(1, substr_count($html, SHELL_START), "{$name}: start markers:");
    assert_same(1, substr_count($html, SHELL_END), "{$name}: end markers:");
    $start = strpos($html, SHELL_START) + strlen(SHELL_START);
    $end = strpos($html, SHELL_END);
    assert_true($end > $start, "{$name}: the end marker comes before the start marker.");
    return substr($html, $start, $end - $start);
}

function shell_dom(string $html): DOMDocument
{
    $dom = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    // The XML encoding hint makes libxml read the file as UTF-8 (accents in the copy).
    $loaded = $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if ($loaded !== true) {
        throw new TestFailure('Could not parse HTML.');
    }
    return $dom;
}

function shell_text(DOMNode $node): string
{
    return trim((string) preg_replace('/\s+/u', ' ', $node->textContent));
}

/** @return list<string> the class tokens of an element */
function shell_classes(DOMElement $el): array
{
    return preg_split('/\s+/', trim($el->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
}

function shell_assert_classes(DOMElement $el, array $expected, string $where): void
{
    $classes = shell_classes($el);
    foreach ($expected as $class) {
        assert_true(in_array($class, $classes, true), "{$where} lacks class '{$class}'.");
    }
}

function shell_one(DOMXPath $xpath, string $query, string $where): DOMElement
{
    $nodes = $xpath->query($query);
    assert_same(1, $nodes->length, "{$where} ({$query}):");
    $node = $nodes->item(0);
    assert_true($node instanceof DOMElement, "{$where} is not an element.");
    return $node;
}

/** Fails unless $el holds exactly one Material Symbols icon named $icon, hidden from screen readers. */
function shell_assert_icon(DOMXPath $xpath, DOMElement $el, string $icon, string $where): void
{
    $icons = $xpath->query('.//span[contains(concat(" ", normalize-space(@class), " "), " material-symbols-outlined ")]', $el);
    assert_same(1, $icons->length, "{$where} icons:");
    assert_same($icon, shell_text($icons->item(0)), "{$where} icon name:");
}

return [
    '(a) the guarded pages are public/*.html minus login.html, including index.html and work-orders.html' => function (): void {
        $pages = shell_guarded_pages();
        assert_true(isset($pages['index.html'], $pages['work-orders.html']), 'index.html and work-orders.html must be guarded shell pages.');
        assert_true(!isset($pages['login.html']), 'login.html must not be a shell page.');
        assert_true(!str_contains(shell_source(APP_ROOT . '/public/login.html'), 'hm-shell'), 'login.html must not hold the shell.');
    },

    '(b) each guarded page has exactly one marker pair and the blocks are byte-identical' => function (): void {
        $reference = null;
        $referenceName = '';
        foreach (shell_guarded_pages() as $name => $path) {
            $block = shell_block($path);
            assert_true(strlen($block) > 500, "{$name}: the shell block is suspiciously short.");
            if ($reference === null) {
                $reference = $block;
                $referenceName = $name;
                continue;
            }
            if ($block !== $reference) {
                $a = explode("\n", $reference);
                $b = explode("\n", $block);
                $line = 0;
                while ($line < max(count($a), count($b)) && ($a[$line] ?? null) === ($b[$line] ?? null)) {
                    $line++;
                }
                throw new TestFailure("Shell block of {$name} differs from {$referenceName} at block line " . ($line + 1) . ': '
                    . trim($b[$line] ?? '(missing)') . ' vs ' . trim($a[$line] ?? '(missing)'));
            }
        }
        // The block is the first content of <body>.
        foreach (shell_guarded_pages() as $name => $path) {
            assert_same(1, preg_match('/<body[^>]*>\s*' . preg_quote(SHELL_START, '/') . '/', shell_source($path)), "{$name}: the shell is not the first content of <body>:");
        }
    },

    '(c) shell block structure: sidebar, overlay, toggle, close button, brand, links, user targets, icons' => function (): void {
        $path = APP_ROOT . '/public/index.html';
        $xpath = new DOMXPath(shell_dom(shell_source($path)));

        $sidebar = shell_one($xpath, '//nav[@id="hm-sidebar"]', 'sidebar');
        shell_assert_classes($sidebar, ['w3-sidebar', 'w3-bar-block', 'w3-collapse', 'hm-sidebar'], '#hm-sidebar');
        assert_same('Menú principal', $sidebar->getAttribute('aria-label'), 'sidebar aria-label:');

        $overlay = shell_one($xpath, '//div[@id="hm-overlay"]', 'overlay');
        shell_assert_classes($overlay, ['w3-overlay', 'w3-hide-large'], '#hm-overlay');
        assert_true($overlay->hasAttribute('data-shell-close'), '#hm-overlay lacks data-shell-close.');
        assert_same('', shell_text($overlay), 'overlay text:');

        $toggle = shell_one($xpath, '//button[@id="hm-menu-toggle"]', 'menu toggle');
        shell_assert_classes($toggle, ['hm-topbar-button', 'w3-hide-large'], '#hm-menu-toggle');
        assert_same('button', $toggle->getAttribute('type'), 'toggle type:');
        assert_same('hm-sidebar', $toggle->getAttribute('aria-controls'), 'toggle aria-controls:');
        assert_same('false', $toggle->getAttribute('aria-expanded'), 'toggle aria-expanded:');
        assert_same('Abrir menú', $toggle->getAttribute('aria-label'), 'toggle aria-label:');
        shell_assert_icon($xpath, $toggle, 'menu', 'toggle');
        $topbar = shell_one($xpath, '//header[contains(concat(" ", normalize-space(@class), " "), " hm-topbar ")]', 'top bar');
        assert_true($toggle->parentNode->isSameNode($topbar), 'The toggle must sit in the top bar.');

        $close = shell_one($xpath, '//nav[@id="hm-sidebar"]//button[@data-shell-close]', 'close button');
        shell_assert_classes($close, ['hm-icon-button', 'w3-hide-large'], 'close button');
        assert_same('button', $close->getAttribute('type'), 'close type:');
        assert_same('Cerrar menú', $close->getAttribute('aria-label'), 'close aria-label:');
        shell_assert_icon($xpath, $close, 'close', 'close button');
        assert_same(2, $xpath->query('//*[@data-shell-close]')->length, 'data-shell-close elements:');

        $brand = shell_one($xpath, '//nav[@id="hm-sidebar"]//*[contains(concat(" ", normalize-space(@class), " "), " hm-sidebar-brand ")]', 'sidebar brand');
        $topBrand = shell_one($xpath, '//header//*[contains(concat(" ", normalize-space(@class), " "), " hm-topbar-brand ")]', 'top bar brand');
        shell_assert_classes($topBrand, ['w3-hide-large'], 'top bar brand');
        foreach (['sidebar brand' => $brand, 'top bar brand' => $topBrand] as $where => $el) {
            $logo = $xpath->query('.//img', $el);
            assert_same(1, $logo->length, "{$where} logos:");
            $img = $logo->item(0);
            assert_same('assets/img/brand/logo-mark.png', $img->getAttribute('src'), "{$where} logo src:");
            assert_same('Demo Hotel', $img->getAttribute('alt'), "{$where} logo alt:");
            assert_same('34', $img->getAttribute('width'), "{$where} logo width:");
            assert_same('32', $img->getAttribute('height'), "{$where} logo height:");
            assert_same('MaintOps AI', shell_text($xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " hm-brand-name ")]', $el)->item(0)), "{$where} name:");
            assert_same('Demo Hotel', shell_text($xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " hm-brand-hotel ")]', $el)->item(0)), "{$where} hotel:");
        }

        $links = $xpath->query('//a[@data-nav]');
        assert_same(2, $links->length, 'a[data-nav] count:');
        $expected = [
            ['dashboard', 'index.html', 'Dashboard', 'space_dashboard'],
            ['work-orders', 'work-orders.html', 'Partes de trabajo', 'assignment'],
        ];
        foreach ($expected as $i => [$nav, $href, $text, $icon]) {
            $link = $links->item($i);
            assert_true($link->parentNode->isSameNode($sidebar), "link {$nav} must sit directly in #hm-sidebar.");
            assert_same($nav, $link->getAttribute('data-nav'), "link {$i} data-nav:");
            assert_same($href, $link->getAttribute('href'), "link {$nav} href:");
            shell_assert_classes($link, ['w3-bar-item', 'w3-button', 'hm-nav-item'], "link {$nav}");
            assert_true(!$link->hasAttribute('aria-current'), "link {$nav} must not hard-code aria-current (shell.js sets it).");
            shell_assert_icon($xpath, $link, $icon, "link {$nav}");
            assert_same($icon . ' ' . $text, shell_text($link), "link {$nav} text:");
        }
        assert_same(2, $xpath->query('//nav[@id="hm-sidebar"]//a')->length, 'links in the sidebar:');

        // The logout item (ui-logout): one button inside the nav, after both links, with the logout icon.
        $logout = shell_one($xpath, '//*[@data-action="logout"]', 'logout item');
        assert_same('button', strtolower($logout->tagName), 'logout item element:');
        assert_same('button', $logout->getAttribute('type'), 'logout type:');
        shell_assert_classes($logout, ['w3-bar-item', 'w3-button', 'hm-nav-item', 'hm-logout'], 'logout item');
        assert_true(!$logout->hasAttribute('aria-current') && !$logout->hasAttribute('data-nav'), 'logout item must not be a navigation item.');
        shell_assert_icon($xpath, $logout, 'logout', 'logout item');
        assert_same('logout Cerrar sesión', shell_text($logout), 'logout text:');
        $footer = $logout->parentNode;
        assert_true($footer instanceof DOMElement && in_array('hm-sidebar-footer', shell_classes($footer), true), 'logout must sit in .hm-sidebar-footer.');
        assert_true($footer->parentNode->isSameNode($sidebar), '.hm-sidebar-footer must sit directly in #hm-sidebar.');
        assert_same(1, $xpath->query('//nav[@id="hm-sidebar"]/a[last()]/following-sibling::div[contains(concat(" ", normalize-space(@class), " "), " hm-sidebar-footer ")]')->length, 'footer must follow the links:');

        $names = $xpath->query('//*[@data-shell-name]');
        assert_same(2, $names->length, '[data-shell-name] count:');
        $initials = $xpath->query('//*[@data-shell-initials]');
        assert_same(2, $initials->length, '[data-shell-initials] count:');
        foreach ([$names, $initials] as $list) {
            foreach ($list as $el) {
                assert_same('', $el->textContent, 'shell user targets must be empty in the HTML.');
            }
        }
        foreach ($initials as $el) {
            assert_same('true', $el->getAttribute('aria-hidden'), 'initials avatar aria-hidden:');
            shell_assert_classes($el, ['hm-avatar'], 'initials avatar');
        }
        $userBlock = shell_one($xpath, '//nav[@id="hm-sidebar"]//*[contains(concat(" ", normalize-space(@class), " "), " hm-user ")]', 'sidebar user block');
        shell_assert_classes($userBlock, ['w3-hide-large'], 'sidebar user block');
        $topUser = shell_one($xpath, '//header//*[contains(concat(" ", normalize-space(@class), " "), " hm-topbar-user ")]', 'top bar user');
        $topName = shell_one($xpath, '//header//*[@data-shell-name]', 'top bar name');
        assert_true($topName->parentNode->isSameNode($topUser), 'The top bar name must sit in .hm-topbar-user.');
        shell_assert_classes($topName, ['w3-hide-small', 'w3-hide-medium'], 'top bar name');

        // Only the shell's own icons: page content (e.g. the dashboard's) has icons of its own.
        $icons = $xpath->query('(//nav[@id="hm-sidebar"] | //header[contains(concat(" ", normalize-space(@class), " "), " hm-topbar ")])//span[contains(concat(" ", normalize-space(@class), " "), " material-symbols-outlined ")]');
        assert_same(5, $icons->length, 'shell icons (menu, close, space_dashboard, assignment, logout):');
        foreach ($icons as $icon) {
            assert_same('true', $icon->getAttribute('aria-hidden'), 'icon ' . shell_text($icon) . ' aria-hidden:');
        }
    },

    '(d) guarded pages have no later-feature or Stitch-only extras (one logout item is allowed)' => function (): void {
        foreach (shell_guarded_pages() as $name => $path) {
            $html = shell_source($path);
            assert_same(1, substr_count($html, 'Cerrar sesión'), "{$name} 'Cerrar sesión' count:");
            assert_same(1, substr_count($html, 'data-action="logout"'), "{$name} logout action count:");
            foreach (['Nuevo parte', 'Online', 'MCP', 'Versión', 'Supervisor', 'Grand Hotel'] as $forbidden) {
                // "Nuevo parte" belongs to the work order list (ui-work-order-list); every other word stays forbidden.
                if ($forbidden === 'Nuevo parte' && $name === 'work-orders.html') {
                    continue;
                }
                assert_true(stripos($html, $forbidden) === false, "{$name} contains '{$forbidden}'.");
            }
        }
    },

    '(e) body[data-page] names one menu item and main#hm-content sits inside .w3-main' => function (): void {
        $expected = ['index.html' => 'dashboard', 'work-orders.html' => 'work-orders', 'work-order.html' => 'work-orders'];
        foreach (shell_guarded_pages() as $name => $path) {
            $xpath = new DOMXPath(shell_dom(shell_source($path)));
            $body = shell_one($xpath, '//body', "{$name} body");
            $page = $body->getAttribute('data-page');
            if (isset($expected[$name])) {
                assert_same($expected[$name], $page, "{$name} data-page:");
            }
            assert_same('hotel-maintenance', $body->getAttribute('data-app'), "{$name} data-app:");
            assert_same(1, $xpath->query('//a[@data-nav="' . $page . '"]')->length, "{$name}: data-page '{$page}' matches no menu item:");
            $main = shell_one($xpath, '//main[@id="hm-content"]', "{$name} main#hm-content");
            shell_assert_classes($main, ['hm-content'], "{$name} main");
            $parent = $main->parentNode;
            assert_true($parent instanceof DOMElement && in_array('w3-main', shell_classes($parent), true) && in_array('hm-main', shell_classes($parent), true),
                "{$name}: main#hm-content must be a child of .w3-main.hm-main.");
            assert_true($parent->parentNode->isSameNode($body), "{$name}: .w3-main must be a child of <body>.");
            assert_same(1, $xpath->query('//main')->length, "{$name} <main> count:");
            assert_same(1, $xpath->query('//main[@id="hm-content"]/h1')->length, "{$name} h1:");
        }
    },

    '(f) <head> loads auth.js with data-require-session (no defer) before shell.js with defer' => function (): void {
        foreach (shell_guarded_pages() as $name => $path) {
            $xpath = new DOMXPath(shell_dom(shell_source($path)));
            $scripts = $xpath->query('//head/script');
            $srcs = [];
            foreach ($scripts as $script) {
                $srcs[] = $script->getAttribute('src');
            }
            // index.html (ui-dashboard) loads exactly one more deferred page script after shell.js.
            // work-orders.html (ui-work-order-list) loads work-orders.js the same way, after the work order
            // form component work-order-form.js (ui-create-work-order-manual). ui-ai-prefill adds ai-prefill.js last on both
            // pages (and the form component after dashboard.js on index.html).
            $pageScripts = ['index.html' => ['assets/js/dashboard.js', 'assets/js/work-order-form.js', 'assets/js/ai-prefill.js'], 'work-orders.html' => ['assets/js/work-order-form.js', 'assets/js/status-history.js', 'assets/js/work-orders.js', 'assets/js/ai-prefill.js'], 'work-order.html' => ['assets/js/work-orders.js', 'assets/js/status-history.js', 'assets/js/work-order-detail.js']];
            $expectedSrcs = ['assets/js/auth.js', 'assets/js/shell.js'];
            if (isset($pageScripts[$name])) {
                $expectedSrcs = array_merge($expectedSrcs, $pageScripts[$name]);
            }
            assert_same($expectedSrcs, $srcs, "{$name} <head> scripts:");
            $auth = $scripts->item(0);
            $shell = $scripts->item(1);
            assert_true($auth->hasAttribute('data-require-session'), "{$name}: auth.js lacks data-require-session.");
            assert_true(!$auth->hasAttribute('defer') && !$auth->hasAttribute('async'), "{$name}: auth.js must not be deferred.");
            assert_true($shell->hasAttribute('defer') && !$shell->hasAttribute('async'), "{$name}: shell.js must load with defer.");
            foreach (array_keys($pageScripts[$name] ?? []) as $i) {
                $page = $scripts->item(2 + $i);
                assert_true($page->hasAttribute('defer') && !$page->hasAttribute('async'), "{$name}: the page script must load with defer.");
            }
            assert_same(0, $xpath->query('//body//script')->length, "{$name}: no scripts in <body>:");
        }
        $login = shell_source(APP_ROOT . '/public/login.html');
        assert_true(!str_contains($login, 'shell.js'), 'login.html must not load shell.js.');
        $shell = (string) file_get_contents(APP_ROOT . '/public/assets/js/shell.js');
        foreach (['fetch', 'HM.api', 'Storage', 'XMLHttpRequest', 'getSession()'] as $needle) {
            $present = str_contains($shell, $needle);
            assert_true($needle === 'getSession()' ? $present : !$present, "shell.js: '{$needle}' " . ($needle === 'getSession()' ? 'missing.' : 'found.'));
        }
    },

    '(g) app.css has the shell rules: sidebar, top bar, active item, .hm-open, desktop neutral bar' => function (): void {
        $css = str_replace("\r\n", "\n", (string) file_get_contents(APP_ROOT . '/public/assets/css/app.css'));
        foreach (['.hm-sidebar', '.hm-topbar', '[aria-current="page"]', '.hm-sidebar.hm-open', '.w3-overlay.hm-open', '.hm-avatar', '.hm-main'] as $needle) {
            assert_contains($needle, $css);
        }
        assert_same(1, preg_match('/@media\s*\(min-width:\s*993px\)\s*\{(.*?)\n\}/s', $css, $m), 'No @media (min-width: 993px) block.');
        assert_true(stripos($m[1], '#282A35') !== false, 'The 993px block must set the neutral #282A35 top bar.');
        assert_true(!str_contains($css, '.hm-home'), 'Dead .hm-home rules must be removed.');
        assert_true(!is_file(APP_ROOT . '/public/assets/js/home.js'), 'home.js must be deleted.');
    },
];
