<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support\Types;

/**
 * How to work out the type of one expression, kept until every file is read: `$post->author()` is the
 * call `author` on the variable `post`. {@see TypeResolver} turns a term into types.
 *
 * @internal
 */
final readonly class TypeTerm
{
    public const string STATED = 'stated';

    public const string VARIABLE = 'variable';

    public const string ANY = 'any';

    public const string PROPERTY = 'property';

    public const string CALL = 'call';

    public const string STATIC_CALL = 'static-call';

    public const string CONSTANT = 'constant';

    public const string ELEMENT = 'element';

    public const string CALLBACK_VALUE = 'callback-value';

    /**
     * @param  list<ReceiverType>  $types
     * @param  list<self>  $terms  the terms this one reads from
     * @param  bool  $exact  whether the value is an object of the stated class itself, as `new Post()`
     *   is, and not of a subclass
     * @param  bool  $partial  whether the expression can also hold a value that no term describes
     */
    private function __construct(
        public string $kind,
        public array $types = [],
        public array $terms = [],
        public string $name = '',
        public string $class = '',
        public ?VariableScope $scope = null,
        public bool $exact = false,
        public bool $partial = false,
    ) {}

    /** @param  list<ReceiverType>  $types */
    public static function stated(array $types): self
    {
        return new self(self::STATED, types: $types);
    }

    /** A value that `new` builds, so its class is known and not only an upper bound. */
    public static function built(string $class): self
    {
        return new self(self::STATED, types: [ReceiverType::object($class)], exact: true);
    }

    /** `null`, or a `throw`: an expression that gives no object at all. */
    public static function nothing(): self
    {
        return new self(self::ANY);
    }

    public static function variable(VariableScope $scope, string $name): self
    {
        return new self(self::VARIABLE, name: $name, scope: $scope);
    }

    /**
     * One of several values, such as the arms of a `match`. Null when nothing is known about any.
     *
     * @param  list<self|null>  $terms
     */
    public static function any(array $terms): ?self
    {
        $known = array_values(array_filter($terms, static fn (?self $term): bool => $term instanceof self));
        $partial = count($known) !== count($terms);

        return $known === [] || (count($known) === 1 && ! $partial)
            ? ($known[0] ?? null)
            : new self(self::ANY, terms: $known, partial: $partial);
    }

    public static function property(self $on, string $name): self
    {
        return new self(self::PROPERTY, terms: [$on], name: $name);
    }

    public static function call(self $on, string $name): self
    {
        return new self(self::CALL, terms: [$on], name: $name);
    }

    public static function staticCall(string $class, string $name): self
    {
        return new self(self::STATIC_CALL, name: $name, class: $class);
    }

    public static function constant(string $class, string $name): self
    {
        return new self(self::CONSTANT, name: $name, class: $class);
    }

    /** One item of a list: a `foreach` value, or `$posts[0]`. */
    public static function element(self $of): self
    {
        return new self(self::ELEMENT, terms: [$of]);
    }

    /** The first argument that a call such as `$posts->map(...)` passes to the closure it is given. */
    public static function callbackValue(self $on, string $name): self
    {
        return new self(self::CALLBACK_VALUE, terms: [$on], name: $name);
    }
}
