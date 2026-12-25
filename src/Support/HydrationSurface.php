<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\NodeFinder;
use ReflectionClass;
use SanderMuller\Richter\Graph\CodeGraphBuilder;
use SanderMuller\Richter\Tracers\ModelFactoryTracer;
use SanderMuller\Richter\Tracers\ModelWrites;
use SanderMuller\Richter\Tracers\TypedCallTracer;

/**
 * The code that runs when a model is loaded or saved, and the edge kinds that follow from it.
 *
 * - `casts`: a model's `casts()` method (or the class, for a `$casts` property) to each app cast
 *   class it names. `Foo::class` in that array is a class literal, and no other lane draws an edge
 *   for one, so without this a change to a cast class reached nothing.
 * - `eloquent-class`: a model to the members that Eloquent runs of the custom collection and query
 *   builder it builds for the model ({@see EloquentClasses}, {@see membersRunOf()}). Every list and
 *   every query of the model runs those, and no call site names them. {@see TypedCallTracer} links
 *   the methods that the class adds, call by call.
 * - `hydrates`: a relation method to the hydration surface of the model it returns: casts,
 *   accessors and mutators, `boot*`/`booted`/`initialize*`, the cast classes a `$casts`
 *   property names, the `eloquent-class` targets, and the `retrieved` method of its observers
 *   ({@see observerEdges()}). Loading the relation runs that code with no call site to trace.
 *
 * A method that builds the model itself, as `Post::find()` does, gets the same `hydrates` edges
 * ({@see loadedBy()}).
 *
 * `hydrates` is what lets test selection skip `relation-to-model`: a change to an ordinary model
 * method no longer reaches every class that relates to the model, and a change to code that runs
 * on load still reaches the bodies, and the importers, of each relation that loads it.
 *
 * Cross-file like {@see RelationIndex}: a model, its traits, its parent and its cast classes are
 * different files, so it accumulates via {@see collect()} across the consolidated AST pass in
 * {@see CodeGraphBuilder} and answers only after every file has been collected.
 *
 * @internal
 */
final class HydrationSurface
{
    private const string ATTRIBUTE_CAST = 'Illuminate\\Database\\Eloquent\\Casts\\Attribute';

    /** Marks a boot or initialize hook of any name (Laravel 13). */
    private const array HOOK_ATTRIBUTES = [
        'Illuminate\\Database\\Eloquent\\Attributes\\Boot',
        'Illuminate\\Database\\Eloquent\\Attributes\\Initialize',
    ];

    /** Methods Eloquent calls on load, save or serialisation, by name. Broad on purpose: a miss under-selects. */
    private const string HYDRATION_METHOD = '/^(?:__construct|getTable|casts|getCasts|get\w*Attribute|set\w*Attribute|getAttributeValue|boot\w*|booted|initialize\w+|newCollection|newEloquentBuilder|newFromBuilder|newInstance|setRawAttributes|newQuery\w*|newModelQuery|getDateFormat|getKeyName|getMorphClass|getConnectionName|serializeDate|toArray|jsonSerialize)$/';

    /**
     * @var array<string, array{enum: bool, parent: string|null, traits: list<string>, members: list<string>, methodCasts: list<string>, propertyCasts: list<string>, eloquentClasses: list<string>, declared: list<string>}>
     *   keyed by FQCN
     */
    private array $records = [];

    /** @var array<string, list<string>> {@see membersRunOf()} per class, once computed */
    private array $membersRun = [];

    /** @param  list<ClassLike>  $classLikes  every ClassLike in one file, any depth */
    public function collect(array $classLikes): void
    {
        foreach ($classLikes as $node) {
            $fqcn = $node->namespacedName?->toString();

            if ($fqcn === null) {
                continue;
            }

            $this->records[$fqcn] = [
                'enum' => $node instanceof Enum_,
                'parent' => $node instanceof Class_ && $node->extends instanceof Name ? AppFiles::resolveName($node->extends) : null,
                'traits' => $this->traitsUsedBy($node),
                'members' => $this->hydrationMembers($node),
                'methodCasts' => $this->methodCasts($node),
                'propertyCasts' => $this->propertyCasts($node),
                'eloquentClasses' => EloquentClasses::all($node),
                'declared' => array_map(static fn (ClassMethod $method): string => $method->name->toString(), $node->getMethods()),
            ];
        }
    }

