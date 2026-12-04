<?php
// ai-messages-adapter: provider config validation, defaults, factory selection (Scenarios 4, 5).
// Fake keys only ('test-key-' + random hex). Secret checks use assert_true with a label, never
// assert_same/assert_contains on a key (they print values on failure). No network: every
// provider gets a recording stub transport.

declare(strict_types=1);

use App\Llm\AnthropicMessagesProvider;
use App\Llm\LlmException;
use App\Llm\LlmHttpResponse;
use App\Llm\LlmMessage;
use App\Llm\LlmProviderConfig;
use App\Llm\LlmProviderFactory;
use App\Llm\LlmTransport;

/**
 * Recording stub transport that answers every call with a minimal end_turn message.
 */
final class LlmConfigTestTransport implements LlmTransport
{
    /** @var list<array{url: string, headers: list<string>, body: string, timeout: int}> */
    public array $calls = [];

    public function post(string $url, array $headers, string $body, int $timeoutSeconds): LlmHttpResponse
    {
        $this->calls[] = ['url' => $url, 'headers' => $headers, 'body' => $body, 'timeout' => $timeoutSeconds];
        return new LlmHttpResponse(200, '{"model":"m","content":[{"type":"text","text":"ok"}],"stop_reason":"end_turn"}', 3.0);
    }
}

$fakeKey = static fn (): string => 'test-key-' . bin2hex(random_bytes(8));

/**
 * Two providers with different URLs, auth schemes, models and keys.
 */
$twoProviders = static function (string $default, string $keyA, string $keyB): array {
    return ['llm' => [
        'default_provider' => $default,
        'providers' => [
            'anthropic' => [
                'base_url' => 'https://anthropic.example.test',
                'api_key' => $keyA,
                'model' => 'model-a',
                'auth' => 'x-api-key',
            ],
            'devexpert' => [
                'base_url' => 'https://devexpert.example.test/',
                'api_key' => $keyB,
                'model' => 'model-b',
                'auth' => 'bearer',
                'max_tokens' => 2048,
                'timeout_seconds' => 30,
            ],
        ],
    ]];
};

/**
 * Sends one message and returns the single recorded call.
 */
$sendOnce = static function (array $config, ?string $name): array {
    $transport = new LlmConfigTestTransport();
    $provider = LlmProviderFactory::fromConfig($config, $name, $transport);
    $provider->send('', [LlmMessage::userText('hola')], []);
    assert_same(1, count($transport->calls), 'transport calls:');
    return ['provider' => $provider, 'call' => $transport->calls[0]];
};

