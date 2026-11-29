<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Closure;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A change to `composer.json` or `composer.lock` that no test process can see: it only touches dev
 * packages that a test never loads, such as a Rector preset or a static-analysis extension.
 *
 * `composer.json` qualifies when nothing but `require-dev` changed: the lock decides what is
 * installed. `composer.lock` qualifies when nothing but dev packages changed, and no changed dev
 * package is loaded. A dev package is loaded when Laravel discovers its service provider or alias,
 * when Composer's autoloader includes its files or a classmap, when Pest or Composer runs it as a
 * plugin, when it runs the tests (paratest), when the project's own code, config or tests name its
 * namespace, or when a loaded package requires it. Every production package counts as loaded.
 *
 * Anything this cannot read answers "not inert", so the caller keeps its veto.
 *
 * @internal
 */
final class DevOnlyDependencyChange
{
    private const string MANIFEST = 'composer.json';

    private const string LOCK = 'composer.lock';

    /** Lock keys that change with the dev packages and say nothing about what a test loads. */
    private const array DEV_LOCK_KEYS = ['packages-dev', 'content-hash', '_readme', 'stability-flags', 'platform-dev'];

    /** Dev packages that run the tests themselves, so their code is in every test process. */
    private const array RUNNERS = ['brianium/paratest'];

    /** Where the project names a class a test can load. */
    private const array PROJECT_DIRECTORIES = ['app', 'bootstrap', 'config', 'database', 'routes', 'tests', 'resources/views'];

    private const array PROJECT_FILES = ['phpunit.xml', 'phpunit.xml.dist', 'artisan'];

    /**
     * @param  list<string>  $files  changed files no lane read
     * @param  Closure(string): ?string  $baseSource
     * @param  Closure(string): ?string  $headSource
     * @return list<string> the composer files among `$files` whose change no test can see
     */
    public static function inertFiles(array $files, Closure $baseSource, Closure $headSource, string $projectRoot): array
    {
        $inert = [];

        if (in_array(self::MANIFEST, $files, true) && self::manifestChangesOnlyDevRequirements($baseSource(self::MANIFEST), $headSource(self::MANIFEST))) {
            $inert[] = self::MANIFEST;
        }

        if (in_array(self::LOCK, $files, true) && self::lockChangesOnlyUnloadedDevPackages($baseSource(self::LOCK), $headSource(self::LOCK), $headSource(self::MANIFEST), $projectRoot)) {
            $inert[] = self::LOCK;
        }

        return $inert;
    }

    public static function manifestChangesOnlyDevRequirements(?string $base, ?string $head): bool
    {
        $before = self::decode($base);
        $after = self::decode($head);

        if ($before === null || $after === null) {
            return false;
        }

        unset($before['require-dev'], $after['require-dev']);

        return self::canonical($before) === self::canonical($after);
    }

