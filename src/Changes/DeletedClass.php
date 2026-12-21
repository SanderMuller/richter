<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use Closure;
use Illuminate\Http\Resources\Json\JsonResource;
use PhpParser\Node;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use ReflectionClass;
use SanderMuller\Richter\Analysis\SourceMentions;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\ComposerAutoloadPaths;
use SanderMuller\Richter\Support\LoadableClass;
use SanderMuller\Richter\Support\RichterConfig;

/**
 * A deleted class that nothing can still reach. The diff removed a PHP line that named it, and
 * no PHP file of the app or its tests names it now ({@see SourceMentions}), so no code can build
 * it or call it. Its deletion then reaches no
 * test: the code that used it changed in the same diff, and the selection follows that code. It
 * reads as a change with no member, instead of a file the graph cannot place.
 *
 * The name scan is a text match over the working tree, as in {@see SourceMentions}: a file that
 * names the class anywhere, in a string or a comment too, keeps it unplaced. A diff against
 * another head keeps it unplaced as well. A class that no removed line named was reached without
 * its name, or not at all, and stays unplaced.
 *
 * The framework and some packages find a class without its name, so {@see kind()} keeps a class
 * unplaced when it can be a discovered listener or Pennant feature, a policy, a class with an
 * attribute that PHP does not define, or a class that extends, implements or uses a type outside
 * the app, such as a command, a component or a model. A PHP type does not count, and a JSON
 * resource counts only when a model or a resource collection finds it by its name.
 *
 * A package that discovers the plain classes of a directory, or code that builds a class name
 * at runtime, can still reach a class that was named too. Neither leaves a name to find.
 *
 * @internal
 */
final class DeletedClass
{
    private const string FOUND = 'found';

    private const string RESOURCE = 'resource';

    private const string PLAIN = 'plain';

    /**
     * The changed files, with no members on each deleted class that nothing can still reach.
     *
     * @param  list<ChangedFileSymbols>  $changed
     * @param  array<string, array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>, oldPath: string, isNew: bool}>  $hunks
     *   the diff that `--diff-path` keeps: the selection follows only the code that it changed
     * @param  Closure(string, bool): ?string  $classSource
     * @return list<ChangedFileSymbols>
     */
    public static function settle(array $changed, array $hunks, string $head, Closure $classSource): array
    {
        if (! RichterConfig::analysesWorkingTree($head)) {
            return $changed;
        }

        $patterns = [];

        foreach ($changed as $file) {
            $short = self::shortNameToScanFor($file, $hunks, $classSource);

            if ($short !== null) {
                $patterns[$file->file] = '/\b' . preg_quote($short, '/') . '\b/';
            }
        }

        if ($patterns === []) {
            return $changed;
        }

        $root = base_path();
        $mentions = SourceMentions::in($root, $patterns, ComposerAutoloadPaths::in($root));

        return array_map(static fn (ChangedFileSymbols $file): ChangedFileSymbols => ($mentions[$file->file] ?? null) === [] ? $file->withoutMembers() : $file, $changed);
    }

    /**
     * The short name to scan the project for, when the file is a deleted class that code can reach
     * only by its name. Null otherwise.
     *
     * @param  array<string, array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>, oldPath: string, isNew: bool}>  $hunks
     * @param  Closure(string, bool): ?string  $classSource
     */
    private static function shortNameToScanFor(ChangedFileSymbols $file, array $hunks, Closure $classSource): ?string
    {
        $hunk = $hunks[$file->file] ?? null;

        if ($hunk === null || $hunk['added'] !== [] || $hunk['oldPath'] !== $file->file || ! str_starts_with($file->file, 'app/') || is_file(base_path($file->file))) {
            return null;
        }

        $source = $classSource($file->fqcn, true);
        $class = $source === null ? null : self::onlyDeclaration($source, $file->fqcn);
        $short = substr((string) strrchr('\\' . $file->fqcn, '\\'), 1);

        if (! $class instanceof ClassLike || ! self::lostAName($short, $file->file, $hunks)) {
            return null;
        }

        return match (self::kind($class, $classSource, [$file->fqcn => true])) {
            self::FOUND => null,
            self::PLAIN => $short,
            self::RESOURCE => self::isGuessed($file->file, $file->fqcn) ? null : $short,
        };
    }

    /** The class the file declares, when the file declares nothing else: no function, no second class, no code. */
    private static function onlyDeclaration(string $source, string $fqcn): ?ClassLike
    {
        $statements = AppFiles::parseResolved($source) ?? [];

        foreach ($statements as $statement) {
            if ($statement instanceof Namespace_) {
                $statements = [...$statements, ...$statement->stmts];
            }
        }

        $others = array_filter($statements, static fn (Node $node): bool => ! $node instanceof ClassLike && ! $node instanceof Namespace_ && ! $node instanceof Use_ && ! $node instanceof GroupUse && ! $node instanceof Declare_ && ! $node instanceof Nop);
        $classes = array_values(array_filter($statements, static fn (Node $node): bool => $node instanceof ClassLike));

        return $others === [] && count($classes) === 1 && $classes[0]->namespacedName?->toString() === $fqcn ? $classes[0] : null;
    }

