<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support\Types;

use PhpParser\Node\Param;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUseAdaptation\Alias;
use PhpParser\Node\Stmt\TraitUseAdaptation\Precedence;
use ReflectionMethod;
use SanderMuller\Richter\Graph\CodeGraphBuilder;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\EloquentClasses;
use SanderMuller\Richter\Support\LoadableClass;

/**
 * The app types that each class states about its own members: what its properties hold and what its
 * methods return, from the declarations and from the docblocks (`@property`, `@var`, `@return`).
 *
 * Cross-file, because a property or a method can come from a parent, a trait or an interface. It
 * accumulates via {@see collect()} across the consolidated AST pass in {@see CodeGraphBuilder} and
 * answers only after every file has been collected.
 *
 * @internal
 */
final class ClassTypeIndex
{
    private const string MODEL = 'Illuminate\\Database\\Eloquent\\Model';

    /** The static methods of the base model that build an instance of it. */
    private const array BUILDING_STATICS = ['query', 'on', 'onWriteConnection', 'all', 'with', 'destroy'];

    /**
     * @var array<string, array{isTrait: bool, from: list<string>, renamed: array<string, true>, excluded: array<string, array<string, true>>, cases: array<string, true>, properties: array<string, list<ReceiverType>>, methods: array<string, list<ReceiverType>>, eloquent: array{builder: array{built: ?string, attribute: ?string, property: ?string}, collection: array{built: ?string, attribute: ?string, property: ?string}}}>
     *   keyed by FQCN; `from` holds the traits, the parent and the interfaces, in lookup order, `renamed`
     *   the names the class gives to trait methods, and `excluded` the trait methods it leaves out
     */
    private array $records = [];

    /** @var array<string, array<string, TypeTerm|null>> class => method that declares an app return type => what its `return` statements give, null when none of them can be read */
    private array $returned = [];

    public function collect(ClassLike $node, string $fqcn, TypeReader $reader): void
    {
        $this->records[$fqcn] = [
            'isTrait' => $node instanceof Trait_,
            'from' => AppFiles::inheritsFrom($node),
            ...$this->adaptationsOf($node),
            'cases' => $this->casesOf($node),
            'properties' => $this->propertiesOf($node, $reader),
            'methods' => $this->methodsOf($node, $reader),
            'eloquent' => EloquentClasses::namedBy($node),
        ];
    }

    /**
     * The app class that Eloquent builds for a query, a relation or a list of the model: its custom
     * query builder or its custom collection. Null when the model has none.
     */
    public function customClassOf(ReceiverType $type): ?string
    {
        $built = match ($type->kind) {
            ReceiverType::BUILDER, ReceiverType::RELATION => ['builder', 'newEloquentBuilder'],
            ReceiverType::MANY => ['collection', 'newCollection'],
            default => null,
        };

        if ($built === null) {
            return null;
        }

        [$kind, $hook] = $built;

        // An app `newEloquentBuilder()` or `newCollection()` replaces the base method that reads the names.
        $class = array_find($this->returnOf($type->class, $hook) ?? [], static fn (ReceiverType $returned): bool => $returned->kind === ReceiverType::OBJECT)?->class;
        $lineage = $this->lineage($type->class);

        // Laravel looks for the attribute up the whole chain before it reads the static property.
        foreach (['attribute', 'property'] as $form) {
            foreach ($lineage as $fqcn) {
                $class ??= $this->records[$fqcn]['eloquent'][$kind][$form];
            }
        }

        return $class;
    }

    /**
     * The custom query builder that a model passes a method to, because the model has no method of
     * that name itself: `Post::published()` and `$post->published()` run `newQuery()->published()`.
     */
    public function forwardedTo(string $model, string $method): ?string
    {
        $builder = $this->customClassOf(ReceiverType::builder($model));

        if ($builder === null || $this->returnOf($builder, $method) === null || $this->returnOf($model, $method) !== null) {
            return null;
        }

        return method_exists(LoadableClass::exists($model) ? $model : self::MODEL, $method) ? null : $builder;
    }

    /**
     * Whether a static call of the method builds an instance of the model, as `Post::find()` and
     * `Post::query()` do. Laravel passes a method that the model does not have, or hides, to a new
     * instance.
     */
    public function buildsModel(string $class, string $method): bool
    {
        if (! LoadableClass::exists($class) || ! is_subclass_of($class, self::MODEL)) {
            return false;
        }

        return in_array($method, self::BUILDING_STATICS, true) || ! method_exists($class, $method) || ! new ReflectionMethod($class, $method)->isPublic();
    }

    /** @return list<ReceiverType> */
    public function propertyOf(string $class, string $property): array
    {
        foreach ($this->lineage($class) as $fqcn) {
            $types = $this->records[$fqcn]['properties'][$property] ?? [];

            if ($types !== []) {
                return array_map(static fn (ReceiverType $type): ReceiverType => $type->on($class), $types);
            }
        }

        return [];
    }

