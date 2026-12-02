<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUseAdaptation\Alias;
use PhpParser\NodeFinder;
use ReflectionClass;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\AppNamespace;
use Throwable;

/**
 * Recognises the method addition that is not additive: an existing class-like declaring, for the
 * first time, a method its parent or one of its traits already gives it.
 *
 * A new method normally has no callers at base, which is why {@see ChangedSymbols::changeTypeFor()}
 * reads it as additive and seeds nothing. An override breaks that premise. The callers of the
 * inherited method, and the framework, now run the new body: adding `getRouteKeyName()` to a model
 * changes how every route binds it, and adding `booted()` can change every query. So the addition
 * classifies as a modification of that method.
 *
 * A method added to a trait always counts. A trait method replaces the method a using class
 * inherits, and which classes use the trait is not known here.
 *
 * Privacy matters only past a parent. A parent's private method is not inherited, but a trait's
 * private method is copied into the using class, so a class declaration replaces it and the
 * trait's own callers run the new body.
 *
 * A type that loads answers through reflection. An app type that does not load answers from its
 * source in the working tree, up through its own parent and traits. A type that neither loads nor
 * reads counts as giving the method, since nothing then says it does not: the uncertainty costs one
 * seed rather than a missed selection. Only the changed file is read at the analysed revision; its
 * ancestors are read as they stand now, so a replay of an older range answers for today's parents.
 *
 * @internal
 */
final class InheritedMethodOverride
{
    /** Whether a method that did not exist at base, declared at `$line`, overrides one its class-like inherits. A new file has no base, so nothing in it overrides. */
    public static function isOverride(string $name, string $kind, int $line, string $headSrc, ?string $baseSrc): bool
    {
        if ($baseSrc === null || $kind !== MemberChange::KIND_METHOD) {
            return false;
        }

        $owner = self::ownerAt(AppFiles::parseResolved($headSrc) ?? [], $line);

        if ($owner instanceof Trait_) {
            return true;
        }

        return $owner instanceof ClassLike && ! $owner instanceof Interface_ && self::inherits($owner, $name, [], afterParent: false);
    }

    /**
     * The innermost class-like whose span holds the line, so a second class in the file, or an
     * anonymous class inside a method, answers for its own members.
     *
     * @param  array<Node>  $ast
     */
    private static function ownerAt(array $ast, int $line): ?ClassLike
    {
        $owner = null;

        foreach (new NodeFinder()->findInstanceOf($ast, ClassLike::class) as $node) {
            if ($node->getStartLine() <= $line && $line <= $node->getEndLine() && ($owner === null || $node->getStartLine() >= $owner->getStartLine())) {
                $owner = $node;
            }
        }

        return $owner;
    }

    /**
     * Whether a parent or trait of the class-like gives the method.
     *
     * @param  array<string, true>  $seen
     */
    private static function inherits(ClassLike $class, string $method, array $seen, bool $afterParent): bool
    {
        if (self::aliasesTo($class, $method)) {
            return true;
        }

        $parent = $class instanceof Class_ && $class->extends instanceof Name ? AppFiles::resolveName($class->extends) : null;

        if ($parent !== null && self::gives($parent, $method, $seen, afterParent: true)) {
            return true;
        }

        foreach ($class->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                if (self::gives(AppFiles::resolveName($trait), $method, $seen, $afterParent)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A trait alias such as `use Conditionable { when as whenever; }` gives the class the alias name. */
    private static function aliasesTo(ClassLike $class, string $method): bool
    {
        foreach ($class->getTraitUses() as $use) {
            foreach ($use->adaptations as $adaptation) {
                if ($adaptation instanceof Alias && strcasecmp($adaptation->newName?->toString() ?? '', $method) === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the type, or a type it inherits from, declares the method. `$afterParent` says a
     * parent lies on the way, so a private method no longer counts.
     *
     * @param  array<string, true>  $seen
     */
    private static function gives(string $type, string $method, array $seen, bool $afterParent): bool
    {
        if (isset($seen[$type])) {
            return false;
        }

        $loaded = self::loadedAnswer($type, $method, $afterParent);

        if ($loaded !== null) {
            return $loaded;
        }

        $class = AppNamespace::isInApp($type) ? self::classAt($type) : null;

        if (! $class instanceof ClassLike) {
            return true;
        }

        $declared = $class->getMethod($method);

        if ($declared instanceof ClassMethod) {
            return ! $afterParent || ! $declared->isPrivate();
        }

        return self::inherits($class, $method, [...$seen, $type => true], $afterParent);
    }

    /** Null when the type does not load, so the caller falls back to the source. */
    private static function loadedAnswer(string $type, string $method, bool $afterParent): ?bool
    {
        try {
            if (! class_exists($type) && ! trait_exists($type)) {
                return null;
            }

            $reflection = new ReflectionClass($type);

            return $reflection->hasMethod($method) && (! $afterParent || ! $reflection->getMethod($method)->isPrivate());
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
}
