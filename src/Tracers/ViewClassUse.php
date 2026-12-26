<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use ReflectionClass;
use SanderMuller\Richter\Support\AppNamespace;

/**
 * What a view links when it holds an object of a class: the class node, which every change to a member
 * reaches, and each method that the class has from an app parent or trait, whose bodies are in other files.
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
}
