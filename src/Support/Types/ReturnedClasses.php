<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support\Types;

use Closure;
use SanderMuller\Richter\Support\DispatchedElement;
use SanderMuller\Richter\Tracers\ClassHierarchyTracer;

/**
 * The classes of the objects that a method really returns, read from its `return` statements.
 *
 * A declared return type is only an upper bound. `make(): Job` that returns `new ImportJob()` gives an
 * `ImportJob`, and an application can declare many other classes under `Job`. So a `new` gives its
 * class, and a call gives what the called method returns, as far as the code can be followed. A value
 * that cannot be followed gives every class under its declared type.
 *
 * The answer must hold every class the method can return, because the caller drops all others. A
 * `return` that states no type at all, or a receiver that can also hold an unknown value, therefore
 * gives no answer, and the caller reads the declared type of the method itself.
 *
 * @internal
 */
final class ReturnedClasses
{
    /**
     * What each member and variable gave, for one question. One that is still being read gives nothing
     * more, so a method that calls itself ends.
     *
     * @var array<string, list<string>|null>
     */
    private array $read = [];

    /** @var array<string, true> the variables that the running certainty check already went into */
    private array $checked = [];

    /** @var array<string, list<string>|null> class => its concrete subtypes */
    private array $subtypes = [];

    public function __construct(
        private readonly ClassTypeIndex $classes,
        private readonly TypeResolver $types,
        private readonly ClassHierarchyTracer $hierarchy,
    ) {}

    /**
     * The classes that a call of the method on a value of this class can return, or null when the code
     * does not say.
     *
     * @return non-empty-list<string>|null
     */
    public function of(string $class, string $method): ?array
    {
        $this->read = [];
        $returned = array_values(array_unique($this->fromBodies($class, $method) ?? []));

        return $returned === [] ? null : $returned;
    }

    /**
     * The receiver can be any class under its type, and each can have a body of its own. A static call
     * on an abstract class runs the body of that class. `$this` in a trait is a class that uses the
     * trait, and that class can replace the method, so a trait gives no answer.
     *
     * @return list<string>|null
     */
    private function fromBodies(string $class, string $method): ?array
    {
        if ($this->classes->isTrait($class)) {
            return null;
        }

        $receivers = $this->concreteSubtypesOf($class) ?? [];

        if ($receivers !== [] && ! in_array($class, $receivers, true) && $this->classes->bodyOf($class, $method) !== null) {
            $receivers[] = $class;
        }

        return $receivers === [] ? null : $this->fromEach($receivers, function (string $receiver) use ($method): ?array {
            $body = $this->classes->bodyOf($receiver, $method);
            $returned = $body['returned'] ?? null;

            return $body !== null && $returned instanceof TypeTerm
                ? $this->once($body['member'], fn (): ?array => $this->fromTerm($returned))
                : null;
        });
    }

    /** @return list<string>|null */
    private function fromTerm(TypeTerm $term): ?array
    {
        return match ($term->kind) {
            TypeTerm::STATED => $term->exact ? array_map(static fn (ReceiverType $type): string => $type->class, $term->types) : $this->under($term->types),
            TypeTerm::ANY => $term->partial ? null : $this->fromEach($term->terms, $this->fromTerm(...)),
            TypeTerm::VARIABLE => $this->fromVariable($term),
            TypeTerm::STATIC_CALL => $this->fromCall(ReceiverType::object($term->class), $term->name),
            TypeTerm::CALL => $this->fromMethodCall($term),
            default => $this->isCertain($term) ? $this->under($this->types->typesOf($term)) : null,
        };
    }

    /** @return list<string>|null */
    private function fromVariable(TypeTerm $variable): ?array
    {
        $scope = $variable->scope;

        return $scope instanceof VariableScope && $scope->knowsAll($variable->name)
            ? $this->once($this->keyOf($scope, $variable->name), fn (): ?array => $this->fromEach($scope->bindingsOf($variable->name), $this->fromTerm(...)))
            : null;
    }

