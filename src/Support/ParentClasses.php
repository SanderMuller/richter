<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

/**
 * Which app class each app class extends, as a map of child to parent.
 *
 * The graph has no edge for it, because a walk over such an edge would report every child of a changed
 * class. The import axis reads the map to count the tests that name a child, and other checks read it
 * to find the children of a changed class.
 *
 * @internal
 */
final class ParentClasses
{
    /**
     * A parent outside the app is left out.
     *
     * @param  array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>, abstract?: array<string, list<string>>}>  $inheritance
     * @return array<string, string>
     */
    public static function in(array $inheritance): array
    {
        $parents = [];

        foreach ($inheritance as $class => ['parent' => $parent]) {
            if ($parent !== null && isset($inheritance[$parent])) {
                $parents[$class] = $parent;
            }
        }

        return $parents;
    }

    /**
     * The map a cache entry holds, or null when the value is not one.
     *
     * @return array<string, string>|null
     */
    public static function fromPayload(mixed $payload): ?array
    {
        if (! is_array($payload)) {
            return null;
        }

        $parents = [];

        foreach ($payload as $class => $parent) {
            if (! is_string($class) || ! is_string($parent)) {
                return null;
            }

            $parents[$class] = $parent;
        }

        return $parents;
    }

    /**
     * Every class that extends one of the classes, directly or further down, and is not one itself.
     *
     * @param  list<string>  $classes
     * @param  array<string, string>  $parents
     * @return list<string>
     */
    public static function descendantsOf(array $classes, array $parents): array
    {
        $children = [];

        foreach ($parents as $child => $parent) {
            $children[$parent][] = $child;
        }

        $found = array_fill_keys($classes, true);
        $pending = $classes;

        while ($pending !== []) {
            foreach ($children[array_pop($pending)] ?? [] as $child) {
                if (! isset($found[$child])) {
                    $found[$child] = true;
                    $pending[] = $child;
                }
            }
        }

        $descendants = array_values(array_diff(array_keys($found), $classes));
        sort($descendants);

        return $descendants;
    }
}