    /**
     * The `casts` and `eloquent-class` edges, plus one `hydrates` edge from each relation method to
     * each piece of the hydration surface of the model it returns and of its pivot class.
     *
     * @param  list<array{source: string, target: string, type: string}>  $relationEdges  the `relation-to-model` edges
     * @return list<array{source: string, target: string, type: string}>
     */
    public function edges(array $relationEdges): array
    {
        $edges = [];

        foreach ($this->records as $fqcn => $record) {
            foreach ($this->classesWithNodes($record['methodCasts']) as $cast) {
                $edges[] = ['source' => "{$fqcn}::casts", 'target' => $cast, 'type' => 'casts'];
            }

            foreach ($this->classesWithNodes($record['propertyCasts']) as $cast) {
                $edges[] = ['source' => $fqcn, 'target' => $cast, 'type' => 'casts'];
            }

            foreach ($this->nodesRunOf($this->classesWithNodes($record['eloquentClasses'])) as $class) {
                $edges[] = ['source' => $fqcn, 'target' => $class, 'type' => 'eloquent-class'];
            }
        }

        $surfaces = [];

        foreach ($relationEdges as $relation) {
            $surfaces[$relation['target']] ??= [...$this->surfaceOf($relation['target']), ...$this->nodesRunOf($this->eloquentClassesOf($relation['target']))];

            foreach ($surfaces[$relation['target']] as $target) {
                $edges[] = ['source' => $relation['source'], 'target' => $target, 'type' => 'hydrates'];
            }
        }

        return AppFiles::dedupeEdges($edges, byType: true);
    }

    /**
     * The `hydrates` edges of a method that builds the model itself, as `Post::find()` does: to the
     * hydration surface and to {@see eloquentMembersOf()}.
     *
     * @return list<array{source: string, target: string, type: string}>
     */
    public function loadedBy(string $source, string $model): array
    {
        $targets = [...$this->surfaceOf($model), ...$this->eloquentMembersOf($model)];

        return array_values(array_map(static fn (string $target): array => ['source' => $source, 'target' => $target, 'type' => 'hydrates'], array_diff($targets, [$source])));
    }

    /**
     * The observer methods that run with no call to trace. Loading a relation fires `retrieved` on the
     * model it returns. Its pivot class gets the same edge, although Eloquent fires no `retrieved` there. A write through the relation is drawn from the method that writes
     * ({@see ModelWrites}). A model's factory node (`X::factory`) links to the create and save handlers,
     * because the factory saves the model. A factory never fires `deleting` or `forceDeleting`.
     *
     * @param  list<array{source: string, target: string, type: string}>  $edges  the merged graph edges
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function observerEdges(ModelObservers $observers, array $edges): array
    {
        $hydrates = [];

        foreach ($edges as $edge) {
            if ($edge['type'] === 'relation-to-model') {
                foreach ($observers->handlersOf($edge['target'], ['retrieved']) as $handler) {
                    $hydrates[] = ['source' => $edge['source'], 'target' => $handler, 'type' => 'hydrates'];
                }
            }
        }

        foreach (array_keys(ModelFactoryTracer::factoryNodes($edges)) as $factory) {
            foreach ($observers->handlersOf(substr($factory, 0, -strlen('::factory')), ModelFactoryTracer::CREATE_EVENTS) as $handler) {
                $hydrates[] = ['source' => $factory, 'target' => $handler, 'type' => ModelFactoryTracer::EDGE_TYPE];
            }
        }

        return $hydrates;
    }

    /**
     * The nodes that run when this model loads: its own hydration members and the property cast
     * classes, then its traits' and its ancestors'. A member is named on the class-like that
     * declares it, since that is the node a change seeds.
     *
     * @return list<string>
     */
    public function surfaceOf(string $model): array
    {
        $nodes = [];

        foreach ($this->lineage($model) as $fqcn) {
            foreach ($this->records[$fqcn]['members'] as $member) {
                $nodes[] = "{$fqcn}::{$member}";
            }

            array_push($nodes, ...$this->classesWithNodes($this->records[$fqcn]['propertyCasts']));
        }

        return $nodes;
    }

    /**
     * The custom collection and query builder that the model, its traits or its ancestors name.
     *
     * @return list<string>
     */
    public function eloquentClassesOf(string $model): array
    {
        $classes = [];

        foreach ($this->lineage($model) as $fqcn) {
            array_push($classes, ...$this->classesWithNodes($this->records[$fqcn]['eloquentClasses']));
        }

        return array_values(array_unique($classes));
    }

    /**
     * The members that Eloquent runs of the classes in {@see eloquentClassesOf()}. Of a class that does
     * not load, only the constructor.
     *
     * @return list<string>
     */
    public function eloquentMembersOf(string $model): array
    {
        return array_merge(...array_map($this->membersRunOf(...), $this->eloquentClassesOf($model)));
    }

    /**
     * {@see membersRunOf()} for each class. A class that does not load gets its class node, which
     * reaches all its methods, because nothing then says which ones replace a package method.
     *
     * @param  list<string>  $classes
     * @return list<string>
     */
    private function nodesRunOf(array $classes): array
    {
        return array_merge(...array_map(fn (string $class): array => LoadableClass::exists($class) ? $this->membersRunOf($class) : [$class], $classes));
    }

