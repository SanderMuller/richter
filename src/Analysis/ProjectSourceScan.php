<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Whether the project's own code, config or tests name a package or a tool. The files are read
 * once, on the first question.
 *
 * @internal
 */
final class ProjectSourceScan
{
    /** The files the scan reads in a directory: PHP code, PHPUnit's `.phpt` tests and XML config. A named file is read whatever its extension. */
    private const array SOURCE_EXTENSIONS = ['php', 'phpt', 'xml'];

    /** Where the project names a class a test can load. */
    private const array PROJECT_DIRECTORIES = ['app', 'bootstrap', 'config', 'database', 'routes', 'tests', 'resources/views'];

    private const array PROJECT_FILES = ['phpunit.xml', 'phpunit.xml.dist', 'phpunit.dist.xml', 'artisan'];

    /**
     * `composer` as a command, `composer.phar` and `COMPOSER_BINARY` included, not as
     * `composer.json`, `composer.lock` or a `vendor/composer/` path.
     */
    private const string COMPOSER_COMMAND = '/(?<![\\w.-])composer(?!\\.(?:json|lock)\\b|[a-z0-9\\/-])/i';

    /** The caches Laravel builds: they name every discovered package and mirror the files read here. */
    private const string LARAVEL_CACHE = 'bootstrap/cache/';

    /** @var array<string, string>|null  project-relative path => source */
    private ?array $sources = null;

    /** @var list<string>|null each source with its comments left out */
    private ?array $code = null;

    private bool $read = false;

    /** @param  array<string, mixed>|null  $manifest  the project's `composer.json` */
    public function __construct(
        private readonly string $projectRoot,
        private readonly ?array $manifest,
    ) {}

    /**
     * True when a project file names a package: one of the namespaces it autoloads, its package
     * name (which a `vendor/` path to it contains), or one of its binaries, which a test can run.
     * Also true when the scan cannot answer: a file cannot be read, or the package maps the root
     * namespace.
     *
     * @param  array<string, mixed>  $package  the package's lock entry
     * @param  list<string>  $skipped  project-relative files this question does not read
     */
    public function namesPackage(string $name, array $package, array $skipped = []): bool
    {
        $autoload = is_array($package['autoload'] ?? null) ? $package['autoload'] : [];
        $namespaces = [];

        foreach (['psr-4', 'psr-0'] as $standard) {
            foreach (array_keys(is_array($autoload[$standard] ?? null) ? $autoload[$standard] : []) as $namespace) {
                $namespaces[] = rtrim((string) $namespace, '\\');
            }
        }

        // A package that maps the root namespace can define any class.
        if (in_array('', $namespaces, true)) {
            return true;
        }

        $binaries = array_map(static fn (mixed $bin): string => basename(is_string($bin) ? $bin : ''), is_array($package['bin'] ?? null) ? $package['bin'] : []);

        return $this->namesAny([...$namespaces, ...array_map(static fn (string $namespace): string => str_replace('\\', '\\\\', $namespace), $namespaces), $name, ...$binaries], $skipped);
    }

    /**
     * True when a project file names a tool at the start of a word, as its namespace or its binary does, or runs
     * Composer while a root Composer script runs the tool. A comment, a docblock tag such as
     * `@phpstan-type` included, does not count. Also true when a file cannot be read.
     *
     * The name, not a spelling: an option, an alias, a nested script or a shell separator still
     * leaves the tool's name or Composer's name in the file. The quoted name or alias of a script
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

        return $this->matchesAny($patterns);
    }

    /**
     * True when a project file contains one of the needles, and also when a file cannot be read.
     *
     * @param  array<string>  $needles
     * @param  list<string>  $skipped  project-relative files this question does not read
     */
    public function namesAny(array $needles, array $skipped = []): bool
    {
        $sources = $this->sources();

        if ($sources === null) {
            return true;
        }

        $needles = array_filter($needles, static fn (string $needle): bool => $needle !== '');

        return array_any(array_diff_key($sources, array_flip($skipped)), static fn (string $source): bool => array_any($needles, static fn (string $needle): bool => str_contains($source, $needle)));
    }

    /**
     * True when the code of a project file, its comments left out, matches one of the patterns, and
     * also when a file cannot be read. A comment runs nothing: Laravel's own `artisan` names
     * Composer in one.
     *
     * @param  list<string>  $patterns
     */
    private function matchesAny(array $patterns): bool
    {
        $sources = $this->sources();

        if ($sources === null) {
            return true;
        }

        $this->code ??= array_values(array_map($this->withoutComments(...), $sources));

        return array_any($this->code, static fn (string $code): bool => array_any($patterns, static fn (string $pattern): bool => preg_match($pattern, $code) === 1));
    }

    private function withoutComments(string $source): string
    {
        $tokens = array_filter(token_get_all($source), static fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true));

        return implode('', array_map(static fn (array|string $token): string => is_array($token) ? $token[1] : $token, $tokens));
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

            // Only Windows separates paths with a backslash. On Unix it is part of a file name, so
            // `bootstrap/cache\boot.php` sits in bootstrap/ and must not match the cache skip.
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

            $sources[$path] = $source;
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
