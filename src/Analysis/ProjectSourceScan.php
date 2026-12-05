<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SanderMuller\Richter\Support\RichterConfig;
use SplFileInfo;

/**
 * Whether the project's own code, config or tests name a package or a tool. The files are read
 * once, on the first question.
 *
 * @internal
 */
final class ProjectSourceScan
{
    /** The extensions read in a directory. A named file is read whatever its extension. */
    private const array SOURCE_EXTENSIONS = ['php', 'phpt', 'xml'];

    /** Where the project names a class a test can load. */
    private const array PROJECT_DIRECTORIES = ['app', 'bootstrap', 'config', 'database', 'routes', 'tests', 'resources/views'];

    private const array PROJECT_FILES = ['phpunit.xml', 'phpunit.xml.dist', 'phpunit.dist.xml', 'artisan'];

    /**
     * `composer` where a command can start: after a quote, a shell separator or a path, or after a
     * prefix such as `php -d memory_limit=-1`, `sudo`, `timeout 60` or `XDEBUG_MODE=off`.
     * `composer.phar` and `$COMPOSER_BINARY` count; `composer.json`, `composer.lock`,
     * `vendor/composer/`, `$composer`, `->composer` and `option('composer')` do not.
     */
    private const string COMPOSER_COMMAND = '/[\'"`;&|({\/\\\\%\n]\s*(?:(?>[\w.]+=(?:\\\\+\s|\S)*|--(?=\s)|-\S+(?:\s+(?!composer\b)[^\s-]\S*)?+|\d+\w*|%s|\{?\$(?:\w*php\w*|\w*bin(?:ary)?)\}?|php[\d.]*|(?:if|then|else|while|until|do|!|sudo|timeout|time|env|exec|command|nice|nohup|xargs|cmd|\/c)(?=\s))\s+)*+(?<!option\([\'"])composer(?!\.(?:json|lock)\b|[a-z0-9\/-])|\$\{?COMPOSER_BINARY\b/i';

    private const string TOOLING_KEY = 'tooling_packages';

    /** The caches Laravel builds: they name every discovered package and mirror the files read here. */
    private const string LARAVEL_CACHE = 'bootstrap/cache/';

    /** @var array<string, string>|null  project-relative path => source, with richter's tooling list left empty */
    private ?array $sources = null;

    /** @var array<string, string>|null  project-relative path => source, with its comments left out */
    private ?array $code = null;

    private bool $read = false;

    /** @param  array<string, mixed>|null  $manifest  the project's `composer.json` */
    public function __construct(
        private readonly string $projectRoot,
        private readonly ?array $manifest,
    ) {}

    /**
     * True when the code of a project file, its comments left out, names a package: one of the
     * namespaces it autoloads, its package name (which a `vendor/` path to it contains), or one of
     * its binaries, which a test can run. A namespace the project autoloads too does not count when
     * the installed package has no directory for it. Also true when the scan cannot answer: a file
     * cannot be read, an autoload path is the project root, or the package maps the root namespace.
     *
     * @param  array<string, mixed>  $package  the package's lock entry
     * @param  list<string>  $skipped  project-relative files this question does not read
     */
    public function namesPackage(string $name, array $package, array $skipped = []): bool
    {
        $namespaces = $this->namespaces(is_array($package['autoload'] ?? null) ? $package['autoload'] : []);

        // A package that maps the root namespace can define any class.
        if (array_key_exists('', $namespaces)) {
            return true;
        }

        $projectNamespaces = [];

        foreach (['autoload', 'autoload-dev'] as $section) {
            $projectNamespaces += $this->namespaces(is_array($this->manifest[$section] ?? null) ? $this->manifest[$section] : []);
        }

        $namespaces = array_keys(array_filter($namespaces, fn (array $paths, string $namespace): bool => ! isset($projectNamespaces[$namespace]) || $this->ships($name, $paths), ARRAY_FILTER_USE_BOTH));
        $binaries = array_map(static fn (mixed $bin): string => basename(is_string($bin) ? $bin : ''), is_array($package['bin'] ?? null) ? $package['bin'] : []);
        $needles = array_filter([...$namespaces, ...array_map(static fn (string $namespace): string => str_replace('\\', '\\\\', $namespace), $namespaces), $name, ...$binaries], static fn (string $needle): bool => $needle !== '');
        $code = $this->code();

        if ($code === null) {
            return true;
        }

        return array_any(array_diff_key($code, array_flip($skipped)), static fn (string $source): bool => array_any($needles, static fn (string $needle): bool => str_contains($source, $needle)));
    }

    /**
     * @param  array<mixed>  $autoload
     * @return array<string, list<string>>  namespace => its paths
     */
    private function namespaces(array $autoload): array
    {
        $namespaces = [];

        foreach (['psr-4', 'psr-0'] as $standard) {
            foreach (is_array($autoload[$standard] ?? null) ? $autoload[$standard] : [] as $namespace => $paths) {
                $namespace = rtrim((string) $namespace, '\\');
                $namespaces[$namespace] = [...$namespaces[$namespace] ?? [], ...array_values(array_filter(is_array($paths) ? $paths : [$paths], is_string(...)))];
            }
        }

        return $namespaces;
    }

