<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

use ReflectionClass;
use ReflectionMethod;
use SanderMuller\Richter\Tracers\ClassHierarchyTracer;
use SanderMuller\Richter\Tracers\ModelWrites;
use Throwable;

/**
 * App methods that package code calls: a method that overrides one a package parent declares, or that
 * implements a package interface. A global scope's `apply()`, a cast's `get()` and a template-method
 * override all run this way, so no app call site names them and a change to one reached nothing.
 *
 * The nearest thing the source shows is the object being built. Each such method gets a `hook` edge
 * from its class's `__construct` node, which the `constructs` edges of every `new X(...)` already
 * reach: the code that builds the object reaches the hooks the package runs on it.
 *
 * A package also calls `handle()` or `__invoke()` on an object that states no package type at all, as
 * a pipeline does in `->through([new CheckStock()])`. {@see builtEdges()} links those two names.
 *
 * The package side is read by reflection, because package source is not parsed.
 *
 * @internal
 */
final class FrameworkHooks
{
    /** From a static method that a class inherits to the constructor of that class, which the method can run. */
    public const string BUILDS_SELF = 'builds-self';

    /**
     * From a method that gives a class to a package or the container by name, to the constructor of the class.
     * From a view that names a class with `::class`, to the class node.
     */
    public const string NAMES_CLASS = 'names-class';

    /** The methods a package calls by convention, with no interface that declares them. */
    private const array BY_CONVENTION = ['handle', '__invoke'];

    /**
     * @param  array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>, abstract?: array<string, list<string>>}>  $inheritance
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function edges(array $inheritance): array
    {
        $edges = [];

        foreach ($inheritance as $fqcn => $record) {
            $declared = array_values(array_diff($record['declared'], ['__construct']));

            if ($declared === []) {
                continue;
            }

            foreach (array_intersect($declared, self::packageMethods($fqcn)) as $method) {
                $edges[] = ['source' => "{$fqcn}::__construct", 'target' => "{$fqcn}::{$method}", 'type' => 'hook'];
            }
        }

        return $edges;
    }

    /**
     * The edges, with the constructor that a static method runs when a class inherits the method: with
     * `new static()` in `make()` of a parent or a trait, `CountStep::make()` builds a `CountStep`. An edge
     * to the constructor of the trait itself goes, because no such object exists.
     *
     * @param  array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>, abstract?: array<string, list<string>>}>  $inheritance
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function inheritedConstructors(array $inheritance, array $edges): array
    {
        $building = [];

        foreach ($edges as $edge) {
            if ($edge['type'] === 'constructs' && $edge['target'] === strstr($edge['source'], '::', before_needle: true) . '::__construct') {
                $building[$edge['source']] = substr((string) strrchr($edge['source'], ':'), 1);
            }
        }

        $methods = array_flip($building);
        $calls = array_filter($edges, static fn (array $edge): bool => isset($methods[substr((string) strrchr($edge['target'], ':'), 1)]) || $edge['type'] === 'uses-trait' || $edge['type'] === 'declares');
        $edges = array_filter($edges, static fn (array $edge): bool => ! isset($building[$edge['source']]) || $edge['type'] !== 'constructs' || LoadableClass::exists(substr($edge['target'], 0, -strlen('::__construct'))));

        foreach ($building === [] ? [] : ClassHierarchyTracer::inheritedEdgesFor($inheritance, array_values($calls)) as $inherited) {
            if (isset($building[$inherited['target']]) && $inherited['type'] === 'inherits') {
                $edges[] = ['source' => $inherited['source'], 'target' => strstr($inherited['source'], '::', before_needle: true) . '::__construct', 'type' => self::BUILDS_SELF];
            }
        }

        return array_values($edges);
    }

    /**
     * For each class that app code builds with `new`, gives to a package by name, or writes as a pivot: the
     * methods a package calls by convention, and the package's methods that an app parent or a trait of the
     * class has. The target names the
     * built class, so {@see ClassHierarchyTracer::inheritedEdgesFor()} has to run after this to reach
     * the body of an inherited one.
     *
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function builtEdges(array $edges): array
    {
        $constructors = array_unique(array_column(array_filter($edges, static fn (array $edge): bool => str_ends_with($edge['target'], '::__construct') && in_array($edge['type'], ['constructs', self::BUILDS_SELF, self::NAMES_CLASS, ModelWrites::EDGE_TYPE], strict: true)), 'target'));
        $built = [];

        foreach ($constructors as $constructor) {
            $fqcn = substr($constructor, 0, -strlen('::__construct'));

            foreach (array_unique([...self::BY_CONVENTION, ...self::packageMethods($fqcn)]) as $method) {
                if ($method !== '__construct' && self::hasAppBody($fqcn, $method)) {
                    $built[] = ['source' => $constructor, 'target' => "{$fqcn}::{$method}", 'type' => 'hook'];
                }
            }
        }

        return $built;
    }

    /**
     * Without the {@see NAMES_CLASS} edges to a class that no other edge touches. Such an edge would be
     * the only sign of the class in the graph, and would hide that other code can name it where richter
     * does not read the name, such as in a property.
     *
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function withoutLoneNames(array $edges): array
    {
        $touched = [];

        foreach ($edges as $edge) {
            if ($edge['type'] !== self::NAMES_CLASS) {
                $touched[explode('::', $edge['source'], 2)[0]] = true;
                $touched[explode('::', $edge['target'], 2)[0]] = true;
            }
        }

        return array_values(array_filter($edges, static fn (array $edge): bool => $edge['type'] !== self::NAMES_CLASS || isset($touched[explode('::', $edge['target'], 2)[0]])));
    }

    /** Whether app code gives the class a method that a package calls by convention. */
    public static function runsByConvention(string $fqcn): bool
    {
        return array_any(self::BY_CONVENTION, static fn (string $method): bool => self::hasAppBody($fqcn, $method));
    }

    private static function hasAppBody(string $fqcn, string $method): bool
    {
        return LoadableClass::exists($fqcn) && method_exists($fqcn, $method) && AppNamespace::isInApp(new ReflectionMethod($fqcn, $method)->getDeclaringClass()->getName());
    }

    /**
     * The methods the class's package ancestors and package interfaces declare.
     *
     * @return list<string>
     */
    public static function packageMethods(string $fqcn): array
    {
        try {
            if (! class_exists($fqcn)) {
                return [];
            }

            $class = new ReflectionClass($fqcn);
            $types = [...$class->getInterfaces()];

            for ($parent = $class->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
                if (! AppNamespace::isInApp($parent->getName())) {
                    $types[] = $parent;

                    break;
                }
            }

            $methods = [];

            foreach ($types as $type) {
                if (AppNamespace::isInApp($type->getName())) {
                    continue;
                }

                foreach ($type->getMethods() as $method) {
                    if (! $method->isPrivate()) {
                        $methods[] = $method->getName();
                    }
                }
            }

            return array_values(array_unique($methods));
        } catch (Throwable) {
            return [];
        }
    }
}
