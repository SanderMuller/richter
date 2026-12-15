<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support\Types;

/**
 * Every value that one function body binds to each of its variables, in no order. A variable the code
 * binds twice can hold either value, and a call on it can run either method.
 *
 * @internal
 */
final class VariableScope
{
    /** @var array<string, list<TypeTerm>> */
    private array $bindings = [];

    /** @var array<string, true> the variables that can also hold a value with no known type */
    private array $partial = [];

    private bool $openToAnyWrite = false;

    /** @param  self|null  $outer  the scope an arrow function reads its other variables from */
    public function __construct(private readonly ?self $outer = null) {}

    /** A null term binds a value with no known type. It still hides the outer variable. */
    public function bind(string $name, ?TypeTerm $term): void
    {
        $this->bindings[$name] = [...$this->bindings[$name] ?? [], ...$term instanceof TypeTerm ? [$term] : []];

        if (! $term instanceof TypeTerm) {
            $this->partial[$name] = true;
        }
    }

    /** The body writes a variable whose name it does not show, so each one can hold another value. */
    public function openToAnyWrite(): void
    {
        $this->openToAnyWrite = true;
    }

    /** @return list<TypeTerm> */
    public function bindingsOf(string $name): array
    {
        return $this->bindings[$name] ?? $this->outer?->bindingsOf($name) ?? [];
    }

    /** Whether the bindings are every value the variable can hold. */
    public function knowsAll(string $name): bool
    {
        return ! $this->openToAnyWrite && (isset($this->bindings[$name]) ? ! isset($this->partial[$name]) : $this->outer?->knowsAll($name) ?? false);
    }
}
