<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support\Types;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use SanderMuller\Richter\Support\AppFiles;

/**
 * The class that a call asks the container for: `app(Post::class)`, `resolve(Post::class)`,
 * `$app->make(Post::class)`. Any class can have a `make()`, so the call has to be on the container by
 * one of its usual names.
 *
 * @internal
 */
final class ContainerRequest
{
    /** The variables, properties and functions that hold the container. */
    private const array CONTAINER_NAMES = ['app', 'application', 'container', 'laravel', 'getinstance', 'getcontainer', 'getapplication', 'getlaravel'];

    private const array CONTAINER_CLASSES = ['App', 'Illuminate\\Support\\Facades\\App', 'Illuminate\\Container\\Container', 'Illuminate\\Foundation\\Application'];

    public static function classOf(CallLike $call): ?Name
    {
        $name = match (true) {
            $call instanceof FuncCall, $call instanceof MethodCall, $call instanceof StaticCall => $call->name,
            default => null,
        };
        $asks = match (true) {
            $name instanceof Name => in_array($name->toLowerString(), ['app', 'resolve'], true),
            $name instanceof Identifier => in_array($name->toString(), ['make', 'makeWith'], true) && self::isOnContainer($call),
            default => false,
        };
        $argument = $asks ? ($call->getRawArgs()[0] ?? null) : null;
        $class = $argument instanceof Arg ? $argument->value : null;

        return $class instanceof ClassConstFetch && $class->class instanceof Name && $class->name instanceof Identifier && $class->name->toString() === 'class' ? $class->class : null;
    }

    private static function isOnContainer(CallLike $call): bool
    {
        if ($call instanceof StaticCall) {
            return $call->class instanceof Name && in_array(AppFiles::resolveName($call->class), self::CONTAINER_CLASSES, true);
        }

        $on = $call instanceof MethodCall ? $call->var : null;
        $name = match (true) {
            $on instanceof Variable, $on instanceof PropertyFetch, $on instanceof StaticPropertyFetch, $on instanceof MethodCall, $on instanceof StaticCall, $on instanceof FuncCall => $on->name,
            default => null,
        };

        return in_array(strtolower(is_string($name) ? $name : ($name instanceof Identifier || $name instanceof Name ? $name->toString() : '')), self::CONTAINER_NAMES, true);
    }
}
