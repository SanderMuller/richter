<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\FrameworkHooks;
use SanderMuller\Richter\Support\ParentClasses;
use SanderMuller\Richter\Support\RelationMethods;
use SanderMuller\Richter\Tracers\ModelWrites;
use SanderMuller\Richter\Tracers\ViewClassUse;

/**
 * A changed class that the framework or a package can run, while richter cannot find the tests that
 * run it. Laravel builds a child model when a query on its parent returns that row, and no edge leads
 * to that code. A selection without those tests must not be determinable.
 *
 * Only a file with seeds on its own class or members is checked: a route file's seeds are routes,
 * and it declares no class anything builds. The check is per changed file, over that file's seeds
 * only, with the walk the selection uses, so a reached file in the same diff does not hide it.
 *
 * Any reach of such a class lifts the veto: an entry point, tested or not, or a test that imports a class on the way
 * and uses a member of it that is on the way ({@see ReachedMembers}). Code that is reached and
 * untested runs in no test. That is narrower than the import axis: a test that only names the model's
 * factory, or only uses a support file, does not lift the veto. The cost of that rule is a class that
 * is reached one way and also built unseen, such as a child model with its own unit test: the unseen
 * way stays unselected.
 *
 * Only an entry point lifts the veto for a class that a service provider gives to a package
 * ({@see ClassesGivenToPackages}), for its parents, and for code that it calls. A unit test of the class
 * says nothing about the places where the package runs it. A plain class in a namespace such as
 * `App\Livewire` is no entry point there.
 *
 * A service provider that the diff changes is not checked: {@see UntracedFiles} gives its reason,
 * whether anything reaches it or not.
 *
 * A class with an app ancestor chain that ends in no framework or package type, such as a plain
 * service, is checked only for a class that a provider gives away. Other code that nothing reaches is
 * taken as unused.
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
    public static function reasons(array $result, array $changed, TestReferenceIndex $tests, CodeGraph $graph, UntracedUses $uses): array
    {
        $files = [];
        $given = [];
        $allGiven = ClassesGivenToPackages::in(base_path());
        // The entry points the selection asks the test index about. A node the per-file walk reaches
        // is one of them when the selection walk reached it too, which it does from more seeds.
        $entryPoints = array_flip([...$result['entryPoints'], ...$result['selectionOnlyEntryPoints'] ?? []]);

        $groups = new MiddlewareGroupFindings($graph);

        foreach ($changed as $file) {
            if (($result['coverage'][$file->file] ?? null) !== 'analyzed' || $file->fqcn === '' || $file->isServiceProvider) {
                continue;
            }

            $seeds = self::seedsOf($file, $result['seeds'] ?? [], $graph);

            if ($seeds === []) {
                continue;
            }

            $nodes = self::reaching($file, $seeds, $graph);
            $classes = self::classesOf($nodes);
            // No edge leads from a class to a child of it that nothing else touches.
            $through = array_find([...$classes, ...ParentClasses::descendantsOf($classes, $graph->parentClasses())], static fn (string $class): bool => isset($allGiven[$class]));
            // The namespace of a class can make it an entry point, but a package can also run that class.
            $counted = $through === null ? $entryPoints : array_filter($entryPoints, static fn (string $entryPoint): bool => self::isEntryPointNode($entryPoint) || ClassesGivenToPackages::isFollowed($entryPoint), ARRAY_FILTER_USE_KEY);
            $entered = self::hasEntryPoint($nodes, $counted, $groups);

            if (! $entered && $through !== null) {
                $given[] = $file->file . ($through === $file->fqcn ? '' : " (through {$through})");
            } elseif (! $entered && ! self::isTested($file, $nodes, $tests, $graph, $uses) && self::frameworkCanBuild($file->fqcn) && ! self::appBuilds($file->fqcn, $graph)) {
                $files[] = $file->file;
            }
        }

        return array_values(array_filter([
            $files === [] ? null : 'the framework or a package can build a changed class that reaches no entry point and no test, so the tests that run it cannot be found: ' . implode(', ', $files),
            $given === [] ? null : 'a service provider gives a package a class that runs the change, so the tests that run it cannot be found: ' . implode(', ', $given),
        ]));
    }

    /**
     * Whether the only edges of the class say that it names other classes, as a list of steps does. That
     * says nothing about who runs the class, so it gives the class no place in the graph.
     *
     * @param  list<string>  $nodes  the class and its members
     */
    public static function onlyNameOthers(array $nodes, CodeGraph $graph): bool
    {
        $edges = array_merge(...array_map(static fn (string $node): array => [...$graph->edgesFrom($node), ...$graph->edgesTo($node)], $nodes));

        return array_values(array_unique(array_diff(array_column($edges, 'via'), ['declares']))) === [FrameworkHooks::NAMES_CLASS];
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
     * @return list<string>
     */
    private static function reaching(ChangedFileSymbols $file, array $seeds, CodeGraph $graph): array
    {
        $callers = $graph->callersOf($seeds, self::MAX_DEPTH, [...ImpactAnalyzer::SELECTION_EXCLUDED_EDGE_TYPES, ...self::partialEdgeTypes($file->fqcn, $graph)], ImpactAnalyzer::SELECTION_FREE_EDGE_TYPES);

        return [...$seeds, ...array_column($callers, 'node')];
    }

    /**
     * @param  list<string>  $nodes
     * @return list<string>
     */
    private static function classesOf(array $nodes): array
    {
        return array_values(array_unique(array_map(static fn (string $node): string => explode('::', $node, 2)[0], $nodes)));
    }

    /**
     * Whether one of the nodes is an entry point, tested or not. Reached code with no test runs in no test.
     *
     * @param  list<string>  $nodes
     * @param  array<string, int>  $entryPoints
     */
    private static function hasEntryPoint(array $nodes, array $entryPoints, MiddlewareGroupFindings $groups): bool
    {
        // A middleware that a group runs reaches the group's routes, with no edge for membership.
        return $groups->routesRunning($nodes) !== []
            || $groups->groupsRunning($nodes) !== []
            || array_any([...$nodes, ...self::classesOf($nodes)], static fn (string $node): bool => isset($entryPoints[$node]) || self::isEntryPointNode($node));
    }

    /** @param  list<string>  $nodes */
    private static function isTested(ChangedFileSymbols $file, array $nodes, TestReferenceIndex $tests, CodeGraph $graph, UntracedUses $uses): bool
    {
        $reached = new ReachedMembers($nodes, $graph, [$file], $uses);
        $classes = array_unique([$file->fqcn, ...array_filter(self::classesOf($nodes), AppNamespace::isAppClass(...)), ...$reached->modelsQuerying($graph)]);

        return array_any($classes, static function (string $class) use ($tests, $reached): bool {
            $importing = TestReferenceIndex::runnableOnly($tests->testsImporting($class));
            $names = $reached->namesFor($class);

            return ($names === null ? $importing : $tests->testsMentioning($importing, $names)) !== [];
        });
    }

    /**
     * The edge types that show one way to the class while others can stay unseen, so they lift no veto.
     *
     * - `builds-self`: a call of an inherited `Thing::make()` says nothing about `Thing::collection()`.
     * - `names-class`: `[CheckStock::class]` in one place says nothing about where else a package gets the name.
     * - `view-uses-class`: a view that renders a component says nothing about a test or a mail that renders it.
     * - `model-write` to a pivot class: `$member->pivot->update()` names no relation, and is not found.
     * - `hook` to a class with a child that no app code builds: `new PostResource()` says nothing about
     *   the `CommentResource` that `CommentResource::collection()` builds.
     *
     * @return list<string>
     */
    private static function partialEdgeTypes(string $fqcn, CodeGraph $graph): array
    {
        $children = ParentClasses::descendantsOf([$fqcn], $graph->parentClasses());
        $isUnbuilt = static fn (string $child): bool => ! self::appBuilds($child, $graph) && (! self::classAt($child) instanceof Class_ || ! self::classAt($child)->isAbstract());

        return [
            FrameworkHooks::BUILDS_SELF,
            ...ViewClassUse::ONE_USE,
            ...RelationMethods::isPivot($fqcn) ? [ModelWrites::EDGE_TYPE] : [],
            ...array_any($children, $isUnbuilt) ? ['hook'] : [],
        ];
    }

    private static function isEntryPointNode(string $node): bool
    {
        return array_any(ImpactAnalyzer::ENTRY_POINT_PREFIXES, static fn (string $prefix): bool => str_starts_with($node, $prefix));
    }

    /**
     * Whether app code outside the class builds it: `new X` anywhere, or a static call to a method
     * the class declares, such as a named constructor. Then the framework is not its only builder.
     * A static call to an inherited framework method (`Post::query()`) does not count: nearly every
     * model has one, and it shows nothing about the instances a parent query or a route builds.
     */
    private static function appBuilds(string $fqcn, CodeGraph $graph): bool
    {
        $declared = array_map(
            static fn (ClassMethod $method): string => $method->name->toString(),
            self::classAt($fqcn)?->getMethods() ?? [],
        );

        foreach (array_unique(['__construct', ...$declared]) as $member) {
            $via = $member === '__construct' ? 'constructs' : 'static-call';

            foreach ($graph->callersOf(["{$fqcn}::{$member}"], 1) as $hop) {
                if ($hop['via'] === $via && explode('::', $hop['node'], 2)[0] !== $fqcn) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the class has a parent, an interface or a trait outside the app, read from source up
     * through its app ancestors. That is the shape of a model, a package contract or a package
     * trait. A framework-built class with no such type, such as a plain listener, is not caught. Read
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

        $class = self::classAt($fqcn);

        if (! $class instanceof ClassLike) {
            return true;
        }

        return array_any(AppFiles::inheritsFrom($class), static fn (string $type) => ! AppNamespace::isInApp($type) || self::frameworkCanBuild($type, [...$seen, $fqcn => true]));
    }

    /** The class-like as the working tree declares it. */
    private static function classAt(string $fqcn): ?ClassLike
    {
        $path = base_path('app/' . AppNamespace::relativePath($fqcn) . '.php');

        return is_file($path) ? self::classIn((string) file_get_contents($path), $fqcn) : null;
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
}
