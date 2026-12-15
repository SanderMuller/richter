<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support\Types;

use Closure;
use PhpParser\Node\ComplexType;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\UnionType;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\AppNamespace;

/**
 * The app types that one file's declarations and docblocks name. A union gives every app class in it,
 * because the reader draws calls that can happen: a call on `Post|Comment` can run either method.
 * Builtins and vendor classes give nothing, except a container or a query builder whose argument is an
 * app class (`list<Post>`, `Builder<Post>`). In a union a vendor class gives {@see ReceiverType::UNKNOWN},
 * so that the app classes next to it do not read as every class the value can have.
 *
 * @internal
 */
final readonly class TypeReader
{
    /** Containers whose value type is their second argument, or their only one, besides the collection and paginator classes. */
    private const array CONTAINERS = ['list', 'non-empty-list', 'array', 'non-empty-array', 'iterable', 'traversable', 'iterator', 'iteratoraggregate', 'generator'];

    /** The docblock names of a value that is no object. */
    private const array NO_OBJECT = ['null', 'void', 'never', 'int', 'integer', 'float', 'double', 'string', 'bool', 'boolean', 'true', 'false', 'array', 'iterable', 'callable', 'scalar', 'numeric', 'resource'];

    /** @param  array<string, string>  $aliases  lowercased alias => FQCN, from the file's `use` statements */
    public function __construct(private array $aliases, private string $namespace) {}

    /** @return list<ReceiverType> */
    public function native(Identifier|Name|ComplexType|null $type): array
    {
        if ($type instanceof NullableType) {
            return $this->native($type->type);
        }

        if ($type instanceof UnionType) {
            $types = [];

            foreach ($type->types as $part) {
                $found = $this->native($part);
                $canBeObject = ! $part instanceof Identifier || $part->toLowerString() === 'object';
                $types = [...$types, ...$found === [] && $canBeObject ? [ReceiverType::unknown()] : $found];
            }

            return $types;
        }

        if ($type instanceof IntersectionType) {
            return array_merge(...array_map($this->native(...), array_values($type->types)));
        }

        if (! $type instanceof Name) {
            return [];
        }

        return match ($type->toLowerString()) {
            'self', 'static' => [ReceiverType::receiver()],
            'parent' => [],
            default => $this->appObject(AppFiles::resolveName($type)),
        };
    }

    /**
     * The types of each parameter, from its declaration and from the `@param` tags.
     *
     * @param  array<Param>  $params
     * @return array<string, list<ReceiverType>> parameter name => types
     */
    public function parameters(array $params, ?string $docblock): array
    {
        $documented = $docblock === null ? [] : $this->named($docblock, 'param');
        $types = [];

        foreach ($params as $param) {
            $name = $param->var instanceof Variable && is_string($param->var->name) ? $param->var->name : null;

            if ($name === null) {
                continue;
            }

            $declared = $this->native($param->type);

            // Inside the method a variadic parameter is the list of what was passed.
            $types[$name] = ReceiverType::unique([
                ...$param->variadic ? $this->listOf($declared) : $declared,
                ...$param->variadic ? $this->listOf($documented[$name] ?? []) : $documented[$name] ?? [],
            ]);
        }

        return $types;
    }

    /**
     * The tags of the form `@tag Type $name`.
     *
     * @return array<string, list<ReceiverType>> name => types
     */
    public function named(string $docblock, string $tag): array
    {
        $types = [];

        foreach (TypeSyntax::tags($docblock, $tag) as $text) {
            $type = TypeSyntax::leading($text);

            if (preg_match('/^\s*(?:&|\.\.\.)*\$(\w+)/', substr($text, strlen($type)), $match) === 1) {
                $types[$match[1]] = [...$types[$match[1]] ?? [], ...$this->documented($type)];
            }
        }

        return $types;
    }

    /**
     * The types of a tag that names no variable, such as `@return Type`.
     *
     * @return list<ReceiverType>
     */
    public function unnamed(string $docblock, string $tag): array
    {
        $types = [];

        foreach (TypeSyntax::tags($docblock, $tag) as $text) {
            $type = TypeSyntax::leading($text);

            if (! str_starts_with(ltrim(substr($text, strlen($type))), '$')) {
                $types = [...$types, ...$this->documented($type)];
            }
        }

        return $types;
    }

    /** @return list<ReceiverType> */
    private function documented(string $type): array
    {
        $types = [];
        $parts = TypeSyntax::split($type, '|&');

        foreach ($parts as $part) {
            $part = ltrim($part, '?');
            $found = $this->documentedPart($part);
            $types = [...$types, ...$found === [] && count($parts) > 1 && ! in_array(strtolower($part), self::NO_OBJECT, true) ? [ReceiverType::unknown()] : $found];
        }

        return $types;
    }

    /** @return list<ReceiverType> */
    private function documentedPart(string $type): array
    {
        if (in_array(strtolower($type), ['mixed', 'object', ...self::NO_OBJECT], true)) {
            return [];
        }

        if (str_ends_with($type, '[]')) {
            return $this->listOf($this->documented(substr($type, 0, -2)));
        }

        if (str_starts_with($type, '(') && str_ends_with($type, ')')) {
            return $this->documented(substr($type, 1, -1));
        }

        [$base, $arguments] = TypeSyntax::generic($type);

        if ($arguments === []) {
            return match (strtolower($type)) {
                'static', '$this', 'self' => [ReceiverType::receiver()],
                default => preg_match('/^\\\\?[A-Za-z_][\w\\\\]*$/', $type) === 1 ? $this->appObject($this->resolve($type)) : [],
            };
        }

        $name = strtolower(substr((string) strrchr("\\{$base}", '\\'), 1));

        return match (true) {
            $name === 'builder' => $this->each($this->documented($arguments[0]), ReceiverType::builder(...)),
            // A generator's second argument is what it yields; the rest of it is not.
            in_array($name, self::CONTAINERS, true), str_ends_with($name, 'collection'), str_ends_with($name, 'paginator') => $this->listOf($this->documented($arguments[1] ?? $arguments[0])),
            default => $this->appObject($this->resolve($base)),
        };
    }

    /**
     * A name as the file means it. Docblock text is a string that name resolution never saw.
     */
    private function resolve(string $name): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        $head = strstr($name, '\\', before_needle: true);
        $imported = $this->aliases[strtolower($head === false ? $name : $head)] ?? null;

        if ($imported !== null) {
            return $head === false ? $imported : $imported . substr($name, strlen($head));
        }

        return $this->namespace === '' ? $name : "{$this->namespace}\\{$name}";
    }

    /** @return list<ReceiverType> */
    private function appObject(string $class): array
    {
        return AppNamespace::isInApp($class) ? [ReceiverType::object($class)] : [];
    }

    /**
     * @param  list<ReceiverType>  $types
     * @return list<ReceiverType>
     */
    private function listOf(array $types): array
    {
        return $this->each($types, ReceiverType::many(...));
    }

    /**
     * @param  list<ReceiverType>  $types
     * @param  Closure(string): ReceiverType  $make
     * @return list<ReceiverType>
     */
    private function each(array $types, Closure $make): array
    {
        return array_values(array_map(
            static fn (ReceiverType $type): ReceiverType => $type->kind === ReceiverType::UNKNOWN ? $type : $make($type->class),
            array_filter($types, static fn (ReceiverType $type): bool => in_array($type->kind, [ReceiverType::OBJECT, ReceiverType::UNKNOWN], true)),
        ));
    }
}