    /**
     * What the method returns, or null when no app class-like in the class's lineage declares it.
     *
     * @return list<ReceiverType>|null
     */
    public function returnOf(string $class, string $method): ?array
    {
        $declared = null;

        foreach ($this->lineage($class, $method) as $fqcn) {
            $types = $this->records[$fqcn]['methods'][$method] ?? null;

            // An override can leave the type to the parent or the interface it comes from.
            if ($types !== null && $types !== []) {
                return array_map(static fn (ReceiverType $type): ReceiverType => $type->on($class), $types);
            }

            $declared ??= $types;
        }

        return $declared;
    }

    public function collectReturned(string $fqcn, string $method, ?TypeTerm $returned): void
    {
        $this->returned[$fqcn][$method] = $returned;
    }

    /**
     * The body that a call of the method on this class runs, or null when that body declares no app
     * return type or is a trait method under another name.
     *
     * @return array{member: string, returned: TypeTerm|null}|null
     */
    public function bodyOf(string $class, string $method): ?array
    {
        $owner = array_find(
            $this->lineage($class, $method),
            fn (string $fqcn): bool => isset($this->records[$fqcn]['methods'][$method]) || isset($this->records[$fqcn]['renamed'][$method]),
        );

        return $owner !== null && array_key_exists($method, $this->returned[$owner] ?? [])
            ? ['member' => "{$owner}::{$method}", 'returned' => $this->returned[$owner][$method]]
            : null;
    }

    public function isTrait(string $class): bool
    {
        return $this->records[$class]['isTrait'] ?? false;
    }

    public function isEnumCase(string $class, string $constant): bool
    {
        return isset($this->records[$class]['cases'][$constant]);
    }

    public function isEnum(string $class): bool
    {
        return ($this->records[$class]['cases'] ?? []) !== [];
    }

    /**
     * The class, then everything it takes members from, in the order PHP looks a member up: a trait
     * with its own traits, then the parent. A trait whose method the class leaves out is not in it.
     *
     * @return list<string>
     */
    private function lineage(string $class, string $method = ''): array
    {
        $lineage = [];
        $pending = [$class];

        while ($pending !== []) {
            $fqcn = array_shift($pending);

            if (! isset($this->records[$fqcn]) || isset($lineage[$fqcn])) {
                continue;
            }

            $lineage[$fqcn] = $fqcn;
            array_unshift($pending, ...array_filter($this->records[$fqcn]['from'], fn (string $type): bool => ! isset($this->records[$fqcn]['excluded'][$type][$method])));
        }

        return array_values($lineage);
    }

    /** @return array{renamed: array<string, true>, excluded: array<string, array<string, true>>} */
    private function adaptationsOf(ClassLike $node): array
    {
        $renamed = [];
        $excluded = [];

        foreach ($node->getTraitUses() as $use) {
            foreach ($use->adaptations as $adaptation) {
                if ($adaptation instanceof Alias && $adaptation->newName !== null) {
                    $renamed[$adaptation->newName->toString()] = true;
                }

                foreach ($adaptation instanceof Precedence ? $adaptation->insteadof : [] as $trait) {
                    $excluded[AppFiles::resolveName($trait)][$adaptation->method->toString()] = true;
                }
            }
        }

        return ['renamed' => $renamed, 'excluded' => $excluded];
    }

    /** @return array<string, true> */
    private function casesOf(ClassLike $node): array
    {
        $cases = [];

        foreach ($node instanceof Enum_ ? $node->stmts : [] as $statement) {
            if ($statement instanceof EnumCase) {
                $cases[$statement->name->toString()] = true;
            }
        }

        return $cases;
    }

    /** @return array<string, list<ReceiverType>> */
    private function propertiesOf(ClassLike $node, TypeReader $reader): array
    {
        $docblock = (string) $node->getDocComment()?->getText();
        $types = [];

        foreach (['property', 'property-read'] as $tag) {
            $types = [...$types, ...$reader->named($docblock, $tag)];
        }

        foreach ($node->getProperties() as $property) {
            $stated = [...$reader->native($property->type), ...$reader->unnamed((string) $property->getDocComment()?->getText(), 'var')];

            foreach ($property->props as $prop) {
                $types[$prop->name->toString()] = [...$types[$prop->name->toString()] ?? [], ...$stated];
            }
        }

        $constructor = $node->getMethod('__construct');
        $promoted = array_filter($constructor->params ?? [], static fn (Param $param): bool => $param->isPromoted());

        foreach ($reader->parameters($promoted, $constructor?->getDocComment()?->getText()) as $name => $stated) {
            $types[$name] = [...$types[$name] ?? [], ...$stated];
        }

        return array_map(ReceiverType::unique(...), array_filter($types, static fn (array $stated): bool => $stated !== []));
    }

    /** @return array<string, list<ReceiverType>> */
    private function methodsOf(ClassLike $node, TypeReader $reader): array
    {
        $types = [];

        foreach ($node->getMethods() as $method) {
            $types[$method->name->toString()] = ReceiverType::unique([
                ...$reader->native($method->returnType),
                ...$reader->unnamed((string) $method->getDocComment()?->getText(), 'return'),
            ]);
        }

        return $types;
    }
}
