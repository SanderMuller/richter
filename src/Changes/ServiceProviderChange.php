<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use Closure;
use Illuminate\Support\ServiceProvider;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Analysis\UntracedFiles;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\LoadableClass;

/**
 * A changed service provider under `app/`. Laravel runs it for every test that boots the app, and
 * most of those tests do not name it, so {@see UntracedFiles} withdraws the selection. A test that
 * does name the provider, or an entry point that reaches it, shows only one of the ways it runs.
 *
 * App parents are read from source, on both sides of the diff: a class that was a provider ran in
 * those tests too. A parent without a readable app file is loaded. When it does not load, a name
 * that ends in `Provider` counts.
 *
 * @internal
 */
final class ServiceProviderChange
{
    /**
     * The change, marked when either side declares a service provider and the diff changes more than
     * its comments, its formatting or the attributes that only a tool reads. A provider with only
     * such a change keeps no changed members.
     *
     * @param  ?string  $headSrc  null when the file is gone or cannot be read
     * @param  ?string  $baseSrc  null when there is no older version to compare with
     * @param  Closure(string, bool): ?string  $classSource
     * @param  list<string>  $toolingAttributes  the `richter.tests.tooling_attributes` entries
     */
    public static function mark(ChangedFileSymbols $change, ?string $headSrc, ?string $baseSrc, Closure $classSource, array $toolingAttributes): ChangedFileSymbols
    {
        $isProvider = self::declaresProvider($headSrc ?? '', false, $classSource) || self::declaresProvider($baseSrc ?? '', true, $classSource);

        return match (true) {
            ! $isProvider => $change,
            NameResolvedChange::differs($headSrc, $baseSrc, $toolingAttributes) => $change->asServiceProvider(),
            // The line diff reads an edited comment in a method as a change to that method.
            $change->members !== [] => $change->withoutMembers(),
            default => $change,
        };
    }

    /**
     * Whether a class in the source is a service provider.
     *
     * @param  bool  $atBase  whether the source is from the base side of the diff
     * @param  Closure(string, bool): ?string  $classSource
     */
    public static function declaresProvider(string $source, bool $atBase, Closure $classSource): bool
    {
        return array_any(self::parents($source) ?? [], static fn (string $parent): bool => self::isProvider($parent, $atBase, $classSource));
    }

    /**
     * @param  Closure(string, bool): ?string  $classSource
     * @param  array<string, true>  $seen
     */
    private static function isProvider(string $class, bool $atBase, Closure $classSource, array $seen = []): bool
    {
        if (isset($seen[$class])) {
            return false;
        }

        $source = AppNamespace::isInApp($class) ? $classSource($class, $atBase) ?? $classSource($class, ! $atBase) : null;
        $parents = $source === null ? null : self::parents($source);

        if ($parents !== null) {
            return array_any($parents, static fn (string $parent): bool => self::isProvider($parent, $atBase, $classSource, [...$seen, $class => true]));
        }

        return LoadableClass::exists($class) ? is_a($class, ServiceProvider::class, allow_string: true) : str_ends_with($class, 'Provider');
    }

    /** @return list<string>|null the parents of the classes in the source, null when it does not parse */
    private static function parents(string $source): ?array
    {
        // Most changed classes extend nothing, and a parse costs far more than this search.
        if (stripos($source, 'extends') === false) {
            return [];
        }

        $ast = AppFiles::parseResolved($source);

        if ($ast === null) {
            return null;
        }

        $parents = array_map(static fn (Class_ $class): ?Name => $class->extends, new NodeFinder()->findInstanceOf($ast, Class_::class));

        return array_values(array_map(AppFiles::resolveName(...), array_filter($parents)));
    }
}
