<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Closure;
use PhpParser\Node\Expr\Include_;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;
use SanderMuller\Richter\Support\AppFiles;

/**
 * Which files an include reaches, and which changed files changed an include. An include can make
 * another file's functions available to code that never loads that file itself.
 *
 * @internal
 */
final class IncludedFiles
{
    /** The file Pest loads before it runs any test. */
    public const string PEST_FILE = 'tests/Pest.php';

    /** Whether Pest loads the file by itself, with no include to find: its code runs for every test. */
    public static function pestLoads(string $file): bool
    {
        return in_array($file, [self::PEST_FILE, 'tests/Helpers.php'], true) || str_starts_with($file, 'tests/Helpers/') || str_contains($file, '/Datasets/');
    }

    /** An include keyword. */
    public const string KEYWORD = '/\b(?:include|require)(?:_once)?\b/i';

    /**
     * The changed PHP files under `tests/` whose includes differ between the base and the head
     * revision, and those of them that lost an include, each with the include expressions it lost.
     * What a lost include loaded is in the base revision only, so a test that used it is not found
     * from the file as it is now. A revision that does not parse counts as a lost include, with no
     * expression to name.
     *
     * @param  array<string, string>  $files  file => its path in the base revision
     * @param  Closure(string): ?string  $baseSource  null when the file is new
     * @param  Closure(string): ?string  $headSource  null when the file is gone
     * @return array{changed: list<string>, removed: array<string, list<string>>}
     */
    public static function changesIn(array $files, Closure $baseSource, Closure $headSource): array
    {
        $changed = [];
        $removed = [];

        foreach ($files as $file => $basePath) {
            if (! str_starts_with($file, 'tests/') || ! str_ends_with($file, '.php')) {
                continue;
            }

            $base = self::includesOf($baseSource($basePath));
            $head = self::includesOf($headSource($file));

            if ($base === $head) {
                continue;
            }

            $changed[] = $file;

            if ($base === null || $head === null || array_diff($base, $head) !== [] || count($base) > count($head)) {
                $removed[$file] = $base === null || $head === null ? [] : self::lost($base, $head);
            }
        }

        return ['changed' => $changed, 'removed' => $removed];
    }

    /**
     * The base expressions the head does not keep, one for each copy: a file that loaded the same
     * file twice and now loads it once lost one of them.
     *
     * @param  list<string>  $base
     * @param  list<string>  $head
     * @return list<string>
     */
    private static function lost(array $base, array $head): array
    {
        $lost = [];

        foreach ($base as $include) {
            $kept = array_search($include, $head, true);

            if ($kept === false) {
                $lost[] = $include;
            } else {
                unset($head[$kept]);
            }
        }

        return $lost;
    }

    /**
     * Every include expression of a source as printed code, in source order: two included files
     * can declare the same guarded function, and the first one loaded wins. An empty list for a
     * missing file, null for one that does not parse.
     *
     * @return list<string>|null
     */
    private static function includesOf(?string $source): ?array
    {
        if ($source === null) {
            return [];
        }

        $statements = AppFiles::parse($source);

        if ($statements === null) {
            return null;
        }

        $printer = new Standard();

        return array_values(array_map($printer->prettyPrintExpr(...), new NodeFinder()->findInstanceOf($statements, Include_::class)));
    }

    /**
     * The files that `tests/Pest.php` or a runnable test other than the given files loads, directly
     * or through another include. Pest loads every test file before it runs one.
     *
     * @param  array<string, list<string>>  $includesOf  file => the files it includes
     * @param  list<string>  $files
     * @return list<string>
     */
    public static function loadedWithout(array $includesOf, array $files): array
    {
        $loaders = array_filter(
            array_keys($includesOf),
            static fn (string $file): bool => ! in_array($file, $files, true) && ($file === self::PEST_FILE || TestReferenceIndex::runnableOnly([$file]) !== []),
        );

        return self::reachedFrom($includesOf, array_values($loaders));
    }

    /**
     * Whether one of the given files declares a name, a function or a constant, that another file
     * declares as well.
     *
     * @param  array<string, list<string>>  $namesIn  file => the names it declares
     * @param  list<string>  $files
     */
    public static function declaresANameTwice(array $namesIn, array $files): bool
    {
        $declarers = [];

        foreach ($namesIn as $file => $names) {
            foreach ($names as $name) {
                $declarers[$name][$file] = true;
            }
        }

        return array_any($files, static fn (string $file): bool => array_any(
            $namesIn[$file] ?? [],
            static fn (string $name): bool => count($declarers[$name]) > 1,
        ));
    }

    /**
     * The files the given ones include, directly or through another include.
     *
     * @param  array<string, list<string>>  $includesOf  file => the files it includes
     * @param  list<string>  $files
     * @return list<string>
     */
    public static function reachedFrom(array $includesOf, array $files): array
    {
        $found = [];
        $pending = $files;

        while ($pending !== []) {
            foreach ($includesOf[array_shift($pending)] ?? [] as $included) {
                if (! isset($found[$included]) && ! in_array($included, $files, true)) {
                    $found[$included] = true;
                    $pending[] = $included;
                }
            }
        }

        return array_keys($found);
    }
}