    /**
     * Whether the diff removed a line that names the class from another PHP file: the sign that
     * code reached it by its name. A removed line in a file that is not PHP, such as a PHPStan
     * baseline, proves nothing.
     *
     * @param  array<string, array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>, oldPath: string, isNew: bool}>  $hunks
     */
    private static function lostAName(string $short, string $deleted, array $hunks): bool
    {
        $pattern = '/\b' . preg_quote($short, '/') . '\b/';

        return array_any($hunks, static fn (array $hunk, string $file): bool => $file !== $deleted && str_ends_with($file, '.php') && array_any($hunk['removed'], static fn (array $line): bool => preg_match($pattern, $line['text']) === 1));
    }

    /**
     * How the framework or a package can find the class without its name: by its shape, by an
     * attribute, or through a type outside the app that it inherits, read up through its app
     * ancestors on the base side. An ancestor whose source cannot be read can be found.
     *
     * @param  Closure(string, bool): ?string  $classSource
     * @param  array<string, true>  $seen
     * @return self::FOUND|self::RESOURCE|self::PLAIN
     */
    private static function kind(ClassLike $class, Closure $classSource, array $seen): string
    {
        if (self::isDiscoverable($class) || str_ends_with($class->name?->toString() ?? '', 'Policy') || self::hasForeignAttribute($class)) {
            return self::FOUND;
        }

        $kind = self::PLAIN;

        foreach (AppFiles::inheritsFrom($class) as $type) {
            if (isset($seen[$type])) {
                continue;
            }

            if (! AppNamespace::isInApp($type)) {
                if (self::isPhpType($type)) {
                    continue;
                }

                if (! LoadableClass::exists($type) || ! is_a($type, JsonResource::class, true)) {
                    return self::FOUND;
                }

                $kind = self::RESOURCE;

                continue;
            }

            $source = $classSource($type, true);
            $ancestor = $source === null ? null : self::declarationIn($source, $type);
            $ancestorKind = $ancestor instanceof ClassLike ? self::kind($ancestor, $classSource, [...$seen, $type => true]) : self::FOUND;

            if ($ancestorKind === self::FOUND) {
                return self::FOUND;
            }

            if ($ancestorKind === self::RESOURCE) {
                $kind = self::RESOURCE;
            }
        }

        return $kind;
    }

    /**
     * Whether Laravel finds this resource by its name. A model `App\Models\Post` finds
     * `PostResource`, `Post`, `PostResourceCollection` and `PostCollection` under
     * `App\Http\Resources`. A resource collection in its namespace finds `PostResource` as
     * `PostCollection` or as `PostResourceCollection`.
     */
    private static function isGuessed(string $file, string $resource): bool
    {
        $short = basename($file, '.php');
        $collections = array_unique([preg_replace('/Resource$/', '', $short) . 'Collection', $short . 'Collection']);

        $namespace = substr($resource, 0, (int) strrpos($resource, '\\'));

        if (array_any($collections, static fn (string $collection): bool => is_file(base_path(dirname($file) . '/' . $collection . '.php')) || LoadableClass::exists($namespace . '\\' . $collection))) {
            return true;
        }

        if (! str_contains($resource, '\\Http\\Resources\\')) {
            return false;
        }

        [$root, $relative] = explode('\\Http\\Resources\\', $resource, 2);
        $models = array_unique(array_map(static fn (string $suffix): string => $root . '\\Models\\' . preg_replace('/' . $suffix . '$/', '', $relative), ['', 'Resource', 'ResourceCollection', 'Collection']));

        return array_any($models, static fn (string $model): bool => is_file(base_path('app/' . AppNamespace::relativePath($model) . '.php')) || LoadableClass::exists($model));
    }

    /**
     * Event discovery reads a public `handle…` or `__invoke` method whose first parameter names the
     * event. Pennant's feature discovery reads a public `resolve` method.
     */
    private static function isDiscoverable(ClassLike $class): bool
    {
        return array_any($class->getMethods(), static fn (ClassMethod $method): bool => $method->isPublic() && (
            $method->name->toString() === 'resolve'
            || ((str_starts_with($method->name->toString(), 'handle') || $method->name->toString() === '__invoke') && ($method->params[0]->type ?? null) !== null)
        ));
    }

    /** An attribute that PHP does not define, on the class or on anything in it. */
    private static function hasForeignAttribute(ClassLike $class): bool
    {
        foreach (new NodeFinder()->findInstanceOf([$class], AttributeGroup::class) as $group) {
            foreach ($group->attrs as $attribute) {
                if (! self::isPhpType(AppFiles::resolveName($attribute->name))) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isPhpType(string $type): bool
    {
        return LoadableClass::exists($type) && new ReflectionClass($type)->isInternal();
    }

    private static function declarationIn(string $source, string $fqcn): ?ClassLike
    {
        return array_find(
            new NodeFinder()->findInstanceOf(AppFiles::parseResolved($source) ?? [], ClassLike::class),
            static fn (ClassLike $class): bool => $class->namespacedName?->toString() === $fqcn,
        );
    }
}
