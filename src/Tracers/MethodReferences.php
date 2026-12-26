<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\LoadableClass;

/**
 * The names, the calls and the classes that one method body holds, read in one descent for
 * {@see ReferenceEdgeTracer}. Pre-order, so each list keeps the order of the source.
 *
 * @internal
 */
final class MethodReferences extends NodeVisitorAbstract
{
    /** @var list<Name> */
    public array $names = [];

    /** @var list<MethodCall|StaticCall> */
    public array $calls = [];

    /** @var list<Name> the classes after `new` or in `throw_if()` and `throw_unless()`, and `self`, `static` or `parent` in a call such as `app(static::class)` */
    public array $built = [];

    /** @var list<Name> the classes in `app(CheckStock::class)` and in a list such as `[CheckStock::class]` */
    public array $named = [];

    private function __construct() {}

    public static function in(ClassMethod $method): self
    {
        $references = new self();
        new NodeTraverser($references)->traverse([$method]);

        return $references;
    }

    public function enterNode(Node $node): null
    {
        if ($node instanceof Name) {
            $this->names[] = $node;
        } elseif ($node instanceof MethodCall || $node instanceof StaticCall) {
            $this->calls[] = $node;
        } elseif ($node instanceof New_ && $node->class instanceof Name) {
            $this->built[] = $node->class;
        }

        $thrown = $this->thrownBy($node);

        if ($thrown instanceof Name) {
            $this->built[] = $thrown;
        }

        $resolved = $this->resolvedBy($node);

        if ($resolved instanceof Name) {
            $resolved->isSpecialClassName() ? $this->built[] = $resolved : $this->named[] = $resolved;
        }

        if ($node instanceof Array_ && ! $this->isCallable($node)) {
            foreach ($node->items as $item) {
                $class = $this->classNamedBy($item->value);

                if ($class instanceof Name && ! $class->isSpecialClassName()) {
                    $this->named[] = $class;
                }
            }
        }

        return null;
    }

    /** The exception that `throw_if($closed, ShelfIsClosed::class)` builds. */
    private function thrownBy(Node $node): ?Name
    {
        if (! $node instanceof FuncCall || ! $node->name instanceof Name || ! in_array($node->name->toString(), ['throw_if', 'throw_unless'], strict: true)) {
            return null;
        }

        $arguments = array_filter($node->getRawArgs(), static fn (Node $argument): bool => $argument instanceof Arg);
        $exception = array_find($arguments, static fn (Arg $argument): bool => $argument->name?->toString() === 'exception') ?? $arguments[1] ?? null;

        return $exception === null ? null : $this->classNamedBy($exception->value);
    }

    /** The class in a call that can give it to the container, such as `app(static::class)`. By name alone, so another `make()` counts too. */
    private function resolvedBy(Node $node): ?Name
    {
        $name = $node instanceof FuncCall || $node instanceof MethodCall || $node instanceof StaticCall ? $node->name : null;

        if ((! $name instanceof Name && ! $name instanceof Identifier) || ! in_array($name->toString(), ['app', 'resolve', 'make', 'makeWith'], strict: true)) {
            return null;
        }

        $argument = $node instanceof CallLike ? ($node->getRawArgs()[0] ?? null) : null;

        return $argument instanceof Arg ? $this->classNamedBy($argument->value) : null;
    }

    /** `[CheckStock::class, 'run']` names the method itself. */
    private function isCallable(Array_ $list): bool
    {
        [$first, $second] = count($list->items) === 2 ? [$list->items[0]->value, $list->items[1]->value] : [null, null];
        $class = $first instanceof Expr ? $this->classNamedBy($first) : null;

        return $class instanceof Name && $second instanceof String_ && LoadableClass::exists(AppFiles::resolveName($class)) && method_exists(AppFiles::resolveName($class), $second->value);
    }

    private function classNamedBy(Expr $value): ?Name
    {
        return $value instanceof ClassConstFetch && $value->class instanceof Name && $value->name instanceof Identifier && $value->name->toString() === 'class' ? $value->class : null;
    }
}
