<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BitwiseNot;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\Cast;
use PhpParser\Node\Expr\Cast\Object_;
use PhpParser\Node\Expr\Cast\Unset_;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Empty_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Isset_;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\UnaryPlus;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\If_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;

/**
 * The variables of a config file that hold a plain value: a string, a number, a bool, null or an
 * array of those, which no read can change. Every write to one before the `return` assigns an
 * expression built from literals, PHP's own scalar constants, operators, `env()`, other such
 * variables, and functions that declare a scalar return type and take nothing by reference.
 *
 * A variable the file never assigns is not one: Laravel requires a config file inside a method,
 * whose own variables it then sees.
 *
 * @internal
 */
final class ConfigValueVariables
{
    /** Scalar return types: an `array` one can still hold objects. */
    private const array PLAIN_TYPES = ['bool', 'int', 'float', 'string', 'null', 'false', 'true'];

    /**
     * @param  list<Stmt>  $rest  the statements before the `return`
     * @param  list<string>  $globalWriters  functions whose call changes global state
     * @return array<string, true> the names of the variables that hold a plain value
     */
    public static function in(array $rest, array $globalWriters): array
    {
        new NodeTraverser(new ParentConnectingVisitor())->traverse($rest);
        $occurrences = [];

        foreach (new NodeFinder()->findInstanceOf($rest, Variable::class) as $variable) {
            if (! is_string($variable->name)) {
                return [];
            }

            $occurrences[$variable->name][] = $variable;
        }

        // A variable the file never assigns holds what the code that requires the file holds.
        $values = array_fill_keys(array_keys(array_filter($occurrences, static fn (array $variables): bool => array_any($variables, self::isAssigned(...)))), true);

        // A variable whose value comes from one that is not plain is not plain either.
        do {
            $before = count($values);

            foreach ($occurrences as $name => $variables) {
                if (isset($values[$name]) && ! array_all($variables, static fn (Variable $variable): bool => self::isPlainOccurrence($variable, $values, $globalWriters))) {
                    unset($values[$name]);
                }
            }
        } while (count($values) !== $before);

        return $values;
    }

