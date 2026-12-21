<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;

/**
 * The custom query builder and collection that a model has Eloquent build: the return type of its
 * `newEloquentBuilder()` or `newCollection()`, the class in `#[UseEloquentBuilder]` or
 * `#[CollectedBy]`, or the class in the static `$builder` or `$collectionClass`.
 *
 * @internal
 */
final class EloquentClasses
{
    private const array ATTRIBUTES = [
        'Illuminate\\Database\\Eloquent\\Attributes\\UseEloquentBuilder' => 'builder',
        'Illuminate\\Database\\Eloquent\\Attributes\\CollectedBy' => 'collection',
    ];

    private const array PROPERTIES = ['builder' => 'builder', 'collectionClass' => 'collection'];

    private const array HOOKS = ['newEloquentBuilder' => 'builder', 'newCollection' => 'collection'];

    /** @return array{builder: array{built: ?string, attribute: ?string, property: ?string}, collection: array{built: ?string, attribute: ?string, property: ?string}} the app class of each form */
    public static function namedBy(ClassLike $node): array
    {
        $named = ['builder' => ['built' => null, 'attribute' => null, 'property' => null], 'collection' => ['built' => null, 'attribute' => null, 'property' => null]];

        foreach (self::HOOKS as $name => $kind) {
            $returned = $node->getMethod($name)?->returnType;
            $named[$kind]['built'] = $returned instanceof Name ? self::appClass(AppFiles::resolveName($returned)) : null;
        }

        foreach ($node->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                $kind = self::ATTRIBUTES[AppFiles::resolveName($attribute->name)] ?? null;
                $argument = $attribute->args[0]->value ?? null;

                if ($kind !== null && $argument instanceof Expr) {
                    $named[$kind]['attribute'] = self::appClass(self::classNamedBy($argument));
                }
            }
        }

        foreach (self::PROPERTIES as $name => $kind) {
            $property = $node->getProperty($name);

            foreach ($property?->isStatic() === true ? $property->props : [] as $item) {
                if ($item->name->toString() === $name && $item->default instanceof Expr) {
                    $named[$kind]['property'] = self::appClass(self::classNamedBy($item->default));
                }
            }
        }

        return $named;
    }

    /** @return list<string> every app class the class names, in any form */
    public static function all(ClassLike $node): array
    {
        $classes = [];

        foreach (self::namedBy($node) as $forms) {
            array_push($classes, ...array_values(array_filter($forms, is_string(...))));
        }

        return array_values(array_unique($classes));
    }

    private static function classNamedBy(Expr $expr): ?string
    {
        if ($expr instanceof String_) {
            return ltrim($expr->value, '\\');
        }

        return $expr instanceof ClassConstFetch && $expr->class instanceof Name && $expr->name instanceof Identifier && $expr->name->toLowerString() === 'class'
            ? AppFiles::resolveName($expr->class)
            : null;
    }

    private static function appClass(?string $class): ?string
    {
        return $class !== null && AppNamespace::isInApp($class) ? $class : null;
    }
}