    /**
     * True when the installed package has one of the paths, and also when the package is not
     * installed, so the answer is unknown. The installed version stands for both sides of the
     * lock: a `vendor/` that is behind the lock can drop a namespace the new version ships.
     *
     * @param  list<string>  $paths
     */
    private function ships(string $name, array $paths): bool
    {
        $config = is_array($this->manifest['config'] ?? null) ? $this->manifest['config'] : [];
        $directory = $this->projectRoot . '/' . trim(is_string($config['vendor-dir'] ?? null) ? $config['vendor-dir'] : 'vendor', '/') . '/' . $name;

        return ! is_dir($directory) || array_any($paths, static fn (string $path): bool => file_exists($directory . '/' . trim($path, '/')));
    }

    /**
     * True when a project file names a tool, as its namespace or its binary does, or runs Composer
     * while a root Composer script runs the tool. A PHP comment, a docblock tag such as
     * `@phpstan-type` included, does not count. Also true when a file cannot be read.
     *
     * Words, not spellings: an option, an alias, a nested script or a shell separator still
     * leaves the tool's name in the file, and Composer's name where a command starts. The quoted name or alias of a script
     * that runs the tool counts too, because `[$bin, 'lint']` names neither. Only the start of the
     * tool's name is bounded, so a wrapper such as `phpstan_wrapper` counts.
     */
    public function namesTool(string $tool): bool
    {
        $patterns = ['/(?<!\w)' . preg_quote($tool, '/') . '/i'];

        $running = $this->scriptsRunning($tool);

        if ($running !== []) {
            $patterns = [...$patterns, self::COMPOSER_COMMAND, ...array_map(static fn (string $script): string => '/[\'"]' . preg_quote($script, '/') . '[\'"]/', $running)];
        }

        return $this->matches($patterns);
    }

    /**
     * True when the code of a project file, its comments left out, matches one of the patterns, and
     * also when the scan cannot answer. A comment runs nothing: Laravel's own `artisan` names
     * Composer in one.
     *
     * @param  list<string>  $patterns
     * @param  list<string>  $skipped  project-relative files this question does not read
     */
    public function matches(array $patterns, array $skipped = []): bool
    {
        $code = $this->code();

        if ($code === null) {
            return true;
        }

        // A pattern that fails, such as on the backtrack limit, cannot answer, so it counts as a match.
        return array_any(array_diff_key($code, array_flip($skipped)), static fn (string $code): bool => array_any($patterns, static fn (string $pattern): bool => preg_match($pattern, $code) !== 0));
    }

    private function withoutComments(string $source): string
    {
        $tokens = array_filter(token_get_all($source), static fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true));