    /** @return list<string>|null */
    private function fromMethodCall(TypeTerm $call): ?array
    {
        $receiver = $call->terms[0];

        // `new ImportJob()->onQueue('low')` is the job itself.
        if (DispatchedElement::isJobFluent($call->name)) {
            $jobs = $this->fromTerm($receiver);

            if ($jobs !== null && array_all($jobs, static fn (string $job): bool => DispatchedElement::keepsJob($job, [$call->name]))) {
                return $jobs;
            }
        }

        return $this->isCertain($receiver)
            ? $this->fromEach($this->types->typesOf($receiver), fn (ReceiverType $on): ?array => $this->fromCall($on, $call->name))
            : null;
    }

    /** @return list<string>|null */
    private function fromCall(ReceiverType $on, string $method): ?array
    {
        return $on->kind === ReceiverType::OBJECT && ! $this->classes->isTrait($on->class)
            ? $this->fromBodies($on->class, $method) ?? $this->under($this->classes->returnOf($on->class, $method) ?? [])
            : null;
    }

    /**
     * Every class that a value of these declared types can be.
     *
     * @param  list<ReceiverType>  $types
     * @return list<string>|null
     */
    private function under(array $types): ?array
    {
        return $types === [] ? null : $this->fromEach(
            $types,
            fn (ReceiverType $type): ?array => $type->kind === ReceiverType::OBJECT ? $this->concreteSubtypesOf($type->class) : null,
        );
    }

    /** @return list<string>|null */
    private function concreteSubtypesOf(string $class): ?array
    {
        if (! array_key_exists($class, $this->subtypes)) {
            $this->subtypes[$class] = $this->hierarchy->concreteSubtypesOf($class);
        }

        return $this->subtypes[$class];
    }

    /**
     * Whether the types of a term are every type its value can have. A step of a call chain counts only
     * when the value it reads has one type, because another type there could lead to an unknown value.
     */
    private function isCertain(TypeTerm $term): bool
    {
        $this->checked = [];

        return $this->holdsNoUnknown($term);
    }

    /** One unknown value anywhere below the term decides, so each variable is read once. */
    private function holdsNoUnknown(TypeTerm $term): bool
    {
        if ($term->kind === TypeTerm::ANY) {
            return ! $term->partial && array_all($term->terms, $this->holdsNoUnknown(...));
        }

        if ($term->kind !== TypeTerm::VARIABLE) {
            return $this->types->typesOf($term) !== []
                && array_all($term->terms, fn (TypeTerm $read): bool => count($this->types->typesOf($read)) === 1 && $this->holdsNoUnknown($read));
        }

        $scope = $term->scope;

        if (! $scope instanceof VariableScope || ! $scope->knowsAll($term->name)) {
            return false;
        }

        $key = $this->keyOf($scope, $term->name);

        if (isset($this->checked[$key])) {
            return true;
        }

        $this->checked[$key] = true;

        return array_all($scope->bindingsOf($term->name), $this->holdsNoUnknown(...));
    }

    /**
     * The classes of every value together, or null when one of them is unknown.
     *
     * @template T
     *
     * @param  list<T>  $values
     * @param  Closure(T): (list<string>|null)  $classesOf
     * @return list<string>|null
     */
    private function fromEach(array $values, Closure $classesOf): ?array
    {
        $all = [];

        foreach ($values as $value) {
            $classes = $classesOf($value);

            if ($classes === null) {
                return null;
            }

            $all = [...$all, ...$classes];
        }

        return $all;
    }

    /**
     * @param  Closure(): (list<string>|null)  $read
     * @return list<string>|null
     */
    private function once(string $key, Closure $read): ?array
    {
        if (! array_key_exists($key, $this->read)) {
            $this->read[$key] = [];
            $this->read[$key] = $read();
        }

        return $this->read[$key];
    }

    private function keyOf(VariableScope $scope, string $name): string
    {
        return spl_object_id($scope) . '$' . $name;
    }
}