    public static function lockChangesOnlyUnloadedDevPackages(?string $base, ?string $head, ?string $manifest, string $projectRoot): bool
    {
        $before = self::decode($base);
        $after = self::decode($head);

        if ($before === null || $after === null || ! self::onlyDevKeysDiffer($before, $after)) {
            return false;
        }

        $devBefore = self::packages($before, 'packages-dev');
        $devAfter = self::packages($after, 'packages-dev');
        $changed = array_values(array_filter(
            array_unique([...array_keys($devBefore), ...array_keys($devAfter)]),
            static fn (string $name): bool => self::canonical($devBefore[$name] ?? null) !== self::canonical($devAfter[$name] ?? null),
        ));

        if ($changed === []) {
            return true;
        }

        $all = [...self::packages($before, 'packages'), ...self::packages($after, 'packages'), ...$devBefore];
        $sides = [$devBefore, $devAfter];
        $loaded = array_keys([...self::packages($before, 'packages'), ...self::packages($after, 'packages')]);
        $undiscovered = self::undiscovered(self::decode($manifest));
        $sources = null;
        $projectSources = static function () use (&$sources, $projectRoot): array {
            return $sources ??= self::projectSources($projectRoot);
        };

        foreach ($sides as $side) {
            foreach ($side as $name => $package) {
                if (self::isLoaded($name, $package, $undiscovered, $projectSources)) {
                    $loaded[] = $name;
                }
            }
        }

        $reachable = self::reachable($loaded, [$all, $devAfter]);

        return ! array_any($changed, static fn (string $name): bool => isset($reachable[$name]));
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private static function onlyDevKeysDiffer(array $before, array $after): bool
    {
        return array_all(array_unique([...array_keys($before), ...array_keys($after)]), static fn (string $key): bool => in_array($key, self::DEV_LOCK_KEYS, true) || self::canonical($before[$key] ?? null) === self::canonical($after[$key] ?? null));
    }

    /**
     * @param  array<string, mixed>  $package
     * @param  list<string>|true  $undiscovered  packages whose provider Laravel does not discover, or true for all
     * @param  Closure(): list<string>  $projectSources
     */
    private static function isLoaded(string $name, array $package, array|true $undiscovered, Closure $projectSources): bool
    {
        $autoload = is_array($package['autoload'] ?? null) ? $package['autoload'] : [];
        $extra = is_array($package['extra'] ?? null) ? $package['extra'] : [];
        $laravel = is_array($extra['laravel'] ?? null) ? $extra['laravel'] : [];
        $discovered = ($laravel['providers'] ?? []) !== [] || ($laravel['aliases'] ?? []) !== [];

        return ($discovered && $undiscovered !== true && ! in_array($name, $undiscovered, true))
            || ($autoload['files'] ?? []) !== []
            || isset($autoload['classmap'])
            || isset($extra['pest'])
            || ($package['type'] ?? null) === 'composer-plugin'
            || in_array($name, self::RUNNERS, true)
            || self::projectNamesNamespaceOf($autoload, $projectSources);
    }

    /**
     * @param  array<mixed>  $autoload
     * @param  Closure(): list<string>  $projectSources
     */
    private static function projectNamesNamespaceOf(array $autoload, Closure $projectSources): bool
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

        foreach ($projectSources() as $source) {
            foreach ($namespaces as $namespace) {
                if (str_contains($source, $namespace) || str_contains($source, str_replace('\\', '\\\\', $namespace))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The project's own code, config and tests.
     *
     * @return list<string>
     */
    private static function projectSources(string $projectRoot): array
    {
        $sources = [];

        foreach (self::PROJECT_FILES as $file) {
            $source = is_file("{$projectRoot}/{$file}") ? file_get_contents("{$projectRoot}/{$file}") : false;
            $sources[] = $source === false ? '' : $source;
        }

        foreach (self::PROJECT_DIRECTORIES as $directory) {
            if (! is_dir("{$projectRoot}/{$directory}")) {
                continue;
            }

            /** @var SplFileInfo $file */
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$projectRoot}/{$directory}", RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                $source = $file->isFile() ? file_get_contents($file->getPathname()) : false;
                $sources[] = $source === false ? '' : $source;
            }
        }

        return $sources;
    }

    /**
     * Every package a loaded package requires, directly or through another, including a package
     * that provides or replaces a name one requires.
     *
     * @param  list<string>  $loaded
     * @param  list<array<string, array<string, mixed>>>  $indexes
     * @return array<string, true>
     */
    private static function reachable(array $loaded, array $indexes): array
    {
        $providers = self::providersOfVirtualNames($indexes);
        $reached = [];
        $stack = $loaded;

        while ($stack !== []) {
            $name = array_pop($stack);

            if (isset($reached[$name])) {
                continue;
            }

            $reached[$name] = true;
            $stack = [...$stack, ...$providers[$name] ?? []];

            foreach ($indexes as $index) {
                $stack = [...$stack, ...array_map(strval(...), array_keys(is_array($index[$name]['require'] ?? null) ? $index[$name]['require'] : []))];
            }
        }

        return $reached;
    }

    /**
     * A name a package provides or replaces => the packages that do.
     *
     * @param  list<array<string, array<string, mixed>>>  $indexes
     * @return array<string, list<string>>
     */
    private static function providersOfVirtualNames(array $indexes): array
    {
        $providers = [];

        foreach ($indexes as $index) {
            foreach ($index as $name => $package) {
                $virtual = [...array_keys(is_array($package['provide'] ?? null) ? $package['provide'] : []), ...array_keys(is_array($package['replace'] ?? null) ? $package['replace'] : [])];

                foreach ($virtual as $alias) {
                    $providers[(string) $alias][] = $name;
                }
            }
        }

        return $providers;
    }

    /**
     * @param  array<string, mixed>|null  $manifest
     * @return list<string>|true
     */
    private static function undiscovered(?array $manifest): array|true
    {
        $extra = is_array($manifest['extra'] ?? null) ? $manifest['extra'] : [];
        $laravel = is_array($extra['laravel'] ?? null) ? $extra['laravel'] : [];
        $names = array_values(array_filter(is_array($laravel['dont-discover'] ?? null) ? $laravel['dont-discover'] : [], is_string(...)));

        return in_array('*', $names, true) ? true : $names;
    }

    /**
     * @param  array<string, mixed>  $lock
     * @return array<string, array<string, mixed>>
     */
    private static function packages(array $lock, string $key): array
    {
        $packages = [];

        foreach (is_array($lock[$key] ?? null) ? $lock[$key] : [] as $package) {
            if (is_array($package) && is_string($package['name'] ?? null)) {
                $packages[$package['name']] = array_filter($package, is_string(...), ARRAY_FILTER_USE_KEY);
            }
        }

        return $packages;
    }

    /** A value as JSON with every object's keys sorted, so key order does not count as a change. */
    private static function canonical(mixed $value): string
    {
        return (string) json_encode(self::sortedKeys($value));
    }

    private static function sortedKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sortedKeys(...), $value);
    }

    /** @return array<string, mixed>|null */
    private static function decode(?string $source): ?array
    {
        $decoded = $source === null ? null : json_decode($source, associative: true);

        if (! is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
