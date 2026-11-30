<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Whether the project's own code, config or tests name a package's namespace. The files are read
 * once, on the first question.
 *
 * @internal
 */
final class ProjectSourceScan
{
    /** The project files a namespace check reads; other files cannot name a class for PHP. */
    private const array SOURCE_EXTENSIONS = ['php', 'xml'];

    /** Where the project names a class a test can load. */
    private const array PROJECT_DIRECTORIES = ['app', 'bootstrap', 'config', 'database', 'routes', 'tests', 'resources/views'];

    private const array PROJECT_FILES = ['phpunit.xml', 'phpunit.xml.dist', 'artisan'];

    /** The caches Laravel builds: they name every discovered package and mirror the files read here. */
    private const string LARAVEL_CACHE = 'bootstrap/cache/';

    /** @var array<string, string>|null  project-relative path => source */
    private ?array $sources = null;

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
     * True when a project file names a tool: its namespace, written with single or doubled
     * backslashes, its binary, the tool as the start of a quoted command or after `composer exec`,
     * or a Composer script that runs it, by its name or an alias. Also true when a file cannot be
     * read.
     */
    public function namesTool(string $namespace, string $tool): bool
    {
        $needles = [$namespace, str_replace('\\', '\\\\', $namespace), "bin/{$tool}", "'{$tool}", "\"{$tool}", "exec {$tool}"];

        foreach ($this->scriptsRunning($tool) as $script) {
            $needles = [...$needles, "composer {$script}", "composer run {$script}", "composer run-script {$script}", "'{$script}'", "\"{$script}\""];
        }

        return $this->namesAny($needles);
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
     * The names and aliases of the root manifest's Composer scripts that run a tool, directly or
     * through another script.
     *
     * @return list<string>
     */
    private function scriptsRunning(string $tool): array
    {
        $scripts = is_array($this->manifest['scripts'] ?? null) ? $this->manifest['scripts'] : [];
        $aliases = is_array($this->manifest['scripts-aliases'] ?? null) ? $this->manifest['scripts-aliases'] : [];
        $running = [];

        foreach (array_map(strval(...), array_keys($scripts)) as $script) {
            if ($this->scriptRuns($scripts, $script, $tool, [])) {
                $running = [...$running, $script, ...array_values(array_filter(is_array($aliases[$script] ?? null) ? $aliases[$script] : [], is_string(...)))];
            }
        }

        return $running;
    }

    /**
     * Whether a script's commands name the tool, or name another script that does: `@lint`,
     * `@composer lint` and `composer run lint` all run `lint`. Any word that is a script name
     * counts, which can only keep a veto.
     *
     * @param  array<mixed>  $scripts
     * @param  list<string>  $seen
     */
    private function scriptRuns(array $scripts, string $script, string $tool, array $seen): bool
    {
        if (in_array($script, $seen, true)) {
            return false;
        }

        $commands = is_array($scripts[$script] ?? null) ? $scripts[$script] : [$scripts[$script] ?? null];

        return array_any($commands, fn (mixed $command): bool => is_string($command) && (str_contains($command, $tool)
            || array_any(explode(' ', preg_replace('/\s+/', ' ', ltrim($command, '@')) ?? ''), fn (string $word): bool => $word !== $script && isset($scripts[$word]) && $this->scriptRuns($scripts, $word, $tool, [...$seen, $script]))));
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
