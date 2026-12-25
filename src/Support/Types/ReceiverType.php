<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support\Types;

/**
 * What a value in the app's code can be, as far as it matters for the next call on it: an app object,
 * a query builder or a relation that leads to a model, or a list of app objects.
 *
 * @internal
 */
final readonly class ReceiverType
{
    public const string OBJECT = 'object';

    public const string BUILDER = 'builder';

    public const string RELATION = 'relation';

    public const string MANY = 'many';

    /** `static` or `$this` in a declaration: the class of the value the member is read on. */
    public const string RECEIVER = 'receiver';

    /** The part of a union that names a type outside the app. The value can be an object no other part describes. */
    public const string UNKNOWN = 'unknown';

    private function __construct(public string $kind, public string $class, public string $owner = '', public string $pivot = '') {}

    public static function object(string $class): self
    {
        return new self(self::OBJECT, $class);
    }

    public static function builder(string $model): self
    {
        return new self(self::BUILDER, $model);
    }

    /** The relation object of a relation method: `$owner` declares it, `$related` is the model it loads, `$pivot` the class of its rows. */
    public static function relation(string $owner, string $related, string $pivot = ''): self
    {
        return new self(self::RELATION, $related, $owner, $pivot);
    }

    public static function many(string $class): self
    {
        return new self(self::MANY, $class);
    }

    public static function unknown(): self
    {
        return new self(self::UNKNOWN, '');
    }

    public static function receiver(): self
    {
        return new self(self::RECEIVER, '');
    }

    /** This type read on a value of the given class, with `static` filled in. */
    public function on(string $class): self
    {
        return $this->kind === self::RECEIVER ? self::object($class) : $this;
    }

    /**
     * @param  list<self>  $types
     * @return list<self>
     */
    public static function unique(array $types): array
    {
        $unique = [];

        foreach ($types as $type) {
            $unique["{$type->kind} {$type->class} {$type->owner} {$type->pivot}"] = $type;
        }

        return array_values($unique);
    }
}
