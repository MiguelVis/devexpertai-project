<?php

declare(strict_types=1);

namespace App\Evaluation;

/**
 * Command line options of eval/run.php (feature ai-evaluation-set), parsed before any config or
 * database access. Usage errors throw EvaluationException (the CLI exits 2). Pure: no I/O.
 *
 * Forms: --provider=<name> [--ids=e01,e05] [--out=<base>] [--max-consecutive-errors=N] [--check]
 * [--no-report]; --merge=<a.json>,<b.json> [--out=<base>]; --help.
 */
final class EvaluationOptions
{
    public const PROVIDERS = ['anthropic', 'devexpert'];
    public const DEFAULT_MAX_CONSECUTIVE_ERRORS = 3;
    public const REPORT_DIR = 'docs/evaluation';

    public const MODE_RUN = 'run';
    public const MODE_MERGE = 'merge';
    public const MODE_HELP = 'help';

    /**
     * @param list<string>|null $ids
     * @param list<string> $mergeFiles
     */
    private function __construct(
        public readonly string $mode,
        public readonly ?string $provider,
        public readonly ?array $ids,
        public readonly ?string $out,
        public readonly int $maxConsecutiveErrors,
        public readonly bool $check,
        public readonly bool $noReport,
        public readonly array $mergeFiles,
    ) {
    }

    /**
     * @param list<string> $argv the full argv; element 0 (the script) is skipped
     * @param string|null $root repository root used to resolve --out (default APP_ROOT)
     * @throws EvaluationException
     */
    public static function parse(array $argv, ?string $root = null): self
    {
        $root = rtrim(str_replace('\\', '/', $root ?? (defined('APP_ROOT') ? APP_ROOT : getcwd())), '/');
        $values = [];
        $flags = [];
        foreach (array_slice($argv, 1) as $arg) {
            if (!is_string($arg) || !str_starts_with($arg, '--')) {
                throw new EvaluationException('Unexpected argument.');
            }
            $body = substr($arg, 2);
            $eq = strpos($body, '=');
            $name = $eq === false ? $body : substr($body, 0, $eq);
            if (in_array($name, ['help', 'check', 'no-report'], true)) {
                if ($eq !== false || isset($flags[$name])) {
                    throw new EvaluationException('Invalid use of --' . $name . '.');
                }
                $flags[$name] = true;
            } elseif (in_array($name, ['provider', 'ids', 'out', 'max-consecutive-errors', 'merge'], true)) {
                if ($eq === false || isset($values[$name])) {
                    throw new EvaluationException('--' . $name . ' needs one value (--' . $name . '=<value>).');
                }
                $values[$name] = substr($body, $eq + 1);
            } else {
                throw new EvaluationException('Unknown option --' . self::printable($name) . '.');
            }
        }

        if (isset($flags['help'])) {
            if (count($values) + count($flags) > 1) {
                throw new EvaluationException('--help takes no other option.');
            }
            return new self(self::MODE_HELP, null, null, null, self::DEFAULT_MAX_CONSECUTIVE_ERRORS, false, false, []);
        }

        $out = isset($values['out']) ? self::resolveOut($values['out'], $root) : null;

        if (isset($values['merge'])) {
            foreach (['provider', 'ids', 'max-consecutive-errors'] as $name) {
                if (isset($values[$name])) {
                    throw new EvaluationException('--' . $name . ' is not valid with --merge.');
                }
            }
            if (isset($flags['check']) || isset($flags['no-report'])) {
                throw new EvaluationException('--check and --no-report are not valid with --merge.');
            }
            $files = explode(',', $values['merge']);
            foreach ($files as $file) {
                if (trim($file) === '') {
                    throw new EvaluationException('--merge holds an empty file name.');
                }
            }
            if (count($files) < 2 || count(array_unique($files)) !== count($files)) {
                throw new EvaluationException('--merge needs two or more different report files.');
            }
            return new self(self::MODE_MERGE, null, null, $out, self::DEFAULT_MAX_CONSECUTIVE_ERRORS, false, false, $files);
        }

        $provider = $values['provider'] ?? null;
        if ($provider === null) {
            throw new EvaluationException('--provider is required (anthropic or devexpert).');
        }
        if (!in_array($provider, self::PROVIDERS, true)) {
            throw new EvaluationException('--provider must be anthropic or devexpert.');
        }

        $ids = null;
        if (isset($values['ids'])) {
            $ids = explode(',', $values['ids']);
            foreach ($ids as $id) {
                if (preg_match('/^e\d{2}$/D', $id) !== 1) {
                    throw new EvaluationException('--ids must be a comma list of sample ids such as e01,e05.');
                }
            }
            if (count(array_unique($ids)) !== count($ids)) {
                throw new EvaluationException('--ids holds a duplicate id.');
            }
        }

        $max = self::DEFAULT_MAX_CONSECUTIVE_ERRORS;
        if (isset($values['max-consecutive-errors'])) {
            if (preg_match('/^[1-9]\d{0,2}$/D', $values['max-consecutive-errors']) !== 1) {
                throw new EvaluationException('--max-consecutive-errors must be an integer from 1 to 999.');
            }
            $max = (int) $values['max-consecutive-errors'];
        }

        if (isset($flags['no-report']) && $out !== null) {
            throw new EvaluationException('--no-report and --out cannot be combined.');
        }
        if (isset($flags['check']) && ($out !== null || isset($flags['no-report']))) {
            throw new EvaluationException('--check writes no report: do not combine it with --out or --no-report.');
        }

        return new self(self::MODE_RUN, $provider, $ids, $out, $max, isset($flags['check']), isset($flags['no-report']), []);
    }

    /**
     * The absolute base path (forward slashes, no extension) of a report, which must lie under
     * <root>/docs/evaluation/. Relative paths resolve from the root.
     *
     * @throws EvaluationException
     */
    public static function resolveOut(string $out, string $root): string
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $path = str_replace('\\', '/', $out);
        if ($path === '' || preg_match('/[\x00-\x1F]/', $path) === 1) {
            throw new EvaluationException('--out is not a valid path.');
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                throw new EvaluationException('--out must not contain "..".');
            }
        }
        $absolute = str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\//', $path) === 1;
        $full = $absolute ? $path : $root . '/' . $path;
        $full = preg_replace('#/+#', '/', $full) ?? $full;
        $full = str_replace('/./', '/', $full);

        $prefix = $root . '/' . self::REPORT_DIR . '/';
        if (!str_starts_with(strtolower($full), strtolower($prefix))) {
            throw new EvaluationException('--out must be a path under ' . self::REPORT_DIR . '/.');
        }
        $relative = substr($full, strlen($prefix));
        if ($relative === '' || str_ends_with($relative, '/')
            || preg_match('#^[A-Za-z0-9_][A-Za-z0-9_.-]*(/[A-Za-z0-9_][A-Za-z0-9_.-]*)*$#D', $relative) !== 1) {
            throw new EvaluationException('--out has an invalid file name.');
        }
        if (preg_match('/\.(json|md)$/i', $relative) === 1) {
            throw new EvaluationException('--out is a base path without extension.');
        }
        return $prefix . $relative;
    }

    private static function printable(string $value): string
    {
        return strlen($value) > 30 ? substr($value, 0, 30) . '...' : $value;
    }
}