        return implode('', array_map(static fn (array|string $token): string => is_array($token) ? $token[1] : $token, $tokens));
    }

    /** @return array<string, string>|null */
    private function code(): ?array
    {
        $sources = $this->sources();

        if ($sources === null) {
            return null;
        }

        return $this->code ??= array_map($this->withoutComments(...), $sources);
    }

    /**
     * The source with the items of the `tooling_packages` list left empty. Only a literal list
     * counts, and only an item that is a string and nothing else: a class or a call stays.
     */
    private function withToolingListEmptied(string $source): string
    {
        $tokens = token_get_all($source);
        $significant = array_keys(array_filter($tokens, static fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $code = array_map(static fn (int $index): array|string => $tokens[$index], $significant);

        foreach (array_keys($code) as $position) {
            $start = $this->toolingListStart($code, $position);

            foreach ($start === null ? [] : $this->standaloneStrings($code, $start) as $item) {
                $tokens[$significant[$item]] = "''";
            }
        }

        return implode('', array_map(static fn (array|string $token): string => is_array($token) ? $token[1] : $token, $tokens));
    }

    /**
     * The position that opens the list (`[` or `array(`), or null when the key at `$position` is not
     * `tooling_packages` with a literal list value.
     *
     * @param  list<array{int, string, int}|string>  $code
     */
    private function toolingListStart(array $code, int $position): ?int
    {
        $key = $code[$position];
        $arrow = $code[$position + 1] ?? null;

        if (! $this->isString($key) || substr($key[1], 1, -1) !== self::TOOLING_KEY || ! is_array($arrow) || $arrow[0] !== T_DOUBLE_ARROW) {
            return null;
        }

        $open = $code[$position + 2] ?? null;

        if ($open === '[') {
            return $position + 2;
        }

        return is_array($open) && $open[0] === T_ARRAY && ($code[$position + 3] ?? null) === '(' ? $position + 3 : null;
    }

    /**
     * @param  list<array{int, string, int}|string>  $code
     * @return list<int>
     */
    private function standaloneStrings(array $code, int $start): array
    {
        $depth = 0;
        $items = [];

        for ($item = $start; $item < count($code); $item++) {
            $depth += match ($code[$item]) {
                '[', '(' => 1,
                ']', ')' => -1,
                default => 0,
            };

            if ($depth === 0) {
                break;
            }

            if ($depth === 1 && $this->isString($code[$item]) && in_array($code[$item - 1], ['[', '(', ','], true) && in_array($code[$item + 1] ?? null, [']', ')', ','], true)) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /** @phpstan-assert-if-true array{int, string, int} $token */
    private function isString(mixed $token): bool
    {
        return is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING;
    }

    /**
     * The project's own code, config and tests, or null when a file cannot be read or an autoload
     * path is the project root, which this cannot scan without reading `vendor/`.
     *
     * @return array<string, string>|null
     */
    private function sources(): ?array
    {
        if (! $this->read) {
            $this->read = true;
            $this->sources = $this->readSources();
        }

        return $this->sources;
    }

    /** @return array<string, string>|null */
    private function readSources(): ?array
    {
        $autoloadPaths = $this->autoloadPaths();

        if ($autoloadPaths === null) {
            return null;
        }

        $files = [];

        foreach ([...self::PROJECT_FILES, ...self::PROJECT_DIRECTORIES, ...$autoloadPaths] as $path) {
            $files = [...$files, ...$this->filesUnder("{$this->projectRoot}/{$path}")];
        }

        $sources = [];

        foreach (array_unique($files) as $file) {
            $path = substr($file, strlen($this->projectRoot) + 1);

            // On Unix a backslash is part of a file name: `bootstrap/cache\boot.php` is not in the cache.
            if (DIRECTORY_SEPARATOR === '\\') {
                $path = str_replace('\\', '/', $path);
            }

            if (str_starts_with($path, self::LARAVEL_CACHE)) {
                continue;
            }

            $source = file_get_contents($file);

            if ($source === false) {
                return null;
            }

            // Laravel loads richter's config in every test, so its code counts, but its list of
            // tooling packages loads nothing.
            $sources[$path] = $path === RichterConfig::FILE ? $this->withToolingListEmptied($source) : $source;
        }

        return $sources;
    }

    /** @return list<string> */
    private function filesUnder(string $path): array
    {
        if (is_file($path)) {
            return [$path];
        }

        if (! is_dir($path)) {
            return [];
        }

        $files = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && in_array(strtolower($file->getExtension()), self::SOURCE_EXTENSIONS, true)) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /**
     * The names and aliases of the root Composer scripts that run the tool, directly or through
     * another script. Any word of a command that names such a script counts, so `@lint`,
     * `composer -q lint` and `lint&&echo` all do; a wider match only keeps a veto.
     *
     * @return list<string>
     */
    private function scriptsRunning(string $tool): array
    {
        $scripts = is_array($this->manifest['scripts'] ?? null) ? $this->manifest['scripts'] : [];
        $aliases = is_array($this->manifest['scripts-aliases'] ?? null) ? $this->manifest['scripts-aliases'] : [];
        $words = [];

        foreach ($scripts as $script => $commands) {
            $words[(string) $script] = array_map(
                static fn (string $word): string => ltrim($word, '@'),
                explode(' ', preg_replace('/[\s;&|\'"()]+/', ' ', implode(' ', array_filter(is_array($commands) ? $commands : [$commands], is_string(...)))) ?? ''),
            );
        }

        $names = static fn (string $script): array => [$script, ...array_values(array_filter(is_array($aliases[$script] ?? null) ? $aliases[$script] : [], is_string(...)))];
        $running = array_keys(array_filter($words, static fn (array $commandWords): bool => array_any($commandWords, static fn (string $word): bool => stripos($word, $tool) !== false)));

        do {
            $known = array_merge(...array_map($names, array_map(strval(...), $running)));
            $more = array_keys(array_filter($words, static fn (array $commandWords, int|string $script): bool => ! in_array($script, $running, true) && array_intersect($commandWords, $known) !== [], ARRAY_FILTER_USE_BOTH));
            $running = [...$running, ...$more];
        } while ($more !== []);

        return array_merge(...array_map($names, array_map(strval(...), $running)));
    }

    /**
     * The paths the root manifest autoloads, or null when one is the project root.
     *
     * @return list<string>|null
     */
    private function autoloadPaths(): ?array
    {
        $paths = [];

        foreach (['autoload', 'autoload-dev'] as $section) {
            $autoload = is_array($this->manifest[$section] ?? null) ? $this->manifest[$section] : [];

            foreach (['psr-4', 'psr-0', 'classmap', 'files'] as $standard) {
                $entries = is_array($autoload[$standard] ?? null) ? $autoload[$standard] : [];

                array_walk_recursive($entries, static function (mixed $path) use (&$paths): void {
                    $paths[] = trim(is_string($path) ? $path : '', '/');
                });
            }
        }

        return array_any($paths, static fn (string $path): bool => in_array($path, ['', '.'], true)) ? null : $paths;
    }
}
