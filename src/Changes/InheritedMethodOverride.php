<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use ReflectionClass;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\AppNamespace;
use Throwable;

/**
 * Recognises the method addition that is not additive: an existing class declaring, for the first
 * time, a method its parent or one of its traits already gives it.
 *
 * A new method normally has no callers at base, which is why {@see ChangedSymbols::changeTypeFor()}
 * reads it as additive and seeds nothing. An override breaks that premise. The callers of the
 * inherited method, and the framework, now run the new body: adding `getRouteKeyName()` to a model
 * changes how every route binds it, and adding `booted()` changes every query. So the addition
 * classifies as a modification of that method.
 *
 * A type that loads answers through reflection. An app type that does not load answers from its
 * source in the working tree, up through its own parent and traits. A type that neither loads nor
 * reads counts as declaring the method, since nothing then says it does not: the uncertainty costs
 * one seed rather than a missed selection.
 *
 * @internal
 */
final class InheritedMethodOverride
{
    /** Whether a method that did not exist at base overrides one the class inherits. A new file has no base, so nothing in it overrides. */
    public static function isOverride(string $name, string $kind, string $headSrc, ?string $baseSrc, string $fqcn): bool
    {
        if ($baseSrc === null || $kind !== MemberChange::KIND_METHOD) {
            return false;
        }

        $class = ChangedClass::in(AppFiles::parseResolved($headSrc) ?? [], $fqcn);

        return $class instanceof Class_ && array_any(self::ancestorsOf($class), static fn (string $type): bool => self::gives($type, $name, []));
    }

    /**
     * Whether the type, or a type it inherits from, declares a non-private method of that name.
     *
     * @param  array<string, true>  $seen
     */
    private static function gives(string $type, string $method, array $seen): bool
    {
        if (isset($seen[$type])) {
            return false;
        }

        $loaded = self::loadedAnswer($type, $method);

        if ($loaded !== null) {
            return $loaded;
        }

        $class = AppNamespace::isInApp($type) ? self::classAt($type) : null;

        if (! $class instanceof ClassLike) {
            return true;
        }

        $declared = $class->getMethod($method);

        if ($declared instanceof ClassMethod) {
            return ! $declared->isPrivate();
        }

        return array_any(self::ancestorsOf($class), static fn (string $ancestor): bool => self::gives($ancestor, $method, [...$seen, $type => true]));
    }

    /** Null when the type does not load, so the caller falls back to the source. */
    private static function loadedAnswer(string $type, string $method): ?bool
    {
        try {
            if (! class_exists($type) && ! trait_exists($type)) {
                return null;
            }

            $reflection = new ReflectionClass($type);

            return $reflection->hasMethod($method) && ! $reflection->getMethod($method)->isPrivate();
        } catch (Throwable) {
            return null;
        }
    }

    /** The class-like as the working tree declares it. */
    private static function classAt(string $fqcn): ?ClassLike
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

    /**
     * The parent and the traits, the types a method can be inherited from. Interfaces are left out:
     * they give no body to override.
     *
     * @return list<string>
     */
    private static function ancestorsOf(ClassLike $class): array
    {
        $names = $class instanceof Class_ && $class->extends instanceof Name ? [$class->extends] : [];

        foreach ($class->getTraitUses() as $use) {
            array_push($names, ...$use->traits);
        }

        return array_values(array_map(AppFiles::resolveName(...), $names));
    }
}
