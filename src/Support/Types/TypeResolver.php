<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support\Types;

use SanderMuller\Richter\Support\RelationIndex;
use WeakMap;

/**
 * Works out the types a {@see TypeTerm} can have, once every file is collected. A part that states no
 * app type gives nothing, and the rest of the expression still counts.
 *
 * @internal
 */
final class TypeResolver
{
    /** Calls that pass their closure the whole list or query, not one item of it. */
    private const array PASSES_ITSELF = ['pipe', 'tap', 'when', 'unless', 'whenEmpty', 'whenNotEmpty', 'unlessEmpty', 'unlessNotEmpty'];

    /** Calls on a query that run it in parts. */
    private const array PASSES_MODEL = ['each', 'eachById'];

    private const array PASSES_MODELS = ['chunk', 'chunkById', 'chunkByIdDesc'];

    /** @var WeakMap<VariableScope, array<string, list<ReceiverType>>> the variables already worked out */
    private WeakMap $variables;

    public function __construct(private readonly ClassTypeIndex $classes, private readonly RelationIndex $relations)
    {
        $this->variables = new WeakMap();
    }

    /** @return list<ReceiverType> */
    public function typesOf(TypeTerm $term): array
    {
        return match ($term->kind) {
            TypeTerm::STATED => $term->types,
            TypeTerm::VARIABLE => $term->scope instanceof VariableScope ? $this->variable($term->scope, $term->name) : [],
            TypeTerm::STATIC_CALL => $this->staticResult($term->class, $term->name),
            TypeTerm::CONSTANT => $this->classes->isEnumCase($term->class, $term->name) ? [ReceiverType::object($term->class)] : [],
            default => $this->derived($term),
        };
    }

    /**
     * Whether the value can also be something that {@see typesOf()} leaves out.
     *
     * @param  array<string, true>  $read  the variables already read, so that each is read once
     */
    public function hasUnknownPart(TypeTerm $term, array &$read = []): bool
    {
        $terms = $term->terms;

        if ($term->scope instanceof VariableScope) {
            if (! $term->scope->knowsAll($term->name)) {
                return true;
            }

            $variable = spl_object_id($term->scope) . $term->name;
            $terms = isset($read[$variable]) ? [] : $term->scope->bindingsOf($term->name);
            $read[$variable] = true;
        }

        return $term->partial
            || (! in_array($term->kind, [TypeTerm::ANY, TypeTerm::VARIABLE], true) && $this->typesOf($term) === [])
            || array_any($term->terms, fn (TypeTerm $read): bool => array_any($this->typesOf($read), fn (ReceiverType $on): bool => $this->follow($term, $on) === []))
            || array_any($terms, function (TypeTerm $part) use (&$read): bool {
                return $this->hasUnknownPart($part, $read);
            });
    }

    /**
     * The types that follow from the types of the terms this one reads.
     *
     * @return list<ReceiverType>
     */
    private function derived(TypeTerm $term): array
    {
        $types = [];

        foreach ($term->terms as $read) {
            foreach ($this->typesOf($read) as $type) {
                array_push($types, ...$this->follow($term, $type));
            }
        }

        return ReceiverType::unique($types);
    }

    /** @return list<ReceiverType> what the term gives on one of the types that it reads */
    private function follow(TypeTerm $term, ReceiverType $on): array
    {
        return $on->kind === ReceiverType::UNKNOWN ? [$on] : match ($term->kind) {
            TypeTerm::PROPERTY => $this->property($on, $term->name),
            TypeTerm::CALL => $this->result($on, $term->name),
            TypeTerm::ELEMENT => $on->kind === ReceiverType::MANY ? [ReceiverType::object($on->class)] : [],
            TypeTerm::CALLBACK_VALUE => $this->callbackValue($on, $term->name),
            default => [$on],
        };
    }

