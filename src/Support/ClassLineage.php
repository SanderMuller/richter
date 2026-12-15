<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

/**
 * Everything a loaded class-like takes members from, inside the app and outside it.
 *
 * @internal
 */
final class ClassLineage
{
    /**
     * The parents, interfaces and traits a class-like builds on, traits of traits included.
     *
     * @return list<string>
     */
    public static function of(string $class): array
    {
        $parents = class_parents($class);
        $interfaces = class_implements($class);

        return $parents === false || $interfaces === false ? [] : array_values(array_unique([...$parents, ...$interfaces, ...class_uses_recursive($class)]));
    }
}
