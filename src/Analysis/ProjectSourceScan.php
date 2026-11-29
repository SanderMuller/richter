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

    /** @var list<string>|null */
    private ?array $sources = null;

    private bool $read = false;

    /** @param  array<string, mixed>|null  $manifest  the project's `composer.json` */
    public function __construct(
        private readonly string $projectRoot,
        private readonly ?array $manifest,
    ) {}

    /**
     * True when a project file names one of the namespaces a package autoloads, and also when the
     * scan cannot answer: a file cannot be read, or the package maps the root namespace.
     *
     * @param  array<mixed>  $autoload  the package's `autoload` section
     */
    public function namesNamespaceOf(array $autoload): bool
    {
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

        $sources = $this->sources();

        if ($sources === null) {
            return true;
        }

        foreach ($sources as $source) {
            foreach ($namespaces as $namespace) {
                if (str_contains($source, $namespace) || str_contains($source, str_replace('\\', '\\\\', $namespace))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The project's own code, config and tests, or null when a file cannot be read or an autoload
     * path is the project root, which this cannot scan without reading `vendor/`.
     *
     * @return list<string>|null
     */
    private function sources(): ?array
    {
        if (! $this->read) {
            $this->read = true;
            $this->sources = $this->readSources();
        }

        return $this->sources;
    }

    /** @return list<string>|null */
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
            $source = file_get_contents($file);

            if ($source === false) {
                return null;
            }

            $sources[] = $source;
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
