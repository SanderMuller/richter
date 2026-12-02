<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;

/** @internal */
final class ChangedClass
{
    /**
     * The file's own class, by name. A file can hold more than one `Class_` node — an anonymous
     * cast or rule class inside a method is one — and reading "not exactly one class" as "no class"
     * would miss the callers the caller exists to find. Where no declared name matches the path (a
     * PSR-4 mismatch), a lone named class still answers; anything more ambiguous than that does not.
     *
     * @param  array<Node>  $ast
     */
    public static function in(array $ast, string $fqcn): ?Class_
    {
        $named = array_values(array_filter(new NodeFinder()->findInstanceOf($ast, Class_::class), static fn (Class_ $class): bool => $class->namespacedName instanceof Name));

        $matching = array_values(array_filter($named, static fn (Class_ $class): bool => $class->namespacedName?->toString() === $fqcn));

        if (count($matching) === 1) {
            return $matching[0];
        }

        return count($named) === 1 ? $named[0] : null;
    }
}
