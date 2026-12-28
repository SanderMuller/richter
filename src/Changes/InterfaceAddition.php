<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use Closure;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Analysis\AddedInterfaces;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\AppNamespace;

/**
 * The app interfaces that a class declaration gained, when it changed in nothing else.
 *
 * Such an interface only changes what code that names it sees, so {@see AddedInterfaces} can ask who
 * does. It counts when it only declares methods. A constant reaches the class, an attribute can
 * have a reader, and a parent interface can be one that the framework checks for.
 *
 * @internal
 */
final class InterfaceAddition
{
    /**
     * @param  (Closure(string, bool): ?string)|null  $classSource  another app class's source on the base side (true) or the head side (false)
     * @param  list<string>  $toolingAttributes  the `richter.tests.tooling_attributes` entries
     * @return list<string>  the interfaces, or an empty list when the declaration changed in another way
     */
    public static function in(string $headSrc, ?string $baseSrc, ?Closure $classSource, array $toolingAttributes): array
    {
        if ($baseSrc === null || ! $classSource instanceof Closure) {
            return [];
        }

        $head = NameResolvedChange::withoutInterfaces($headSrc, $toolingAttributes);
        $base = NameResolvedChange::withoutInterfaces($baseSrc, $toolingAttributes);

        if ($head === null || $base === null || $head['code'] !== $base['code'] || array_diff($base['interfaces'], $head['interfaces']) !== []) {
            return [];
        }

        $added = array_values(array_diff($head['interfaces'], $base['interfaces']));

        return array_all($added, static fn (string $interface): bool => self::onlyDeclaresMethods($interface, $classSource)) ? $added : [];
    }

    /** @param  Closure(string, bool): ?string  $classSource */
    private static function onlyDeclaresMethods(string $fqcn, Closure $classSource): bool
    {
        $source = AppNamespace::isInApp($fqcn) ? $classSource($fqcn, false) : null;
        $interface = $source === null ? null : array_find(
            new NodeFinder()->findInstanceOf(AppFiles::parseResolved($source) ?? [], Interface_::class),
            static fn (Interface_ $interface): bool => $interface->namespacedName?->toString() === $fqcn,
        );

        return $interface instanceof Interface_
            && $interface->extends === []
            && $interface->attrGroups === []
            && array_all($interface->stmts, static fn (Stmt $stmt): bool => $stmt instanceof ClassMethod);
    }
}
