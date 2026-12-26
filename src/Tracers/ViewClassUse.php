<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use ReflectionClass;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\FrameworkHooks;
use SanderMuller\Richter\Support\LoadableClass;

/**
 * What a view links when it holds an object of a class: the class node, which every change to a member
 * reaches, and each method that the class inherits from an app parent, whose body is in another file. A
 * trait needs no link here: a `uses-trait` edge leads from it to the class node.
 *
 * The type is separate from `constructs` and `references`, because a view shows one use of the class. A
 * test can render the same component from a string, and a package can build the same resource elsewhere,
 * so the edge does not settle where a class runs that the framework can build.
 *
 * @internal
 */
final class ViewClassUse
{
    public const string EDGE_TYPE = 'view-uses-class';

    /** The types that show one use of a class and say nothing about the others. */
    public const array ONE_USE = [self::EDGE_TYPE, FrameworkHooks::NAMES_CLASS];

    /**
     * @param  class-string  $class
     * @return list<array{target: string, type: string}>
     */
    public static function references(string $class, string $type = self::EDGE_TYPE): array
    {
        $references = [['target' => $class, 'type' => $type]];

        foreach (new ReflectionClass($class)->getMethods() as $method) {
            $declaring = $method->getDeclaringClass()->getName();

            if ($declaring !== $class && AppNamespace::isInApp($declaring)) {
                $references[] = ['target' => "{$class}::{$method->getName()}", 'type' => $type];
            }
        }

        return $references;
    }

    /**
     * Whether views alone use the class, and richter sees no code that renders one of them. A mail, a package
     * or a test can render that view, so the uses that richter sees are not all.
     */
    public static function isOnlyIn(string $class, CodeGraph $graph): bool
    {
        $nodes = array_filter($graph->nodesContaining($class), static fn (string $node): bool => explode('::', $node, 2)[0] === $class);
        $edges = array_merge(...array_map($graph->edgesTo(...), $nodes));
        $users = array_diff(array_unique(array_column($edges, 'node')), $nodes);
        $isView = static fn (string $node): bool => str_starts_with($node, 'view::');

        return array_all($users, $isView)
            && array_any($users, static fn (string $view): bool => array_all(array_column($graph->callersOf([$view]), 'node'), $isView));
    }

    /** @return class-string|null the class with its declared spelling, or null when it is not an app class that loads */
    public static function appClass(string $fqcn): ?string
    {
        return AppNamespace::isInApp($fqcn) && LoadableClass::exists($fqcn) ? new ReflectionClass($fqcn)->getName() : null;
    }
}
