<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\ClassLineage;
use SanderMuller\Richter\Support\LoadableClass;

/**
 * The class-like that declares a changed method, and the types it builds on.
 *
 * @internal
 */
final class DeclaringClass
{
    /**
     * The innermost class-like that declares the method at the line, so a second class in the file,
     * or an anonymous class inside a method, answers for its own members. The line can be the one of
     * the method's docblock, and an anonymous class can start on the line of the method that builds it.
     *
     * @param  array<Node>  $ast
     */
    public static function at(array $ast, string $name, int $line): ?ClassLike
    {
        $owner = null;

        foreach (new NodeFinder()->findInstanceOf($ast, ClassLike::class) as $node) {
            $method = $node->getMethod($name);

            if (! $method instanceof ClassMethod || $line > $method->getEndLine() || $line < ($method->getDocComment()?->getStartLine() ?? $method->getStartLine())) {
                continue;
            }

            if ($owner === null || $node->getStartLine() >= $owner->getStartLine()) {
                $owner = $node;
            }
        }

        return $owner;
    }

    /**
     * Whether the class-like extends, implements or uses one of the types, itself or through what it
     * builds on. The analysed source gives its own parent, interfaces and traits. Each of those answers
     * through reflection, or from the working tree when it does not load. One that does neither counts:
     * nothing then says that it does not build on the type.
     *
     * @param  list<string>  $types
     * @param  array<string, true>  $seen
     */
    public static function buildsOn(ClassLike $class, array $types, array $seen = []): bool
    {
        foreach (AppFiles::inheritsFrom($class) as $name) {
            if (in_array($name, $types, strict: true)) {
                return true;
            }

            if (isset($seen[$name])) {
                continue;
            }

            if (LoadableClass::isClassOrTrait($name)) {
                if (array_intersect(ClassLineage::of($name), $types) !== []) {
                    return true;
                }

                continue;
            }

            $source = AppNamespace::isInApp($name) ? self::inWorkingTree($name) : null;

            if (! $source instanceof ClassLike || self::buildsOn($source, $types, [...$seen, $name => true])) {
                return true;
            }
        }

        return false;
    }

    /** The class-like as the working tree declares it. */
    public static function inWorkingTree(string $fqcn): ?ClassLike
    {
        $path = base_path('app/' . AppNamespace::relativePath($fqcn) . '.php');

        if (! is_file($path)) {
            return null;
        }

        foreach (new NodeFinder()->findInstanceOf(AppFiles::parseResolved((string) file_get_contents($path)) ?? [], ClassLike::class) as $node) {
            if ($node->namespacedName?->toString() === $fqcn) {
                return $node;
            }
        }

        return null;
    }
}
