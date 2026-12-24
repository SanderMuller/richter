<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use Closure;
use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\MagicConst\Class_ as MagicClass;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\EnumCase;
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
 * The case is unread when the diff removed a line that named it from a class or a test, and every
 * mention of the enum in the app and its tests now is an import or a read of another case. Any other
 * mention can ask for the removed case without its name, so it keeps the case: a type, which
 * Laravel can fill from a request or a route, `Status::class`, a static call such as
 * `Status::cases()`, an alias, a string. So does a string that is the old name or the old value, and
 * code of the enum or its traits that can reach a case it does not name ({@see reachableMethods()}).
 *
 * The scan is a text match over the working tree ({@see SourceMentions}), so a diff against another
 * head keeps the case. A lookup on a value, such as `$status::cases()`, names no enum and is not seen.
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
        // The selection follows a change to these. A reader elsewhere, such as a seeder, can map to no test.
        $followed = array_filter($hunks, static fn (string $file): bool => str_starts_with($file, 'tests/') || in_array($file, array_column($changed, 'file'), strict: true), ARRAY_FILTER_USE_KEY);

        foreach ($changed as $file) {
            $removed = self::removedCases($file);

            if ($removed === [] || ($hunks[$file->file]['oldPath'] ?? null) !== $file->file) {
                continue;
            }

            $literals = self::lostLiterals($file->fqcn, $removed, $classSource);
            $methods = $literals === null ? null : self::reachableMethods($file->fqcn, $removed, $literals, $classSource);

            if ($literals === null || $methods === null) {
                continue;
            }

            $enum = self::shortName($file->fqcn);
            $cases[$file->file] = array_values(array_filter($removed, static fn (string $case): bool => self::lostARead($enum, $case, $file->file, $followed)));
            $patterns[$file->file] = self::otherMention($enum, $removed, $literals, $methods);
        }

        if ($patterns === []) {
            return $changed;
        }

        $root = base_path();
        $mentions = SourceMentions::in($root, $patterns, [...ComposerAutoloadPaths::in($root), 'lang', 'resources/lang']);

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
     * Matches a mention of the enum that is neither an import nor a read of a case it still has, and
     * a string that is the old name or value. A call on a case is part of the read when the called
     * method was checked.
     *
     * @param  list<string>  $removed
     * @param  list<string>  $literals
     * @param  list<string>  $methods
     */
    private static function otherMention(string $enum, array $removed, array $literals, array $methods): string
    {
        $anyOf = static fn (array $names): string => implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), $names));
        $enum = preg_quote($enum, '/');

        // A line that is only a `//` or `#` comment reads nothing, and prose can hold the name of an
        // enum. In a view such a line can still run code, so a line with a sign of code is read. A
        // docblock is read as well: a package can build an object from the type it names.
        // The length has a limit, because a match that PCRE gives up on reads as no mention at all.
        $comment = '^[ \t]*(?:\/\/|#(?!\[))(?!.{0,300}(?:::|\{\{|\{!!|@|\?>)).{0,300}$(*SKIP)(*FAIL)';
        $import = "\\buse\\s+\\\\?(?:\\w+\\\\)*{$enum}\\s*;(*SKIP)(*FAIL)";
        $caseRead = "\\s*::\\s*(?!(?:{$anyOf(['class', ...self::LOOKUPS, ...$removed])})\\b)[A-Za-z_]\\w*+(?!\\s*(?:\\(|::|\\??->\\s*(?!(?:{$anyOf($methods)})\\s*\\()\\w+\\s*\\())";

        return "/{$comment}|{$import}|\\b{$enum}\\b(?!{$caseRead})|(['\"])(?:{$anyOf($literals)})\\1/m";
    }

    /**
     * Whether the diff removed a line of another PHP file that read the case: the sign that code
     * reached it by its name, and that the selection follows that code.
     *
     * @param  array<string, array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>, oldPath: string, isNew: bool}>  $hunks
     */
    private static function lostARead(string $enum, string $case, string $enumFile, array $hunks): bool
    {
        $pattern = '/\b' . preg_quote($enum, '/') . '\s*::\s*' . preg_quote($case, '/') . '\b/';

        return array_any($hunks, static fn (array $hunk, string $file): bool => $file !== $enumFile && str_ends_with($file, '.php') && array_any($hunk['removed'], static fn (array $line): bool => preg_match($pattern, $line['text']) === 1));
    }

    /**
     * The strings that stood for the removed cases and stand for no case now: their names, and the
     * backing values that no case has any more. Null when such a value is not a string, because a
     * number in the code does not tell what it stands for.
     *
     * @param  list<string>  $removed
     * @param  Closure(string, bool): ?string  $classSource
     * @return list<string>|null
     */
    private static function lostLiterals(string $fqcn, array $removed, Closure $classSource): ?array
    {
        $before = self::declarationOf($fqcn, $classSource, atBase: true);
        $after = self::declarationOf($fqcn, $classSource);

        if (! $before instanceof Enum_ || ! $after instanceof Enum_) {
            return null;
        }

        $kept = array_map(self::valueOf(...), self::casesOf($after));
        $literals = $removed;

        foreach (self::casesOf($before) as $case) {
            $value = self::valueOf($case);

            if ($case->expr === null || ! in_array($case->name->toString(), $removed, strict: true) || ($value !== null && in_array($value, $kept, strict: true))) {
                continue;
            }

            if (! is_string($value)) {
                return null;
            }

            $literals[] = $value;
        }

        return $literals;
    }

    /** @return list<EnumCase> */
    private static function casesOf(Enum_ $enum): array
    {
        return array_values(array_filter($enum->stmts, static fn (Node $stmt): bool => $stmt instanceof EnumCase));
    }

    /** The backing value when it is written as a literal, else null. */
    private static function valueOf(EnumCase $case): int|string|null
    {
        return $case->expr instanceof String_ || $case->expr instanceof Int_ ? $case->expr->value : null;
    }

    /**
     * The methods that code can call on a case, when none of them can reach a case that it does not
     * name. Null when one can, or when the file does not declare the enum.
     *
     * A static method of a trait is not read, because a list such as `all()` is common and often
     * nothing calls it. It is not in the answer, so a call to it counts as a lookup. A trait whose
     * source cannot be read can do anything.
     *
     * @param  list<string>  $removed
     * @param  list<string>  $literals
     * @param  Closure(string, bool): ?string  $classSource
     * @return list<string>|null
     */
    private static function reachableMethods(string $fqcn, array $removed, array $literals, Closure $classSource): ?array
    {
        $enum = self::declarationOf($fqcn, $classSource);

        if (! $enum instanceof Enum_) {
            return null;
        }

        $code = [$enum];
        $seen = [];
        $pending = self::traitsOf($enum);

        while (($trait = array_pop($pending)) !== null) {
            if (isset($seen[$trait])) {
                continue;
            }

            $seen[$trait] = true;
            $declaration = self::declarationOf($trait, $classSource);

            if (! $declaration instanceof ClassLike) {
                return null;
            }

            array_push($code, ...array_filter($declaration->stmts, static fn (Node $stmt): bool => ! $stmt instanceof ClassMethod || ! $stmt->isStatic()));
            array_push($pending, ...self::traitsOf($declaration));
        }

        $methods = array_map(
            static fn (ClassMethod $method): string => $method->name->toString(),
            [...$enum->getMethods(), ...array_filter($code, static fn (Node $node): bool => $node instanceof ClassMethod)],
        );

        $reachesACase = new NodeFinder()->findFirst($code, static fn (Node $node): bool => match (true) {
            $node instanceof StaticCall => self::isLookup($node->name, self::isTheEnum($node->class, $fqcn), $methods),
            $node instanceof MethodCall, $node instanceof NullsafeMethodCall => self::isLookup($node->name, $node->var instanceof ClassConstFetch || ($node->var instanceof Variable && $node->var->name === 'this'), $methods),
            $node instanceof ClassConstFetch => ! $node->name instanceof Identifier
                || (self::isTheEnum($node->class, $fqcn) && in_array($node->name->toString(), ['class', ...$removed], strict: true)),
            // `constant('self::Closed')`, or a comparison with the old name or value.
            $node instanceof String_, $node instanceof InterpolatedStringPart => str_contains($node->value, '::') || in_array($node->value, $literals, strict: true),
            default => $node instanceof MagicClass,
        });

        return $reachesACase instanceof Node ? null : $methods;
    }

    /**
     * Whether a call can list or look up the cases: by the name of a lookup, by a name that is not
     * written out, or on the enum through a method that was not read.
     *
     * @param  list<string>  $methods
     */
    private static function isLookup(Node $name, bool $onTheEnum, array $methods): bool
    {
        return ! $name instanceof Identifier
            || in_array($name->toString(), self::LOOKUPS, strict: true)
            || ($onTheEnum && ! in_array($name->toString(), $methods, strict: true));
    }

    /** Whether `self`, the name of the enum or a value such as `$this` stands before the `::`. */
    private static function isTheEnum(Node $class, string $fqcn): bool
    {
        return ! $class instanceof Name || $class->isSpecialClassName() || AppFiles::resolveName($class) === $fqcn;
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
    private static function declarationOf(string $fqcn, Closure $classSource, bool $atBase = false): ?ClassLike
    {
        $source = $classSource($fqcn, $atBase);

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
