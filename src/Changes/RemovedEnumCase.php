<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use Closure;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Analysis\SourceMentions;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\ComposerAutoloadPaths;
use SanderMuller\Richter\Support\RichterConfig;

/**
 * An enum case that the diff removes or renames, and that no code can read now. A removed case has
 * no node in the graph, so without this every other case of the enum stands in for it, and a rename
 * selects the tests of all of them. The code that read the case changed in the same diff, and the
 * selection follows that code.
 *
 * The case is unread when the diff removed a PHP line in another file that named it, and every
 * mention of the enum in the app and its tests now is an import or a read of another case. Any other
 * mention can ask for the removed case without its name, so it keeps the case: a type, which
 * Laravel can fill from a request or a route, `Status::class`, a static call such as
 * `Status::cases()`, an alias, a string. So does a method of the enum, or an instance method of one
 * of its traits, that lists or looks up the cases.
 *
 * The name scan is a text match over the working tree ({@see SourceMentions}), so a diff against
 * another head keeps the case. A lookup on a value, such as `$status::cases()`, names no enum and is
 * not seen. Nor is an instance method of a trait that reaches a lookup through another method.
 *
 * @internal
 */
final class RemovedEnumCase
{
    /** The static methods PHP gives an enum. Each answers from all cases. */
    private const array LOOKUPS = ['cases', 'from', 'tryFrom'];

    /**
     * The changed files, with each removed enum case that no code can read marked as such.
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

        $cases = [];
        $patterns = [];

        foreach ($changed as $file) {
            $removed = self::removedCases($file);

            if ($removed === [] || ($hunks[$file->file]['oldPath'] ?? null) !== $file->file || ! self::hidesNoLookup($file->fqcn, $classSource)) {
                continue;
            }

            $enum = self::shortName($file->fqcn);
            $cases[$file->file] = array_values(array_filter($removed, static fn (string $case): bool => self::lostARead($enum, $case, $file->file, $hunks)));
            $patterns[$file->file] = self::otherMention($enum, $removed);
        }

        if ($patterns === []) {
            return $changed;
        }

        $root = base_path();
        $mentions = SourceMentions::in($root, $patterns, ComposerAutoloadPaths::in($root));

        // The enum's own file always names it, in its declaration.
        return array_map(static fn (ChangedFileSymbols $file): ChangedFileSymbols => array_diff($mentions[$file->file] ?? [''], [$file->file]) === [] ? $file->withUnreadCases($cases[$file->file]) : $file, $changed);
    }

    /** @return list<string> */
    private static function removedCases(ChangedFileSymbols $file): array
    {
        $removed = array_filter($file->members, static fn (MemberChange $member): bool => $member->kind === MemberChange::KIND_ENUM_CASE && $member->change === MemberChange::CHANGE_REMOVED);

        return array_values(array_column($removed, 'name'));
    }

    /**
     * Matches a mention of the enum that is neither an import nor a read of a case it still has.
     *
     * @param  list<string>  $removed
     */
    private static function otherMention(string $enum, array $removed): string
    {
        $enum = preg_quote($enum, '/');
        $notACase = implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), ['class', ...self::LOOKUPS, ...$removed]));

        // A line that is only a comment reads nothing, and prose can hold the name of an enum. A `//`
        // line of a view can still print a value, so a line with an echo is read.
        $comment = '^[ \t]*(?:\/\/|#(?!\[)|\*(?!\/)|\/\*(?!.*\*\/))(?:(?!\{\{|\{!!).)*$(*SKIP)(*FAIL)';

        return "/{$comment}|\\buse\\s+\\\\?(?:\\w+\\\\)*{$enum}\\s*;(*SKIP)(*FAIL)|\\b{$enum}\\b(?!\\s*::\\s*(?!(?:{$notACase})\\b)[A-Za-z_]\\w*+(?!\\s*\\())/m";
    }

    /**
     * Whether the diff removed a line of another PHP file that read the case: the sign that code
     * reached it by its name.
     *
     * @param  array<string, array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>, oldPath: string, isNew: bool}>  $hunks
     */
    private static function lostARead(string $enum, string $case, string $enumFile, array $hunks): bool
    {
        $pattern = '/\b' . preg_quote($enum, '/') . '\s*::\s*' . preg_quote($case, '/') . '\b/';

        return array_any($hunks, static fn (array $hunk, string $file): bool => $file !== $enumFile && str_ends_with($file, '.php') && array_any($hunk['removed'], static fn (array $line): bool => preg_match($pattern, $line['text']) === 1));
    }

    /**
     * Whether the file declares the enum, and no instance method of it lists or looks up its cases. A
     * static method needs no check on a trait: a call to it names the enum, or it is made in a method
     * of the enum itself, where every method is checked. A trait whose source cannot be read can do
     * anything.
     *
     * @param  Closure(string, bool): ?string  $classSource
     */
    private static function hidesNoLookup(string $fqcn, Closure $classSource): bool
    {
        $enum = self::declarationOf($fqcn, $classSource);

        if (! $enum instanceof Enum_ || array_any($enum->getMethods(), static fn (ClassMethod $method): bool => self::looksUpACase($method) || self::callsATraitMethod($method, $enum))) {
            return false;
        }

        $seen = [];
        $pending = self::traitsOf($enum);

        while (($trait = array_pop($pending)) !== null) {
            if (isset($seen[$trait])) {
                continue;
            }

            $seen[$trait] = true;
            $declaration = self::declarationOf($trait, $classSource);

            if (! $declaration instanceof ClassLike || array_any($declaration->getMethods(), static fn (ClassMethod $method): bool => ! $method->isStatic() && self::looksUpACase($method))) {
                return false;
            }

            array_push($pending, ...self::traitsOf($declaration));
        }

        return true;
    }

    private static function looksUpACase(ClassMethod $method): bool
    {
        return new NodeFinder()->findFirst(
            [$method],
            static fn (Node $node): bool => ($node instanceof StaticCall || $node instanceof MethodCall) && (! $node->name instanceof Identifier || in_array($node->name->toString(), self::LOOKUPS, strict: true)),
        ) !== null;
    }

    /** Whether the method calls `self::label()` or `static::label()` while the enum declares no `label()`. */
    private static function callsATraitMethod(ClassMethod $method, Enum_ $enum): bool
    {
        return array_any(
            new NodeFinder()->findInstanceOf([$method], StaticCall::class),
            static fn (StaticCall $call): bool => $call->class instanceof Name
                && $call->class->isSpecialClassName()
                && $call->name instanceof Identifier
                && ! $enum->getMethod($call->name->toString()) instanceof ClassMethod,
        );
    }

    /** @return list<string> */
    private static function traitsOf(ClassLike $class): array
    {
        $traits = [];

        foreach ($class->getTraitUses() as $use) {
            array_push($traits, ...array_map(AppFiles::resolveName(...), $use->traits));
        }

        return $traits;
    }

    /** @param  Closure(string, bool): ?string  $classSource */
    private static function declarationOf(string $fqcn, Closure $classSource): ?ClassLike
    {
        $source = $classSource($fqcn, false);

        return $source === null ? null : array_find(
            new NodeFinder()->findInstanceOf(AppFiles::parseResolved($source) ?? [], ClassLike::class),
            static fn (ClassLike $class): bool => $class->namespacedName?->toString() === $fqcn,
        );
    }

    private static function shortName(string $fqcn): string
    {
        return substr((string) strrchr('\\' . $fqcn, '\\'), 1);
    }
}
