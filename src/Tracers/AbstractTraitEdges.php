<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use SanderMuller\Richter\Graph\CodeGraph;

/**
 * The edges for a member node something already references, `Class::m`, when the class does not
 * declare `m` and a trait on the way up gives `m` only as an abstract declaration, for
 * {@see ClassHierarchyTracer::inheritedEdgesFor()}.
 *
 * Brain resolves a call against the receiver's static type, so a call typed as that class lands on
 * `Class::m`. Two edges connect it: an `inherits` edge to each abstract declaration on the way up,
 * so a changed signature reaches the call, and an `override` edge to the body in each descendant,
 * so a changed body does. The walk in {@see CodeGraph::bfs()} takes no
 * second hierarchy hop after a structural one, so each edge must reach its end in one hop.
 *
 * Drawn only for referenced nodes, like the `inherits` lane: a node nothing calls would give a
 * changed or deleted member a precise seed that no caller reaches, where the analyzer would
 * otherwise fall back to the whole file.
 *
 * @internal
 */
final class AbstractTraitEdges
{
    /**
     * @param  array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>, abstract?: array<string, list<string>>}>  $inheritance
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function for(array $inheritance, array $edges): array
    {
        $children = [];

        foreach ($inheritance as $class => $record) {
            if ($record['parent'] !== null) {
                $children[$record['parent']][] = $class;
            }
        }

        $drawn = [];

        foreach ($edges as $edge) {
            foreach ([$edge['source'], $edge['target']] as $node) {
                if (! isset($drawn[$node]) && preg_match('/^([\\w\\\\]+)::(\\w+)$/', $node, $matches) === 1) {
                    $drawn[$node] = self::edgesOf($inheritance, $children, $node, $matches[1], strtolower($matches[2]));
                }
            }
        }

        return array_merge(...array_values($drawn));
    }

    /**
     * @param  array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>, abstract?: array<string, list<string>>}>  $inheritance
     * @param  array<string, list<string>>  $children
     * @return list<array{source: string, target: string, type: string}>
     */
    private static function edgesOf(array $inheritance, array $children, string $node, string $class, string $method): array
    {
        if (! isset($inheritance[$class]) || self::declaredName($inheritance[$class], $method) !== null) {
            return [];
        }

        $declarations = self::declarationsAbove($inheritance, $class, $method);

        if ($declarations === []) {
            return [];
        }

        return [
            ...array_map(static fn (string $declaration): array => ['source' => $node, 'target' => $declaration, 'type' => 'inherits'], $declarations),
            ...array_map(static fn (string $body): array => ['source' => $node, 'target' => $body, 'type' => 'override'], self::bodiesBelow($inheritance, $children, $class, $method)),
        ];
    }

    /**
     * The abstract trait declarations of the method in the class and its ancestors, up to the first
     * class that gives the method a body.
     *
     * @param  array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>, abstract?: array<string, list<string>>}>  $inheritance
     * @return list<string>
     */
    private static function declarationsAbove(array $inheritance, string $class, string $method): array
    {
        $declarations = [];
        $seen = [];

        for ($current = $class; $current !== null && isset($inheritance[$current]) && ! isset($seen[$current]); $current = $inheritance[$current]['parent']) {
            $seen[$current] = true;
            $record = $inheritance[$current];
            $declarations = [...$declarations, ...$record['abstract'][$method] ?? []];

            if (isset($record['given'][$method]) || ($current !== $class && self::declaredName($record, $method) !== null)) {
                break;
            }
        }

        return $declarations;
    }

    /**
     * The member node of the method's body in each descendant that declares it or gets it from a trait.
     *
     * @param  array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>, abstract?: array<string, list<string>>}>  $inheritance
     * @param  array<string, list<string>>  $children
     * @return list<string>
     */
    private static function bodiesBelow(array $inheritance, array $children, string $class, string $method): array
    {
        $bodies = [];
        $queue = $children[$class] ?? [];
        $seen = [];

        for ($head = 0; isset($queue[$head]); ++$head) {
            $descendant = $queue[$head];

            if (isset($seen[$descendant])) {
                continue;
            }

            $seen[$descendant] = true;
            $name = self::declaredName($inheritance[$descendant], $method);
            $body = $name !== null ? "{$descendant}::{$name}" : $inheritance[$descendant]['given'][$method] ?? null;

            if ($body !== null) {
                $bodies[] = $body;
            }

            $queue = [...$queue, ...$children[$descendant] ?? []];
        }

        return $bodies;
    }

    /** @param  array{parent: string|null, declared: list<string>, given?: array<string, string>, abstract?: array<string, list<string>>}  $record */
    private static function declaredName(array $record, string $method): ?string
    {
        return array_find($record['declared'], static fn (string $name): bool => strtolower($name) === $method);
    }
}
