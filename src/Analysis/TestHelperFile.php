<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\MagicConst\Dir;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Const_;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Support\AppFiles;

/**
 * What a PHP file under `tests/` declares, for {@see TestSupportUsers}: its functions, the sibling
 * files it includes, and whether any other code runs when it is loaded. Also the functions it
 * calls.
 *
 * A namespace, an import, a declaration, a constant, a function behind a `function_exists()` guard,
 * and an include of a file named by a literal path run no test code of their own. The included
 * file can, so the caller checks each one.
 *
 * @internal
 */
final class TestHelperFile
{
    /**
     * Null when the file does not parse.
     *
     * @return array{functions: list<string>, constants: list<string>, includes: list<string>, plainIncludes: list<string>, runsCode: bool, untracked: bool}|null
     */
    public static function read(string $source, string $file): ?array
    {
        $statements = AppFiles::parse($source);

        if ($statements === null) {
            return null;
        }

        $shape = ['functions' => [], 'constants' => [], 'includes' => [], 'plainIncludes' => [], 'runsCode' => false, 'untracked' => false];
        self::walk($statements, dirname($file), $shape);

        return $shape;
    }

    /**
     * @param  array<Stmt>  $statements
     * @param  array{functions: list<string>, constants: list<string>, includes: list<string>, plainIncludes: list<string>, runsCode: bool, untracked: bool}  $shape
     * @param-out array{functions: list<string>, constants: list<string>, includes: list<string>, plainIncludes: list<string>, runsCode: bool, untracked: bool}  $shape
     */
    private static function walk(array $statements, string $directory, array &$shape): void
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Function_) {
                $shape['functions'][] = $statement->name->toLowerString();

                continue;
            }

            if ($statement instanceof Const_) {
                foreach ($statement->consts as $constant) {
                    $shape['constants'][] = $constant->name->toString();
                    // Its readers are found by an upper-case word scan, which cannot see another name,
                    // and a `new` in its value runs a constructor on load.
                    $shape['runsCode'] = $shape['runsCode'] || preg_match('/^[A-Z][A-Z0-9_]*$/', $constant->name->toString()) !== 1
                        || new NodeFinder()->findFirstInstanceOf($constant->value, New_::class) !== null;
                }

                continue;
            }

            $included = $statement instanceof Expression && $statement->expr instanceof Include_ ? self::includedPath($statement->expr->expr, $directory) : null;

            if ($included !== null) {
                $shape['includes'][] = $included;

                // `include` and `require` load the file again where `_once` would not.
                if (in_array($statement->expr->type, [Include_::TYPE_INCLUDE, Include_::TYPE_REQUIRE], true)) {
                    $shape['plainIncludes'][] = $included;
                }

                continue;
            }

            if ($statement instanceof Enum_ || $statement instanceof Interface_) {
                $shape['untracked'] = true;

                continue;
            }

            if ($statement instanceof Namespace_ || ($statement instanceof If_ && self::isFunctionExistsGuard($statement))) {
                self::walk($statement->stmts, $directory, $shape);

                continue;
            }

            $declares = $statement instanceof Use_ || $statement instanceof GroupUse || ($statement instanceof Declare_ && $statement->stmts === null)
                || $statement instanceof ClassLike || $statement instanceof Nop;
            $shape['runsCode'] = $shape['runsCode'] || ! $declares;
        }
    }

    /**
     * `__DIR__ . '/Other.php'` as a project-relative path, or null for any other expression and for
     * a path that leaves the project.
     */
    private static function includedPath(Expr $path, string $directory): ?string
    {
        if (! $path instanceof Concat || ! $path->left instanceof Dir || ! $path->right instanceof String_) {
            return null;
        }

        $parts = [];

        foreach (explode('/', $directory . $path->right->value) as $part) {
            if ($part === '..' && $parts === []) {
                return null;
            }

            match ($part) {
                '', '.' => null,
                '..' => array_pop($parts),
                default => $parts[] = $part,
            };
        }

        return implode('/', $parts);
    }

    /** `if (! function_exists('x')) { function x() … }`, with no other branch. */
    private static function isFunctionExistsGuard(If_ $statement): bool
    {
        return $statement->elseifs === []
            && $statement->else === null
            && $statement->cond instanceof BooleanNot
            && $statement->cond->expr instanceof FuncCall
            && $statement->cond->expr->name instanceof Name
            && $statement->cond->expr->name->toLowerString() === 'function_exists'
            && array_all($statement->stmts, static fn (Stmt $stmt): bool => $stmt instanceof Function_);
    }

    /**
     * The function calls and string callables in a source, lower case. A name in a `use function`
     * statement counts, so an alias or a group still counts.
     *
     * @return list<string>
     */
    public static function calledNames(string $source): array
    {
        $calls = [];
        $strings = [];

        // The two parts with `(*SKIP)(*F)` are only for speed: a name that cannot match is skipped as a whole.
        preg_match_all('/[\w\\\\]++(?!\s*+\()(*SKIP)(*F)|(?<!->)(?<!::)(?<![\w$\\\\])(?:[\w\\\\]+\\\\)?(\w+)\s*\(|[\w\\\\]++(*SKIP)(*F)|[\'"](?:[\w\\\\]+\\\\)?(\w+)[\'"]/', $source, $words, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        foreach ($words as [, $call, $string]) {
            if ($call !== null) {
                $calls[] = strtolower($call);
            } elseif ($string !== null) {
                $strings[] = strtolower($string);
            }
        }

        if (preg_match_all('/^use\s+function\s+([^;]+);/m', $source, $imports) > 0 && preg_match_all('/\w+/', implode(' ', $imports[1]), $names) > 0) {
            array_push($calls, ...array_map(strtolower(...), $names[0]));
        }

        return array_values(array_unique([...$calls, ...$strings]));
    }
}
