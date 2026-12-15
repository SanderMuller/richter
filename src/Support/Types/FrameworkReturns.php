<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support\Types;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder as BaseBuilder;
use ReflectionMethod;
use SanderMuller\Richter\Support\LoadableClass;

/**
 * What a framework method returns in terms of the value it is called on. Laravel writes that in its
 * own docblocks: `@return $this` on `forceFill()`, `@return TModel` on the builder's `create()`,
 * `@return TDeclaringModel` on `associate()`. Reading them keeps this current with the Laravel version
 * the project runs, where a list of method names would not be.
 *
 * @internal
 */
final class FrameworkReturns
{
    /** The relations in the order a method is looked up, because the relation index keeps no kind. */
    private const array RELATIONS = [
        BelongsTo::class,
        HasMany::class,
        HasOne::class,
        BelongsToMany::class,
        MorphTo::class,
        HasManyThrough::class,
        ...self::QUERIES,
    ];

    /** Eloquent forwards a method its builder does not have, such as `orderBy()`, to the base query. */
    private const array QUERIES = [Builder::class, BaseBuilder::class];

    /** The names Laravel's docblocks use for the model or the item that the object holds. */
    private const string ELEMENT = '/^(?:TModel|TRelatedModel|TValue)$/';

    /** @var array<string, list<string>> `Class::method` => the {@see ReceiverType} kinds it returns, or `declaring` */
    private static array $marks = [];

    /**
     * The result of a call on this value, when the app does not declare the method.
     *
     * @return list<ReceiverType>
     */
    public static function of(ReceiverType $type, string $method): array
    {
        return match ($type->kind) {
            ReceiverType::OBJECT => self::ofObject($type, $method),
            ReceiverType::BUILDER => self::apply(self::marks(self::QUERIES, $method), $type),
            ReceiverType::RELATION => self::apply(self::marks(self::RELATIONS, $method), $type),
            ReceiverType::MANY => self::apply(self::marks([Collection::class], $method), $type),
            default => [],
        };
    }

    /** @return list<ReceiverType> */
    private static function ofObject(ReceiverType $type, string $method): array
    {
        if (! LoadableClass::exists($type->class)) {
            return [];
        }

        if (method_exists($type->class, $method)) {
            return self::apply(self::marks([$type->class], $method), $type);
        }

        // Eloquent forwards a method the model does not have to a new query.
        return is_subclass_of($type->class, Model::class) ? self::of(ReceiverType::builder($type->class), $method) : [];
    }

    /**
     * @param  list<string>  $marks
     * @return list<ReceiverType>
     */
    private static function apply(array $marks, ReceiverType $on): array
    {
        return array_map(static fn (string $mark): ReceiverType => match ($mark) {
            ReceiverType::RECEIVER => $on,
            ReceiverType::BUILDER => ReceiverType::builder($on->class),
            ReceiverType::MANY => ReceiverType::many($on->class),
            'declaring' => ReceiverType::object($on->owner === '' ? $on->class : $on->owner),
            default => ReceiverType::object($on->class),
        }, $marks);
    }

    /**
     * @param  list<string>  $classes  the first one that has the method answers
     * @return list<string>
     */
    private static function marks(array $classes, string $method): array
    {
        foreach ($classes as $class) {
            if (LoadableClass::exists($class) && method_exists($class, $method)) {
                return self::$marks["{$class}::{$method}"] ??= self::read($class, $method);
            }
        }

        return [];
    }

    /** @return list<string> */
    private static function read(string $class, string $method): array
    {
        $reflection = new ReflectionMethod($class, $method);
        $marks = (string) $reflection->getReturnType() === 'static' ? [ReceiverType::RECEIVER] : [];

        foreach (TypeSyntax::tags((string) $reflection->getDocComment(), 'return') as $text) {
            // A conditional type names its parameter first: `($id is array ? Collection<int, TModel> : TModel)`.
            $type = preg_match('/^\(\$\w+ is .*? \? (.*)\)/', $text, $match) === 1 ? $match[1] : TypeSyntax::leading($text);

            foreach (self::alternatives($type) as $alternative) {
                $marks[] = self::mark($alternative);
            }
        }

        return array_values(array_unique(array_filter($marks, is_string(...))));
    }

    /** @return list<string> */
    private static function alternatives(string $type): array
    {
        $alternatives = [];

        foreach (TypeSyntax::split($type, '|&:') as $part) {
            $part = ltrim($part, '?');
            $alternatives = [...$alternatives, ...str_starts_with($part, '(') && str_ends_with($part, ')') ? self::alternatives(substr($part, 1, -1)) : [$part]];
        }

        return $alternatives;
    }

    private static function mark(string $type): ?string
    {
        [$base, $arguments] = TypeSyntax::generic($type);
        $value = $arguments === [] ? null : TypeSyntax::split($arguments[count($arguments) - 1], '|&')[0] ?? null;
        $holdsElement = $value !== null && ($value === 'static' || preg_match(self::ELEMENT, $value) === 1);

        return match (true) {
            $type === '$this', $type === 'static', $type === 'self' => ReceiverType::RECEIVER,
            $type === 'TDeclaringModel' => 'declaring',
            preg_match(self::ELEMENT, $type) === 1 => ReceiverType::OBJECT,
            str_ends_with($type, 'Paginator') => ReceiverType::MANY,
            ! $holdsElement, $base === 'class-string' => null,
            // `static<int, TValue>` is the same collection; `static<int, static>` is a list of them.
            $base === 'static' => $value === 'static' ? null : ReceiverType::RECEIVER,
            str_ends_with($base, 'Builder') => ReceiverType::BUILDER,
            default => ReceiverType::MANY,
        };
    }
}
