<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support\Types;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\StaticVar;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Global_;
use PhpParser\Node\Stmt\Static_;
use SanderMuller\Richter\Support\AppFiles;

/**
 * The variables that a node writes in a way that states no type: a destructuring, a `foreach`
 * key, a reference, an assignment with an operator, `static` and `global`. The typed bindings of such a variable are then
 * not every value it can hold ({@see VariableScope::knowsAll()}).
 *
 * A callee that takes the variable by reference can write it too, and only its signature would
 * show that. That write is not seen.
 *
 * @internal
 */
final class UntypedWrites
{
    /** Whether the node can write a variable that it does not name: `extract()`, an include, `eval()`, `$$name = ...`. */
    public static function anyName(Node $node): bool
    {
        return $node instanceof Include_
            || $node instanceof Eval_
            || ($node instanceof FuncCall && $node->name instanceof Name && strtolower(AppFiles::resolveName($node->name)) === 'extract')
            || ($node instanceof Assign && $node->var instanceof Variable && ! is_string($node->var->name));
    }

    /** @return list<string> */
    public static function of(Node $node): array
    {
        return self::names(match (true) {
            $node instanceof Assign => self::destructured($node->var),
            $node instanceof Foreach_ => [...self::destructured($node->valueVar), $node->keyVar],
            $node instanceof AssignRef => [$node->var, $node->expr],
            $node instanceof AssignOp => [$node->var],
            $node instanceof Static_ => array_map(static fn (StaticVar $static): Variable => $static->var, $node->vars),
            $node instanceof Global_ => $node->vars,
            default => [],
        });
    }

    /** @return list<Expr|null> */
    private static function destructured(Expr $target): array
    {
        $written = [];

        foreach ($target instanceof List_ || $target instanceof Array_ ? $target->items : [] as $item) {
            if ($item !== null) {
                $written = [...$written, $item->value, ...self::destructured($item->value)];
            }
        }

        return $written;
    }

    /**
     * @param  array<Expr|null>  $written
     * @return list<string>
     */
    private static function names(array $written): array
    {
        $names = [];

        foreach ($written as $expression) {
            if ($expression instanceof Variable && is_string($expression->name)) {
                $names[] = $expression->name;
            }
        }

        return $names;
    }
}
