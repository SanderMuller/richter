<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Closure;
use SanderMuller\Richter\Support\RichterConfig;

/**
 * A change to `composer.json` or `composer.lock` that no test process can see: it only touches dev
 * tooling that a test never loads, such as a Rector preset or a static-analysis extension.
 *
 * `composer.json` qualifies when nothing but `require-dev` changed and a lock is committed on both
 * sides: the lock decides what is installed. `composer.lock` qualifies when nothing but dev
 * packages changed, every changed dev package is known tooling, and none is loaded.
 *
 * Known tooling is a list, not a guess from what a package looks like: the framework loads a
 * package such as Faker through `class_exists()` and a driver name, which no scan of the project
 * finds. A tooling package still counts as loaded when Laravel discovers its service provider or
 * alias, when Composer's autoloader includes its files or a classmap, when Pest or Composer runs it
 * as a plugin, when the project's own code, config or tests name its namespace, its package name or
 * one of its binaries, or when a loaded package requires it. Every production package counts as loaded.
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

    /** Package types that only a static-analysis or refactoring run installs and loads. */
    private const array TOOLING_TYPES = ['phpstan-extension', 'rector-extension'];

    /**
     * Extension type => the tool's namespace. A test of the project's own rules runs the tool with
     * the project's config, which loads every installed extension, so naming the tool loads them.
     */
    private const array EXTENSION_HOSTS = ['phpstan-extension' => 'PHPStan\\', 'rector-extension' => 'Rector\\'];

    /**
     * PHPStan and Rector are not here: their autoloaded bootstrap file runs in every test process.
     * Neither is Pint, which maps the `App\` namespace.
     */
    private const array TOOLING_NAMES = ['friendsofphp/php-cs-fixer', 'squizlabs/php_codesniffer'];

    /**
     * @param  list<string>  $files  changed files no lane read
     * @param  Closure(string): ?string  $baseSource
     * @param  Closure(string): ?string  $headSource
     * @return list<string> the composer files among `$files` whose change no test can see
     */
    public static function inertFiles(array $files, Closure $baseSource, Closure $headSource, string $projectRoot): array
    {
        $inert = [];

        if (in_array(self::MANIFEST, $files, true) && $baseSource(self::LOCK) !== null && $headSource(self::LOCK) !== null && self::manifestChangesOnlyDevRequirements($baseSource(self::MANIFEST), $headSource(self::MANIFEST))) {
            $inert[] = self::MANIFEST;
        }

        if (in_array(self::LOCK, $files, true) && self::lockChangesOnlyUnloadedDevPackages($baseSource(self::LOCK), $headSource(self::LOCK), $headSource(self::MANIFEST), $projectRoot, RichterConfig::toolingPackages())) {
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

    /** @param  list<string>  $toolingPackages  dev packages the project declares tooling, on top of the built-in list */
    public static function lockChangesOnlyUnloadedDevPackages(?string $base, ?string $head, ?string $manifest, string $projectRoot, array $toolingPackages = []): bool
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

        if (! array_all($changed, static fn (string $name): bool => self::isTooling($name, $devAfter[$name] ?? $devBefore[$name] ?? [], $toolingPackages))) {
            return false;
        }

        $all = [...self::packages($before, 'packages'), ...self::packages($after, 'packages'), ...$devBefore];
        $sides = [$devBefore, $devAfter];
        $loaded = array_keys([...self::packages($before, 'packages'), ...self::packages($after, 'packages')]);
        $rootManifest = self::decode($manifest);
        $undiscovered = self::undiscovered($rootManifest);
        $scan = new ProjectSourceScan($projectRoot, $rootManifest);

        foreach ($sides as $side) {
            foreach ($side as $name => $package) {
                if (self::isLoaded($name, $package, $undiscovered, $scan)) {
                    $loaded[] = $name;
                }
            }
        }

        $reachable = self::reachable($loaded, [$all, $devAfter]);

        return ! array_any($changed, static fn (string $name): bool => isset($reachable[$name]));
    }

    /**
     * @param  array<string, mixed>  $package
     * @param  list<string>  $toolingPackages
     */
    private static function isTooling(string $name, array $package, array $toolingPackages): bool
    {
        return in_array($package['type'] ?? null, self::TOOLING_TYPES, true)
            || in_array($name, self::TOOLING_NAMES, true)
            || in_array($name, $toolingPackages, true);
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
     */
    private static function isLoaded(string $name, array $package, array|true $undiscovered, ProjectSourceScan $scan): bool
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
            || $scan->namesPackage($name, $package)
            || (is_string($package['type'] ?? null) && isset(self::EXTENSION_HOSTS[$package['type']]) && $scan->namesNamespace(self::EXTENSION_HOSTS[$package['type']]));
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
