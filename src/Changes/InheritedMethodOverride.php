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
 * A method added to a trait counts when a trait it uses already gives a method of that name, or when
 * a class that uses the trait inherits one, because the trait's method then replaces it.
 *
 * Privacy matters only past a parent. A parent's private method is not inherited, but a trait's
 * private method is copied into the using class, so a class declaration replaces it and the
 * trait's own callers run the new body.
 *
 * A type that loads answers through reflection. An app type that does not load answers from its
 * source in the working tree, up through its own parent and traits. A type that neither loads nor
 * reads counts as giving the method, since nothing then says it does not: the uncertainty costs one
 * seed rather than a missed selection. Only the changed file is read at the analysed revision; its
 * ancestors, and the users of a changed trait, are read as they stand now, so a replay of an older
 * range answers for today's code.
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

        $owner = self::ownerAt(AppFiles::parseResolved($headSrc) ?? [], $name, $line);

        if ($owner instanceof Trait_) {
            return self::inherits($owner, $name, [], afterParent: false) || self::aUserInherits($owner, $name);
        }

        return $owner instanceof ClassLike && ! $owner instanceof Interface_ && self::inherits($owner, $name, [], afterParent: false);
    }

    /**
     * Whether a class-like that uses the trait inherits the method from elsewhere, so the trait's new
     * method replaces it. The users come from the app directory in the working tree. A trait whose
     * name cannot be read counts, and so does a trait that another trait uses, since its users are
     * one step further away. A trait with no user in the app directory counts too, since its users
     * can live elsewhere, and so does a file that names the trait but does not parse.
     */
    private static function aUserInherits(Trait_ $trait, string $method): bool
    {
        $fqcn = $trait->namespacedName?->toString();

        if ($fqcn === null) {
            return true;
        }

        $found = false;
        $shortName = substr($fqcn, (int) strrpos('\\' . $fqcn, '\\'));

        foreach (AppFiles::phpClasses(base_path('app'), base_path()) as ['path' => $path]) {
            $source = (string) file_get_contents($path);

            if (stripos($source, $shortName) === false) {
                continue;
            }

            $ast = AppFiles::parseResolved($source);

            if ($ast === null) {
                return true;
            }

            foreach (new NodeFinder()->findInstanceOf($ast, ClassLike::class) as $user) {
                if (! self::usesTrait($user, $fqcn)) {
                    continue;
                }

                if ($user instanceof Trait_ || self::inherits($user, $method, [$fqcn => true], afterParent: false)) {
                    return true;
                }

                $found = true;
            }
        }

        return ! $found;
    }

    private static function usesTrait(ClassLike $class, string $trait): bool
    {
        foreach ($class->getTraitUses() as $use) {
            foreach ($use->traits as $name) {
                if (strcasecmp(AppFiles::resolveName($name), $trait) === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The innermost class-like that declares the method at the line, so a second class in the file,
     * or an anonymous class inside a method, answers for its own members. The line can be the one of
     * the method's docblock, and an anonymous class can start on the line of the method that builds it.
     *
     * @param  array<Node>  $ast
     */
    private static function ownerAt(array $ast, string $name, int $line): ?ClassLike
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
     * Whether a parent, a trait, or a trait alias gives the class-like the method.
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
     * Whether the type, or a type it inherits from, declares the method. A type that neither loads
     * nor reads counts as declaring it. `$afterParent` says a parent lies on the way, so a private
     * method no longer counts.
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