    /**
     * Whether a read of a plain variable inside the returned array leaves it as it is: no argument
     * a function can take by reference, and no object to call.
     */
    public static function isPlainRead(Variable $variable, Expr $returned): bool
    {
        for ($child = $variable, $parent = $variable->getAttribute('parent'); $parent instanceof Node && $child !== $returned; $child = $parent, $parent = $parent->getAttribute('parent')) {
            if ($parent instanceof Arg) {
                $call = $parent->getAttribute('parent');

                if (! $call instanceof FuncCall || ! self::takesByValue($call, $parent)) {
                    return false;
                }
            } elseif (($parent instanceof ArrayItem && $parent->byRef) || ($parent instanceof FuncCall && $parent->name === $child) || $parent instanceof MethodCall
                || $parent instanceof NullsafeMethodCall || $parent instanceof StaticCall || $parent instanceof New_) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether an expression evaluates to a plain value from plain values only.
     *
     * @param  array<string, true>  $values
     * @param  list<string>  $globalWriters
     */
    public static function isPlain(Expr $expr, array $values, array $globalWriters): bool
    {
        $plain = static fn (?Node $node): bool => $node === null || ($node instanceof Expr && self::isPlain($node, $values, $globalWriters));

        return match (true) {
            $expr instanceof InterpolatedString => array_all($expr->parts, static fn (Node $part): bool => $part instanceof InterpolatedStringPart || $plain($part)),
            $expr instanceof Scalar => true,
            $expr instanceof ConstFetch => self::isPlainConstant($expr),
            $expr instanceof ClassConstFetch => $expr->class instanceof Name && $expr->name instanceof Identifier,
            $expr instanceof Variable => is_string($expr->name) && isset($values[$expr->name]),
            $expr instanceof Array_ => array_all($expr->items, static fn (ArrayItem $item): bool => ! $item->byRef && $plain($item->key) && $plain($item->value)),
            $expr instanceof ArrayDimFetch => $plain($expr->var) && $plain($expr->dim),
            $expr instanceof Assign, $expr instanceof AssignOp => self::isTarget($expr->var) && $plain($expr->expr),
            $expr instanceof BinaryOp => $plain($expr->left) && $plain($expr->right),
            $expr instanceof BooleanNot, $expr instanceof UnaryMinus, $expr instanceof UnaryPlus, $expr instanceof BitwiseNot => $plain($expr->expr),
            $expr instanceof Cast => ! $expr instanceof Object_ && ! $expr instanceof Unset_ && $plain($expr->expr),
            $expr instanceof Ternary => $plain($expr->cond) && $plain($expr->if) && $plain($expr->else),
            $expr instanceof Match_ => $plain($expr->cond) && array_all($expr->arms, static fn (MatchArm $arm): bool => array_all($arm->conds ?? [], $plain) && $plain($arm->body)),
            $expr instanceof Isset_ => array_all($expr->vars, $plain),
            $expr instanceof Empty_ => $plain($expr->expr),
            $expr instanceof FuncCall => self::isPlainCall($expr, $globalWriters) && array_all($expr->args, static fn (Node $arg): bool => $arg instanceof Arg && ! $arg->byRef && $plain($arg->value)),
            default => false,
        };
    }

    /**
     * Whether a variable stands where a plain variable may: the target of an assignment of a plain
     * value, or inside the plain value of an assignment or of an `if` condition.
     *
     * @param  array<string, true>  $values
     * @param  list<string>  $globalWriters
     */
    private static function isPlainOccurrence(Variable $variable, array $values, array $globalWriters): bool
    {
        $top = $variable;

        while (($parent = $top->getAttribute('parent')) instanceof Expr || $parent instanceof Arg || $parent instanceof ArrayItem || $parent instanceof MatchArm || $parent instanceof InterpolatedStringPart) {
            $top = $parent;
        }

        if (! $top instanceof Expr) {
            return false;
        }

        $parent = $top->getAttribute('parent');
        $isCondition = ($parent instanceof If_ || $parent instanceof ElseIf_) && $parent->cond === $top;

        return ($isCondition || ($parent instanceof Expression && ($top instanceof Assign || $top instanceof AssignOp))) && self::isPlain($top, $values, $globalWriters);
    }

    /** `true`, `false`, `null`, or a constant PHP itself defines with a scalar value: a `define()` can hold an object. */
    private static function isPlainConstant(ConstFetch $constant): bool
    {
        $name = $constant->name->toString();

        return in_array(strtolower($name), ['true', 'false', 'null'], true)
            || array_any(array_diff_key(get_defined_constants(true), ['user' => true]), static fn (array $constants): bool => array_key_exists($name, $constants) && is_scalar($constants[$name]));
    }

    /** Whether the variable is written: an assignment's target, or the array an assignment adds to. */
    private static function isAssigned(Variable $variable): bool
    {
        $target = $variable;

        while (($parent = $target->getAttribute('parent')) instanceof ArrayDimFetch && $parent->var === $target) {
            $target = $parent;
        }

        $parent = $target->getAttribute('parent');

        return ($parent instanceof Assign || $parent instanceof AssignOp) && $parent->var === $target;
    }

    /** Whether an assignment writes a variable, or an element of the array one holds. */
    private static function isTarget(Expr $target): bool
    {
        return $target instanceof Variable ? is_string($target->name) : $target instanceof ArrayDimFetch && self::isTarget($target->var);
    }

    /**
     * `env()`, or a function that changes no global state, takes nothing by reference and declares
     * a scalar return type: whatever it does, it hands out no object.
     *
     * @param  list<string>  $globalWriters
     */
    private static function isPlainCall(FuncCall $call, array $globalWriters): bool
    {
        if (! $call->name instanceof Name) {
            return false;
        }

        $name = strtolower($call->name->toString());

        if ($name === 'env') {
            return true;
        }

        if (in_array($name, $globalWriters, true) || ! function_exists($name)) {
            return false;
        }

        $function = new ReflectionFunction($name);
        $type = $function->getReturnType() ?? $function->getTentativeReturnType();
        $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];

        return ! array_any($function->getParameters(), static fn (ReflectionParameter $parameter): bool => $parameter->isPassedByReference())
            && array_all($types, static fn (mixed $type): bool => $type instanceof ReflectionNamedType && in_array($type->getName(), self::PLAIN_TYPES, true));
    }

    /** Whether the function a call names takes this argument by value. */
    private static function takesByValue(FuncCall $call, Arg $arg): bool
    {
        if (! $call->name instanceof Name || ! function_exists($call->name->toString())) {
            return false;
        }

        $parameters = new ReflectionFunction($call->name->toString())->getParameters();
        $position = array_search($arg, $call->args, true);
        $last = $parameters === [] ? null : $parameters[count($parameters) - 1];
        $parameter = $arg->name instanceof Identifier
            ? array_find($parameters, static fn (ReflectionParameter $parameter): bool => $parameter->getName() === $arg->name->toString())
            : ($parameters[(int) $position] ?? ($last?->isVariadic() === true ? $last : null));

        return $parameter instanceof ReflectionParameter && ! $parameter->isPassedByReference();
    }
}
