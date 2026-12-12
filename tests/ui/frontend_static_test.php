<?php
// Connection-free static checks of the frontend (feature ui-login): page structure, relative
// URLs that resolve to files under public/, no external or root-absolute URLs, the session guard
// on every app page, and JS source rules (no console, innerHTML, token in URLs, status branching).

declare(strict_types=1);

/** @return list<string> absolute paths of public/*.html */
function frontend_pages(): array
{
    $pages = glob(APP_ROOT . '/public/*.html') ?: [];
    sort($pages);
    return $pages;
}

function frontend_dom(string $path): DOMDocument
{
    $dom = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $loaded = $dom->loadHTML((string) file_get_contents($path), LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if ($loaded !== true) {
        throw new TestFailure('Could not parse ' . basename($path));
    }
    return $dom;
}

/** @return list<string> project-owned frontend files (vendor excluded) */
function frontend_owned_files(): array
{
    $files = array_merge(
        frontend_pages(),
        glob(APP_ROOT . '/public/assets/css/*.css') ?: [],
        glob(APP_ROOT . '/public/assets/js/*.js') ?: []
    );
    sort($files);
    return $files;
}

/** Fails unless $url is relative (no scheme, no //, no leading /) and names a file under $baseDir. */
function frontend_assert_local_url(string $url, string $baseDir, string $where): void
{
    assert_true($url !== '', "{$where}: empty URL.");
    assert_true(preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*:#', $url) !== 1, "{$where}: '{$url}' has a scheme.");
    assert_true(!str_starts_with($url, '/') && !str_starts_with($url, '\\'), "{$where}: '{$url}' is root-absolute.");
    $path = preg_replace('/[?#].*$/', '', $url);
    $public = realpath(APP_ROOT . '/public');
    $target = realpath($baseDir . '/' . $path);
    assert_true($target !== false && is_file($target), "{$where}: '{$url}' does not exist.");
    assert_true(str_starts_with((string) $target, (string) $public), "{$where}: '{$url}' is outside public/.");
}

/** The <script> element in <head> that loads assets/js/auth.js, or null. */
function frontend_head_auth_script(DOMDocument $dom): ?DOMElement
{
    $head = $dom->getElementsByTagName('head')->item(0);
    if ($head === null) {
        return null;
    }
    foreach ($head->getElementsByTagName('script') as $script) {
        if ($script->getAttribute('src') === 'assets/js/auth.js') {
            return $script;
        }
    }
    return null;
}

return [
    '(a) login.html and index.html exist with lang, viewport, favicon and the four stylesheets' => function (): void {
        foreach (['login.html', 'index.html'] as $page) {
            $path = APP_ROOT . '/public/' . $page;
            assert_true(is_file($path), "{$page} is missing.");
            $dom = frontend_dom($path);
            $xpath = new DOMXPath($dom);
            assert_same('es', $dom->documentElement->getAttribute('lang'), "{$page} lang:");
            assert_same(1, $xpath->query('//head/meta[@name="viewport"]')->length, "{$page} viewport:");
            assert_same(1, $xpath->query('//head/link[@rel="icon"][@href="assets/img/brand/favicon.png"]')->length, "{$page} favicon:");
            assert_same(1, $xpath->query('//head/link[@rel="apple-touch-icon"][@href="assets/img/brand/favicon.png"]')->length, "{$page} apple-touch-icon:");
            foreach (['assets/vendor/w3css/w3.css', 'assets/css/fonts.css', 'assets/css/icons.css', 'assets/css/app.css'] as $css) {
                assert_same(1, $xpath->query("//head/link[@rel=\"stylesheet\"][@href=\"{$css}\"]")->length, "{$page} {$css}:");
            }
        }
        $index = (string) file_get_contents(APP_ROOT . '/public/index.html');
        assert_contains('data-app="hotel-maintenance"', $index);
    },

    '(b) every href/src and CSS url() is relative and resolves to a file under public/' => function (): void {
        $count = 0;
        foreach (frontend_pages() as $page) {
            $xpath = new DOMXPath(frontend_dom($page));
            foreach ($xpath->query('//*[@href] | //*[@src]') as $node) {
                /** @var DOMElement $node */
                $url = $node->hasAttribute('href') ? $node->getAttribute('href') : $node->getAttribute('src');
                frontend_assert_local_url($url, APP_ROOT . '/public', basename($page) . ' <' . $node->nodeName . '>');
                $count++;
            }
        }
        foreach (glob(APP_ROOT . '/public/assets/css/*.css') ?: [] as $css) {
            preg_match_all('/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i', (string) file_get_contents($css), $matches);
            foreach ($matches[2] as $url) {
                frontend_assert_local_url(trim($url), dirname($css), basename($css) . ' url()');
                $count++;
            }
        }
        assert_true($count >= 15, "Only {$count} URLs checked.");
    },

    '(c) project frontend files have no external or root-absolute API URLs' => function (): void {
        $files = frontend_owned_files();
        assert_true(count($files) >= 8, 'Expected pages, stylesheets and scripts.');
        foreach ($files as $file) {
            $text = (string) file_get_contents($file);
            $name = basename($file);
            foreach (['http://', 'https://', 'googleapis', 'gstatic', "'/api", '"/api', '`/api'] as $needle) {
                assert_true(stripos($text, $needle) === false, "{$name} contains '{$needle}'.");
            }
        }
    },

    '(d) login.html: post form, password field, labelled inputs, copy, logo, no extras, no guard' => function (): void {
        $path = APP_ROOT . '/public/login.html';
        $html = (string) file_get_contents($path);
        $xpath = new DOMXPath(frontend_dom($path));
        $form = $xpath->query('//form[@id="login-form"]')->item(0);
        assert_true($form instanceof DOMElement, 'No #login-form.');
        assert_same('post', strtolower($form->getAttribute('method')), 'form method:');
        assert_same(1, $xpath->query('//form[@id="login-form"]//input[@type="password"][@id="password"]')->length, 'password input:');
        assert_same(1, $xpath->query('//input[@id="username"][@autocomplete="username"]')->length, 'username input:');
        foreach (['username', 'password'] as $id) {
            assert_same(1, $xpath->query("//label[@for=\"{$id}\"]")->length, "label for {$id}:");
            assert_same(1, $xpath->query("//input[@id=\"{$id}\"]")->length, "input {$id}:");
        }
        foreach (['Usuario', 'Contraseña', 'Iniciar sesión', 'Portal de Operaciones y Mantenimiento Hotelero', 'MaintOps AI'] as $text) {
            assert_contains($text, $html);
        }
        assert_same(1, $xpath->query('//img[@src="assets/img/brand/logo-white.png"][@alt="Demo Hotel"]')->length, 'logo:');
        $toggle = $xpath->query('//button[@id="toggle-password"][@type="button"][@aria-label="Mostrar contraseña"][@aria-pressed="false"]');
        assert_same(1, $toggle->length, 'show/hide button:');
        assert_same(1, $xpath->query('//*[@id="login-error"][@role="alert"]')->length, 'danger panel:');
        assert_same(1, $xpath->query('//*[@id="login-info"][@role="status"]')->length, 'info panel:');
        foreach (['Olvidaste', 'olvidaste', 'Versión', 'versión', 'data-require-session'] as $forbidden) {
            assert_true(!str_contains($html, $forbidden), "login.html contains '{$forbidden}'.");
        }
        assert_contains('<script src="assets/js/auth.js"></script>', $html);
        assert_contains('<script src="assets/js/login.js" defer></script>', $html);
    },

    '(e) every other page loads auth.js with data-require-session in <head>' => function (): void {
        $guarded = 0;
        foreach (frontend_pages() as $page) {
            if (basename($page) === 'login.html') {
                continue;
            }
            $script = frontend_head_auth_script(frontend_dom($page));
            assert_true($script !== null, basename($page) . ' does not load assets/js/auth.js in <head>.');
            assert_true($script->hasAttribute('data-require-session'), basename($page) . ' lacks data-require-session.');
            assert_true(!$script->hasAttribute('defer') && !$script->hasAttribute('async'), basename($page) . ' guard must run before rendering.');
            $guarded++;
        }
        assert_true($guarded >= 1, 'No guarded page found.');
    },

    '(f) JS source rules: no console/innerHTML/document.write/cookie/token in URLs; storage only in auth.js' => function (): void {
        $files = glob(APP_ROOT . '/public/assets/js/*.js') ?: [];
        assert_true(count($files) >= 3, 'Expected auth.js, login.js and shell.js.');
        foreach ($files as $file) {
            $name = basename($file);
            $js = (string) file_get_contents($file);
            foreach (['console.', 'innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'token=', 'eval('] as $needle) {
                assert_true(!str_contains($js, $needle), "{$name} contains '{$needle}'.");
            }
            // ui-app-shell: the token never goes into a cookie, so frontend JS never names one.
            assert_true(stripos($js, 'cookie') === false, "{$name} mentions 'cookie'.");
            if ($name !== 'auth.js') {
                assert_true(!str_contains($js, 'localStorage') && !str_contains($js, 'sessionStorage'), "{$name} touches storage.");
            }
        }
        $auth = (string) file_get_contents(APP_ROOT . '/public/assets/js/auth.js');
        assert_contains("'hm.session'", $auth);
        assert_contains("'UNAUTHENTICATED'", $auth);
        assert_true(!str_contains($auth, 'sessionStorage'), 'auth.js must use localStorage.');
        $login = (string) file_get_contents(APP_ROOT . '/public/assets/js/login.js');
        assert_same(0, preg_match('/\.status\s*[!=]==?/', $login), 'login.js branches on the HTTP status.');
        assert_contains("'INVALID_CREDENTIALS'", $login);
        assert_contains("'VALIDATION_ERROR'", $login);
        assert_true(!str_contains($login, 'error.message'), 'login.js must not show the server message.');
    },
];
