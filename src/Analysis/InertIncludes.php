<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Support\AppFiles;

/**
 * Includes that put nothing into the test process, such as a test that loads a migration to run it:
 * `$migration = require base_path('database/migrations/…_add_slug_to_posts.php');`.
 *
 * A changed include can make an included file's functions, constants or load-time code reach every
 * later test in the process, so {@see TestSupportUsers} gives up on an include it cannot follow. An
 * include here is one it need not follow: its path is `base_path()` of a literal, and the file on
 * disk only imports and returns an anonymous class built with no arguments and no constructor of
 * its own, of a trait or of a parent other than Laravel's `Migration`. It declares no name and runs
 * no code when it is loaded.
 *
 * @internal
 */
final class InertIncludes
{
    private const string MIGRATION = 'Illuminate\\Database\\Migrations\\Migration';

    /** How many includes in the source load an inert file. None without a project root to read from. */
    public static function count(string $source, ?string $projectRoot): int
    {
        if ($projectRoot === null) {
            return 0;
        }

        $count = 0;

        foreach (new NodeFinder()->findInstanceOf(AppFiles::parse($source) ?? [], Include_::class) as $include) {
            $path = self::basePathLiteral($include);

            if ($path !== null && self::isInert("{$projectRoot}/{$path}")) {
                $count++;
            }
        }

        return $count;
    }

    /** The literal in `base_path('<literal>')`, or null for any other path and for one that leaves the project. */
    private static function basePathLiteral(Include_ $include): ?string
    {
        $call = $include->expr;

        if (! $call instanceof FuncCall || ! $call->name instanceof Name || $call->name->toLowerString() !== 'base_path' || $call->isFirstClassCallable()) {
            return null;
        }

        $args = $call->getArgs();

        if (count($args) !== 1 || $args[0]->unpack || $args[0]->name !== null || ! $args[0]->value instanceof String_) {
            return null;
        }

        $path = $args[0]->value->value;

        return $path === '' || str_starts_with($path, '/') || in_array('..', explode('/', $path), true) ? null : $path;
    }

    private static function isInert(string $file): bool
    {
        $source = is_file($file) ? file_get_contents($file) : false;
        $statements = $source === false ? null : AppFiles::parseResolved($source);

        if ($statements === null) {
            return false;
        }

        $returns = array_filter($statements, static fn (Stmt $stmt): bool => $stmt instanceof Return_);
        $declarations = array_filter($statements, static fn (Stmt $stmt): bool => $stmt instanceof Use_ || $stmt instanceof GroupUse || $stmt instanceof Nop || ($stmt instanceof Declare_ && $stmt->stmts === null));

        if (count($returns) !== 1 || count($returns) + count($declarations) !== count($statements)) {
            return false;
        }

        $new = array_values($returns)[0]->expr;

        return $new instanceof New_ && $new->class instanceof Class_ && $new->args === [] && self::constructsNothing($new->class);
    }

    /**
     * No constructor runs when the class is built: it declares none, uses no trait, and has no
     * parent but Laravel's `Migration`, which declares none either. An app parent or a trait could.
     */
    private static function constructsNothing(Class_ $class): bool
    {
        return $class->getMethod('__construct') === null
            && ! array_any($class->stmts, static fn (Stmt $stmt): bool => $stmt instanceof TraitUse)
            && (! $class->extends instanceof Name || AppFiles::resolveName($class->extends) === self::MIGRATION);
    }
}