    /**
     * What runs of a custom collection or query builder when no code names one of its methods: its
     * constructor, and each package method that the class, an app parent or a trait replaces, under its
     * own name or an alias. The class node would also reach each method that the class adds. The `hook`
     * edges of {@see FrameworkHooks} do not replace this: they leave out what a parent or a trait gives
     * a class that no app code builds.
     *
     * @return list<string>
     */
    private function membersRunOf(string $class): array
    {
        if (isset($this->membersRun[$class])) {
            return $this->membersRun[$class];
        }

        $members = ["{$class}::__construct"];
        $packageMethods = FrameworkHooks::packageMethods($class);

        foreach ($this->lineage($class) as $fqcn) {
            foreach (array_intersect($this->records[$fqcn]['declared'], $packageMethods) as $method) {
                $members[] = "{$fqcn}::{$method}";
            }

            $aliases = LoadableClass::isClassOrTrait($fqcn) ? new ReflectionClass($fqcn)->getTraitAliases() : [];
            array_push($members, ...array_values(array_intersect_key($aliases, array_flip($packageMethods))));
        }

        return $this->membersRun[$class] = array_values(array_unique($members));
    }

    /**
     * The model, then its traits and its ancestors, each one the index has a record of.
     *
     * @return list<string>
     */
    private function lineage(string $model): array
    {
        $lineage = [];
        $pending = [$model];

        while ($pending !== []) {
            $fqcn = array_shift($pending);

            if (isset($lineage[$fqcn]) || ! isset($this->records[$fqcn])) {
                continue;
            }

            $lineage[$fqcn] = $fqcn;
            array_push($pending, ...$this->records[$fqcn]['traits']);

            if ($this->records[$fqcn]['parent'] !== null) {
                $pending[] = $this->records[$fqcn]['parent'];
            }
        }

        return array_values($lineage);
    }

    /**
     * The classes that have a node: an enum cast runs only the native `from()`, and a class no file
     * declares has no node to reach.
     *
     * @param  list<string>  $classes
     * @return list<string>
     */
    private function classesWithNodes(array $classes): array
    {
        return array_values(array_filter(
            $classes,
            fn (string $class): bool => isset($this->records[$class]) && ! $this->records[$class]['enum'],
        ));
    }

    /** @return list<string> */
    private function hydrationMembers(ClassLike $node): array
    {
        $members = [];

        foreach ($node->getMethods() as $method) {
            $name = $method->name->toString();

            if (preg_match(self::HYDRATION_METHOD, $name) === 1 || $this->returnsAttribute($method) || $this->hasHookAttribute($method)) {
                $members[] = $name;
            }
        }

        return $members;
    }

    private function hasHookAttribute(ClassMethod $method): bool
    {
        foreach ($method->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if (in_array(AppFiles::resolveName($attribute->name), self::HOOK_ATTRIBUTES, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function returnsAttribute(ClassMethod $method): bool
    {
        $type = $method->returnType instanceof NullableType ? $method->returnType->type : $method->returnType;

        return $type instanceof Name && AppFiles::resolveName($type) === self::ATTRIBUTE_CAST;
    }

    /** @return list<string> */
    private function methodCasts(ClassLike $node): array
    {
        $method = $node->getMethod('casts');

        if (! $method instanceof ClassMethod) {
            return [];
        }

        $classes = [];

        foreach (new NodeFinder()->findInstanceOf($method->stmts ?? [], Return_::class) as $return) {
            if ($return->expr instanceof Array_) {
                array_push($classes, ...$this->classesIn($return->expr));
            }
        }

        return array_values(array_unique($classes));
    }

    /** @return list<string> */
    private function propertyCasts(ClassLike $node): array
    {
        $default = null;

        foreach ($node->getProperty('casts')->props ?? [] as $item) {
            if ($item->name->toString() === 'casts') {
                $default = $item->default;
            }
        }

        return $default instanceof Array_ ? $this->classesIn($default) : [];
    }

    /**
     * The classes an array of casts names as `Foo::class`, or as `Foo::class.':argument'`.
     *
     * @return list<string>
     */
    private function classesIn(Array_ $array): array
    {
        $classes = [];

        foreach ($array->items as $item) {
            $value = $item->value;
            $fetch = $value instanceof Concat ? $value->left : $value;
            $class = $this->classOf($fetch);

            if ($class !== null && AppNamespace::isInApp($class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    private function classOf(Expr $expr): ?string
    {
        return $expr instanceof ClassConstFetch
            && $expr->class instanceof Name
            && $expr->name instanceof Identifier
            && $expr->name->toLowerString() === 'class'
                ? AppFiles::resolveName($expr->class)
                : null;
    }

    /** @return list<string> */
    private function traitsUsedBy(ClassLike $node): array
    {
        $traits = [];

        foreach ($node->stmts as $statement) {
            if ($statement instanceof TraitUse) {
                foreach ($statement->traits as $trait) {
                    $traits[] = AppFiles::resolveName($trait);
                }
            }
        }

        return $traits;
    }
}