return [
    'Scenario 4: default_provider selects URL, auth header and model with no code change' => function () use ($fakeKey, $twoProviders, $sendOnce): void {
        $keyA = $fakeKey();
        $keyB = $fakeKey();

        $a = $sendOnce($twoProviders('anthropic', $keyA, $keyB), null);
        assert_true($a['provider'] instanceof AnthropicMessagesProvider, 'Anthropic adapter built:');
        assert_same('anthropic', $a['provider']->name());
        assert_same('model-a', $a['provider']->model());
        assert_same('https://anthropic.example.test/v1/messages', $a['call']['url']);
        assert_true(in_array('x-api-key: ' . $keyA, $a['call']['headers'], true), 'anthropic sends x-api-key with its key:');
        assert_true(!str_contains(implode("\n", $a['call']['headers']), 'authorization'), 'anthropic sends no authorization header:');
        assert_same('model-a', json_decode($a['call']['body'], true)['model']);
        assert_same(1024, json_decode($a['call']['body'], true)['max_tokens']);
        assert_same(60, $a['call']['timeout']);

        $b = $sendOnce($twoProviders('devexpert', $keyA, $keyB), null);
        assert_same('devexpert', $b['provider']->name());
        assert_same('https://devexpert.example.test/v1/messages', $b['call']['url']);
        assert_true(in_array('authorization: Bearer ' . $keyB, $b['call']['headers'], true), 'devexpert sends bearer with its key:');
        assert_true(!str_contains(implode("\n", $b['call']['headers']), 'x-api-key'), 'devexpert sends no x-api-key header:');
        assert_true(!str_contains(implode("\n", $b['call']['headers']), $keyA), 'devexpert never sends the anthropic key:');
        assert_same('model-b', json_decode($b['call']['body'], true)['model']);
        assert_same(2048, json_decode($b['call']['body'], true)['max_tokens']);
        assert_same(30, $b['call']['timeout']);
    },
    'Scenario 4: an explicit provider name overrides default_provider' => function () use ($fakeKey, $twoProviders, $sendOnce): void {
        $keyB = $fakeKey();
        $r = $sendOnce($twoProviders('anthropic', $fakeKey(), $keyB), 'devexpert');
        assert_same('devexpert', $r['provider']->name());
        assert_same('https://devexpert.example.test/v1/messages', $r['call']['url']);
        assert_true(in_array('authorization: Bearer ' . $keyB, $r['call']['headers'], true), 'explicit devexpert uses bearer:');
    },
    'Scenario 5: defaults are max_tokens 1024 and timeout_seconds 60; values kept as configured' => function () use ($fakeKey, $twoProviders): void {
        $config = $twoProviders('anthropic', $fakeKey(), $fakeKey());
        $a = LlmProviderConfig::fromConfig($config);
        assert_same(1024, $a->maxTokens);
        assert_same(60, $a->timeoutSeconds);
        assert_same('x-api-key', $a->auth);
        assert_same('https://anthropic.example.test', $a->baseUrl);
        $b = LlmProviderConfig::fromConfig($config, 'devexpert');
        assert_same(2048, $b->maxTokens);
        assert_same(30, $b->timeoutSeconds);
        assert_same('bearer', $b->auth);
        $config['llm']['providers']['devexpert']['max_tokens'] = 32000;
        $config['llm']['providers']['devexpert']['timeout_seconds'] = 300;
        $c = LlmProviderConfig::fromConfig($config, 'devexpert');
        assert_same(32000, $c->maxTokens);
        assert_same(300, $c->timeoutSeconds);
        $config['llm']['providers']['devexpert']['max_tokens'] = 1;
        $config['llm']['providers']['devexpert']['timeout_seconds'] = 1;
        $d = LlmProviderConfig::fromConfig($config, 'devexpert');
        assert_same(1, $d->maxTokens);
        assert_same(1, $d->timeoutSeconds);
    },
    'Scenario 5: config errors name the key path, never the value, and send nothing' => function () use ($fakeKey, $twoProviders): void {
        $p = 'llm.providers.anthropic';
        // [label, mutator, explicit name, expected key path, offending value that must not appear]
        $cases = [
            ['llm missing', fn (array $c) => [], null, 'llm.providers', null],
            ['providers not an array', fn (array $c) => ['llm' => ['default_provider' => 'anthropic', 'providers' => 'x']], null, 'llm.providers', null],
            ['unknown default_provider', fn (array $c) => array_replace_recursive($c, ['llm' => ['default_provider' => 'openai-zzq']]), null, 'llm.default_provider', 'openai-zzq'],
            ['non-string default_provider', function (array $c) { $c['llm']['default_provider'] = 7; return $c; }, null, 'llm.default_provider', null],
            ['empty default_provider', function (array $c) { $c['llm']['default_provider'] = ''; return $c; }, null, 'llm.default_provider', null],
            ['missing default_provider', function (array $c) { unset($c['llm']['default_provider']); return $c; }, null, 'llm.default_provider', null],
            ['unknown explicit name', fn (array $c) => $c, 'mistral', 'llm.providers.mistral', null],
            ['unsafe explicit name', fn (array $c) => $c, "bad name\nX-Inject", 'llm.providers.<name>', 'X-Inject'],
            ['provider not an array', function (array $c) { $c['llm']['providers']['anthropic'] = 'https://x'; return $c; }, null, $p, 'https://x'],
            ['base_url missing', function (array $c) { unset($c['llm']['providers']['anthropic']['base_url']); return $c; }, null, "{$p}.base_url", null],
            ['base_url empty', function (array $c) { $c['llm']['providers']['anthropic']['base_url'] = '  '; return $c; }, null, "{$p}.base_url", null],
            ['base_url CHANGE_ME', function (array $c) { $c['llm']['providers']['anthropic']['base_url'] = ' CHANGE_ME '; return $c; }, null, "{$p}.base_url", null],
            ['base_url http', function (array $c) { $c['llm']['providers']['anthropic']['base_url'] = 'http://plain.example.test'; return $c; }, null, "{$p}.base_url", 'plain.example.test'],
            ['base_url with query', function (array $c) { $c['llm']['providers']['anthropic']['base_url'] = 'https://q.example.test/?k=zz9'; return $c; }, null, "{$p}.base_url", 'zz9'],
            ['base_url with credentials', function (array $c) { $c['llm']['providers']['anthropic']['base_url'] = 'https://user:pw9@h.example.test'; return $c; }, null, "{$p}.base_url", 'pw9'],
            ['base_url not a string', function (array $c) { $c['llm']['providers']['anthropic']['base_url'] = ['https://x']; return $c; }, null, "{$p}.base_url", null],
            ['api_key missing', function (array $c) { unset($c['llm']['providers']['anthropic']['api_key']); return $c; }, null, "{$p}.api_key", null],
            ['api_key empty', function (array $c) { $c['llm']['providers']['anthropic']['api_key'] = ''; return $c; }, null, "{$p}.api_key", null],
            ['api_key CHANGE_ME', function (array $c) { $c['llm']['providers']['anthropic']['api_key'] = 'CHANGE_ME'; return $c; }, null, "{$p}.api_key", null],
            ['api_key not a string', function (array $c) { $c['llm']['providers']['anthropic']['api_key'] = 12345; return $c; }, null, "{$p}.api_key", null],
            ['api_key with newline', function (array $c) { $c['llm']['providers']['anthropic']['api_key'] = "abc-zq7\r\nx-evil: 1"; return $c; }, null, "{$p}.api_key", 'abc-zq7'],
            ['model missing', function (array $c) { unset($c['llm']['providers']['anthropic']['model']); return $c; }, null, "{$p}.model", null],
            ['model empty', function (array $c) { $c['llm']['providers']['anthropic']['model'] = ''; return $c; }, null, "{$p}.model", null],
            ['model CHANGE_ME', function (array $c) { $c['llm']['providers']['anthropic']['model'] = 'CHANGE_ME'; return $c; }, null, "{$p}.model", null],
            ['auth missing', function (array $c) { unset($c['llm']['providers']['anthropic']['auth']); return $c; }, null, "{$p}.auth", null],
            ['auth unknown', function (array $c) { $c['llm']['providers']['anthropic']['auth'] = 'basic-zq'; return $c; }, null, "{$p}.auth", 'basic-zq'],
            ['auth wrong case', function (array $c) { $c['llm']['providers']['anthropic']['auth'] = 'Bearer'; return $c; }, null, "{$p}.auth", null],
            ['max_tokens 0', function (array $c) { $c['llm']['providers']['anthropic']['max_tokens'] = 0; return $c; }, null, "{$p}.max_tokens", null],
            ['max_tokens too big', function (array $c) { $c['llm']['providers']['anthropic']['max_tokens'] = 32001; return $c; }, null, "{$p}.max_tokens", '32001'],
            ['max_tokens string', function (array $c) { $c['llm']['providers']['anthropic']['max_tokens'] = '1024'; return $c; }, null, "{$p}.max_tokens", null],
            ['max_tokens null', function (array $c) { $c['llm']['providers']['anthropic']['max_tokens'] = null; return $c; }, null, "{$p}.max_tokens", null],
            ['max_tokens float', function (array $c) { $c['llm']['providers']['anthropic']['max_tokens'] = 1024.0; return $c; }, null, "{$p}.max_tokens", null],
            ['timeout_seconds 0', function (array $c) { $c['llm']['providers']['anthropic']['timeout_seconds'] = 0; return $c; }, null, "{$p}.timeout_seconds", null],
            ['timeout_seconds too big', function (array $c) { $c['llm']['providers']['anthropic']['timeout_seconds'] = 301; return $c; }, null, "{$p}.timeout_seconds", '301'],
            ['timeout_seconds string', function (array $c) { $c['llm']['providers']['anthropic']['timeout_seconds'] = '60'; return $c; }, null, "{$p}.timeout_seconds", null],
        ];
        foreach ($cases as [$label, $mutate, $name, $path, $value]) {
            $key = $fakeKey();
            $config = $mutate($twoProviders('anthropic', $key, $fakeKey()));
            $transport = new LlmConfigTestTransport();
            $e = assert_throws(fn () => LlmProviderFactory::fromConfig($config, $name, $transport), LlmException::class, "[{$label}]");
            assert_same(LlmException::CONFIG, $e->kind, "[{$label}] kind:");
            assert_true(!str_contains($e->getMessage(), $key), "[{$label}] message has no api key:");
            assert_contains($path, $e->getMessage(), "[{$label}]");
            if ($value !== null) {
                assert_true(!str_contains($e->getMessage(), $value), "[{$label}] message has no offending value:");
            }
            assert_same(0, count($transport->calls), "[{$label}] transport calls:");
        }
    },
    'Scenario 5: the base_url may not contain the api key; the error does not show it' => function () use ($fakeKey, $twoProviders): void {
        $key = $fakeKey();
        $config = $twoProviders('anthropic', $key, $fakeKey());
        $config['llm']['providers']['anthropic']['base_url'] = 'https://h.example.test/' . $key;
        $e = assert_throws(fn () => LlmProviderConfig::fromConfig($config), LlmException::class);
        assert_same(LlmException::CONFIG, $e->kind);
        assert_true(!str_contains($e->getMessage(), $key), 'message has no api key:');
        assert_contains('llm.providers.anthropic.base_url', $e->getMessage());
    },
    'config debug dumps and stack traces never show the api key' => function () use ($fakeKey, $twoProviders): void {
        $key = $fakeKey();
        $config = $twoProviders('anthropic', $key, $fakeKey());
        $c = LlmProviderConfig::fromConfig($config);
        assert_true($c->apiKey() === $key, 'apiKey() returns the configured key:');
        assert_true(!str_contains(print_r($c, true), $key), 'print_r redacted:');
        ob_start();
        var_dump($c);
        $dump = (string) ob_get_clean();
        assert_true(!str_contains($dump, $key), 'var_dump redacted:');
        assert_contains('[REDACTED]', $dump);
        assert_true(!str_contains(json_encode($c) ?: '', $key), 'json_encode has no key (private):');
        $provider = LlmProviderFactory::fromConfig($config, null, new LlmConfigTestTransport());
        assert_true(!str_contains(print_r($provider, true), $key), 'print_r of the provider redacted:');

        // A config error raised deep in fromConfig(): the trace hides the config array argument.
        $config['llm']['providers']['anthropic']['model'] = 'CHANGE_ME';
        $e = assert_throws(fn () => LlmProviderFactory::fromConfig($config), LlmException::class);
        assert_true(!str_contains($e->getTraceAsString(), $key), 'trace has no api key:');
        assert_true(!str_contains((string) $e, $key), '(string) exception has no api key:');
        assert_true($e->getPrevious() === null, 'no chained exception:');
    },
    'the example config builds no provider: CHANGE_ME keys are config errors' => function (): void {
        $config = App\Config::load(APP_ROOT . '/config/config.example.php');
        foreach (['anthropic', 'devexpert'] as $name) {
            $transport = new LlmConfigTestTransport();
            $e = assert_throws(fn () => LlmProviderFactory::fromConfig($config, $name, $transport), LlmException::class, "[{$name}]");
            assert_same(LlmException::CONFIG, $e->kind);
            assert_contains("llm.providers.{$name}.", $e->getMessage());
            assert_same(0, count($transport->calls));
        }
        $e = assert_throws(fn () => LlmProviderFactory::fromConfig($config, null, new LlmConfigTestTransport()), LlmException::class);
        assert_contains('llm.providers.anthropic.api_key', $e->getMessage());
    },
    'fromDefaultConfig loads config only when called (subprocess)' => function (): void {
        $code = 'require ' . var_export(APP_ROOT . '/src/bootstrap.php', true) . ';'
            . 'class_exists(App\\Llm\\LlmProviderFactory::class);'
            . 'echo class_exists(App\\Config::class, false) ? "loaded" : "lazy";';
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['file', $null, 'r'], 1 => ['pipe', 'w'], 2 => ['file', $null, 'w']], $pipes);
        assert_true(is_resource($process), 'subprocess started:');
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        assert_same(0, $exit, 'exit code:');
        assert_same('lazy', $out);
    },
];
