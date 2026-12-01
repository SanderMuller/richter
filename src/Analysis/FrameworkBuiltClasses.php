<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\AppNamespace;

/**
 * A changed class that the framework or a package can build, while no code richter reads reaches
 * the change. Laravel builds a child model when a query on its parent returns that row, and a package
 * builds an action that a provider registers by class name (`Fortify::createUsersUsing(...)`). No
 * edge leads to that code, so the tests that run it are not found, and a selection without them
 * must not be determinable.
 *
 * Only a file with seeds on its own class or members is checked: a route file's seeds are routes,
 * and it declares no class anything builds.
 *
 * The check is per changed file, over that file's seeds only, with the walk the selection uses.
 * That walk from fewer seeds reaches no more than the selection does, so a file counts as reached
 * only when the selection also has its tests.
 *
 * A class with an app ancestor chain that ends in no framework or package type, such as a plain
 * service, is not checked: code nothing reaches there is taken as unused.
 *
 * @internal
 */
final class FrameworkBuiltClasses
{
    private const int MAX_DEPTH = 6;

    /**
     * @param  array{coverage: array<string, 'analyzed'|'unresolved'>, seeds?: list<string>, entryPoints: list<string>, selectionOnlyEntryPoints?: list<string>, ...}  $result
     * @param  list<ChangedFileSymbols>  $changed
     * @return list<string>
     */
    public static function reasons(array $result, array $changed, TestReferenceIndex $tests, CodeGraph $graph): array
    {
        $files = [];
        // The entry points the selection asks the test index about. A node the per-file walk reaches
        // is one of them when the selection walk reached it too, which it does from more seeds.
        $entryPoints = array_flip([...$result['entryPoints'], ...$result['selectionOnlyEntryPoints'] ?? []]);

        foreach ($changed as $file) {
            if (($result['coverage'][$file->file] ?? null) !== 'analyzed' || $file->fqcn === '' || ! self::frameworkCanBuild($file->fqcn)) {
                continue;
            }

            $seeds = self::seedsOf($file, $result['seeds'] ?? [], $graph);

            if ($seeds !== [] && ! self::reachesATest($file->fqcn, $seeds, $entryPoints, $tests, $graph)) {
                $files[] = $file->file;
            }
        }

        if ($files === []) {
            return [];
        }

        return ['the framework or a package can build a changed class that no code richter reads reaches, so the tests that run it cannot be found: ' . implode(', ', $files)];
    }

    /**
     * The seeds on the file's own class and its members.
     *
     * @param  list<string>  $allSeeds
     * @return list<string>
     */
    private static function seedsOf(ChangedFileSymbols $file, array $allSeeds, CodeGraph $graph): array
    {
        $own = static fn (string $seed): bool => $seed === $file->fqcn || str_starts_with($seed, $file->fqcn . '::');

        return array_values(array_unique([
            ...array_filter($allSeeds, $own),
            ...array_filter($file->directSeeds, static fn (string $seed): bool => $own($seed) && $graph->hasNode($seed)),
        ]));
    }

    /**
     * @param  list<string>  $seeds
     * @param  array<string, int>  $entryPoints
     */
    private static function reachesATest(string $fqcn, array $seeds, array $entryPoints, TestReferenceIndex $tests, CodeGraph $graph): bool
    {
        $callers = $graph->callersOf($seeds, self::MAX_DEPTH, ImpactAnalyzer::SELECTION_EXCLUDED_EDGE_TYPES, ImpactAnalyzer::SELECTION_FREE_EDGE_TYPES);
        $classes = [$fqcn => true];

        foreach ([...$seeds, ...array_column($callers, 'node')] as $node) {
            $class = explode('::', $node, 2)[0];

            foreach (array_unique([$node, $class]) as $entryPoint) {
                if (isset($entryPoints[$entryPoint]) && TestReferenceIndex::runnableOnly($tests->testsSelecting($entryPoint) ?? []) !== []) {
                    return true;
                }
            }

            if (AppNamespace::isAppClass($class)) {
                $classes[$class] = true;
            }
        }

        return array_any(array_keys($classes), fn (string $class): bool => TestReferenceIndex::runnableOnly($tests->testsImporting($class)) !== []);
    }

    /**
     * Whether the class has a parent, an interface or a trait outside the app, read from source up
     * through its app ancestors: what the framework or a package builds is always such a type. Read
     * from the working tree, since the app classes need not be loadable. A class whose file cannot
     * be read counts, since nothing then says it is not one.
     *
     * @param  array<string, true>  $seen
     */
    private static function frameworkCanBuild(string $fqcn, array $seen = []): bool
    {
        if (isset($seen[$fqcn])) {
            return false;
        }

        $path = base_path('app/' . AppNamespace::relativePath($fqcn) . '.php');
        $class = is_file($path) ? self::classIn((string) file_get_contents($path), $fqcn) : null;

        if (! $class instanceof ClassLike) {
            return true;
        }

        return array_any(self::typesOf($class), fn (string $type) => ! AppNamespace::isInApp($type) || self::frameworkCanBuild($type, [...$seen, $fqcn => true]));
    }

    private static function classIn(string $source, string $fqcn): ?ClassLike
    {
        foreach (new NodeFinder()->findInstanceOf(AppFiles::parseResolved($source) ?? [], ClassLike::class) as $node) {
            if ($node->namespacedName?->toString() === $fqcn) {
                return $node;
            }
        }

        return null;
    }

    /** @return list<string> the parent, interfaces and traits the class-like names */
    private static function typesOf(ClassLike $class): array
    {
        $names = match (true) {
            $class instanceof Class_ => [...($class->extends instanceof Name ? [$class->extends] : []), ...$class->implements],
            $class instanceof Interface_ => $class->extends,
            $class instanceof Enum_ => $class->implements,
            default => [],
        };

        foreach ($class->getTraitUses() as $use) {
            array_push($names, ...$use->traits);
        }

        return array_values(array_map(AppFiles::resolveName(...), $names));
    }
}
