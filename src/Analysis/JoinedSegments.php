<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;

/**
 * What `implode('/', ['posts', $id])` and `url('/posts', [$id])` join with a slash, for
 * {@see BuiltUrlPatterns}.
 *
 * @internal
 */
final class JoinedSegments
{
    /**
     * Empty for any other node, for an `implode()` of a list that is not written out, and for a URL with
     * no parameters.
     *
     * @return list<Expr|ArrayItem> an `ArrayItem` for a part that can be absent
     */
    public static function in(Node $node): array
    {
        if (! $node instanceof FuncCall && ! $node instanceof StaticCall) {
            return [];
        }

        $function = $node instanceof FuncCall && $node->name instanceof Name ? $node->name->getLast() : null;
        $arguments = self::argumentsOf($node);

        if ($function === 'implode' || $function === 'join') {
            [$separator, $joined] = [$arguments[0] ?? $arguments['separator'] ?? null, $arguments[1] ?? $arguments['array'] ?? null];

            return $separator instanceof String_ && $separator->value === '/' && $joined instanceof Array_ ? self::segmentsOf($joined) : [];
        }

        $path = $arguments[0] ?? $arguments['path'] ?? null;
        $extra = $arguments[1] ?? $arguments['parameters'] ?? $arguments['extra'] ?? null;

        if (! $path instanceof Expr || ! $extra instanceof Expr || ($function !== 'url' && ! self::isUrlFacade($node))) {
            return [];
        }

        $segments = self::segmentsOf($extra);

        return $segments === [] ? [] : [$path, ...$segments];
    }

    private static function isUrlFacade(Node $node): bool
    {
        return $node instanceof StaticCall && $node->class instanceof Name && $node->class->getLast() === 'URL' && $node->name instanceof Identifier && $node->name->toString() === 'to';
    }

    /** @return array<int|string, Expr> by position, or by name for a named one */
    private static function argumentsOf(FuncCall|StaticCall $call): array
    {
        $arguments = [];

        foreach ($call->getRawArgs() as $position => $argument) {
            if ($argument instanceof Arg) {
                $arguments[$argument->name?->toString() ?? $position] = $argument->value;
            }
        }

        return $arguments;
    }

    /** @return list<Expr|ArrayItem> */
    private static function segmentsOf(Expr $value): array
    {
        return match (true) {
            $value instanceof Array_ => array_values(array_map(static fn (ArrayItem $item): Expr|ArrayItem => $item->unpack ? $item : $item->value, $value->items)),
            $value instanceof ConstFetch && $value->name->toLowerString() === 'null' => [],
            $value instanceof String_, $value instanceof Int_, $value instanceof InterpolatedString, $value instanceof Concat => [$value],
            // It can hold null or an empty list.
            default => [new ArrayItem($value)],
        };
    }
}