    /**
     * A variable can be bound to a value that reads the variable itself (`$post = $post->fresh()`).
     * That inner read answers with the bindings worked out so far.
     *
     * @return list<ReceiverType>
     */
    private function variable(VariableScope $scope, string $name): array
    {
        $known = $this->variables[$scope] ?? [];

        if (isset($known[$name])) {
            return $known[$name];
        }

        $types = [];

        foreach ($scope->bindingsOf($name) as $binding) {
            $this->variables[$scope] = [...$this->variables[$scope] ?? [], $name => $types];
            $types = ReceiverType::unique([...$types, ...$this->typesOf($binding)]);
        }

        $this->variables[$scope] = [...$this->variables[$scope] ?? [], $name => $types];

        return $types;
    }

    /** @return list<ReceiverType> */
    private function property(ReceiverType $on, string $name): array
    {
        // `$posts->each->archive()` calls `archive()` on each item.
        if ($on->kind === ReceiverType::MANY) {
            return [ReceiverType::object($on->class)];
        }

        if ($on->kind !== ReceiverType::OBJECT) {
            return [];
        }

        $relation = $this->relations->relationOf($on->class, $name);

        if ($relation !== null) {
            return [$relation['toMany'] ? ReceiverType::many($relation['related']) : ReceiverType::object($relation['related'])];
        }

        return $this->classes->propertyOf($on->class, $name);
    }

    /** @return list<ReceiverType> */
    private function result(ReceiverType $on, string $method): array
    {
        if ($on->kind === ReceiverType::OBJECT) {
            $relation = $this->relations->relationOf($on->class, $method);

            return $relation !== null
                ? [ReceiverType::relation($on->class, $relation['related'], $relation['pivot'] ?? '')]
                : $this->classes->returnOf($on->class, $method) ?? $this->forwarded($on->class, $method) ?? FrameworkReturns::of($on, $method);
        }

        $custom = $this->customResult($on, $method);

        if ($custom !== []) {
            return $custom;
        }

        // A scope hands the query back, whatever it is called on.
        return $on->kind !== ReceiverType::MANY && $this->relations->scopeOf($on->class, $method) !== null
            ? [$on]
            : FrameworkReturns::of($on, $method);
    }

    /** @return list<ReceiverType> */
    private function callbackValue(ReceiverType $on, string $method): array
    {
        return match (true) {
            in_array($method, self::PASSES_ITSELF, true) => [$on],
            // The first argument of `reduce()` is what the closure returned before.
            $on->kind === ReceiverType::OBJECT, str_starts_with($method, 'reduce') => [],
            $on->kind === ReceiverType::MANY, in_array($method, self::PASSES_MODEL, true) => [ReceiverType::object($on->class)],
            in_array($method, self::PASSES_MODELS, true) => [ReceiverType::many($on->class)],
            default => [],
        };
    }

    /** @return list<ReceiverType> */
    private function staticResult(string $class, string $method): array
    {
        if ($this->classes->isEnum($class) && in_array($method, ['from', 'tryFrom', 'cases'], true)) {
            return [$method === 'cases' ? ReceiverType::many($class) : ReceiverType::object($class)];
        }

        if ($this->relations->scopeOf($class, $method) !== null) {
            return [ReceiverType::builder($class)];
        }

        return $this->classes->returnOf($class, $method) ?? $this->forwarded($class, $method) ?? FrameworkReturns::of(ReceiverType::object($class), $method);
    }

    /**
     * What a method of the custom builder or collection returns. Its own class is the query or the
     * list it was called on, so the chain keeps the model.
     *
     * @return list<ReceiverType>
     */
    private function customResult(ReceiverType $on, string $method): array
    {
        $custom = $this->classes->customClassOf($on);
        $returned = $custom === null ? [] : $this->classes->returnOf($custom, $method) ?? [];

        return array_map(static fn (ReceiverType $type): ReceiverType => $type->kind === ReceiverType::OBJECT && $type->class === $custom ? $on : $type, $returned);
    }

    /**
     * The result of a builder method that the model passes on. Null when it passes on none, or when
     * the method states no app type, so that the framework's type can still count.
     *
     * @return list<ReceiverType>|null
     */
    private function forwarded(string $model, string $method): ?array
    {
        $result = $this->classes->forwardedTo($model, $method) === null ? [] : $this->customResult(ReceiverType::builder($model), $method);

        return $result === [] ? null : $result;
    }
}
