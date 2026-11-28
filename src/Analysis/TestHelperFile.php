<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\MagicConst\Dir;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Case_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Const_;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Support\AppFiles;

/**
 * What a PHP file under `tests/` declares, for {@see TestSupportUsers}: its functions, the sibling
 * files it includes, and whether any other code runs when it is loaded.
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
     * @return array{functions: list<string>, constants: list<string>, includes: list<string>, runsCode: bool, compared: list<string>}|null
     */
    public static function read(string $source, string $file): ?array
    {
        $statements = AppFiles::parse($source);

        if ($statements === null) {
            return null;
        }

        $shape = ['functions' => [], 'constants' => [], 'includes' => [], 'runsCode' => false];
        self::walk($statements, dirname($file), $shape);

        return [...$shape, 'compared' => self::comparedOnly($statements)];
    }

    /**
     * The strings that occur only as a `match` arm or `case` condition, lower case. A condition is
     * compared with the subject and is never the value itself, so it cannot be a callable.
     *
     * @param  array<Stmt>  $statements
     * @return list<string>
     */
    private static function comparedOnly(array $statements): array
    {
        $finder = new NodeFinder();
        $conditions = [];

        $compared = [
            ...array_merge(...array_map(static fn (MatchArm $arm): array => $arm->conds ?? [], $finder->findInstanceOf($statements, MatchArm::class))),
            ...array_map(static fn (Case_ $case): ?Expr => $case->cond, $finder->findInstanceOf($statements, Case_::class)),
        ];

        foreach ($compared as $condition) {
            if ($condition instanceof String_) {
                $conditions[spl_object_id($condition)] = strtolower($condition->value);
            }
        }

        $values = [];

        foreach ($finder->findInstanceOf($statements, String_::class) as $string) {
            if (! isset($conditions[spl_object_id($string)])) {
                $values[] = strtolower($string->value);
            }
        }

        return array_values(array_unique(array_diff($conditions, $values)));
    }

    /**
     * @param  array<Stmt>  $statements
     * @param  array{functions: list<string>, constants: list<string>, includes: list<string>, runsCode: bool}  $shape
     * @param-out array{functions: list<string>, constants: list<string>, includes: list<string>, runsCode: bool}  $shape
     */
    private static function walk(array $statements, string $directory, array &$shape): void
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Function_) {
                $shape['functions'][] = $statement->name->toLowerString();

                continue;
            }

            if ($statement instanceof Const_) {
                array_push($shape['constants'], ...array_map(static fn (Node\Const_ $constant): string => $constant->name->toLowerString(), $statement->consts));

                continue;
            }

            $included = $statement instanceof Expression && $statement->expr instanceof Include_ ? self::includedPath($statement->expr->expr, $directory) : null;

            if ($included !== null) {
                $shape['includes'][] = $included;

                continue;
            }

            if ($statement instanceof Namespace_ || ($statement instanceof If_ && self::isFunctionExistsGuard($statement))) {
                self::walk($statement->stmts, $directory, $shape);

                continue;
            }

            $declares = $statement instanceof Use_ || $statement instanceof GroupUse || $statement instanceof Declare_
                || $statement instanceof ClassLike || $statement instanceof Nop;
            $shape['runsCode'] = $shape['runsCode'] || ! $declares;
        }
    }

    /** `__DIR__ . '/Other.php'` as a project-relative path, or null for any other expression. */
    private static function includedPath(Expr $path, string $directory): ?string
    {
        if (! $path instanceof Concat || ! $path->left instanceof Dir || ! $path->right instanceof String_) {
            return null;
        }

        $parts = [];

        foreach (explode('/', $directory . '/' . ltrim($path->right->value, '/')) as $part) {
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
}
