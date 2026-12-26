<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\ClassLineage;
use SanderMuller\Richter\Support\LoadableClass;
use SanderMuller\Richter\Support\ParentClasses;
use SanderMuller\Richter\Support\RelationMethods;
use SanderMuller\Richter\Tracers\ModelEventTracer;
use Throwable;

/**
 * Which members of a class changed or reach the change, so that a test which imports the class and
 * uses none of them is not selected by that import.
 *
 * A class can have a hundred methods of which one changed, or calls the changed code. Most tests that
 * import such a class never run that method. A test that does run it names it: it calls the method, or
 * passes its name as a string.
 *
 * A name is asked for only when the member cannot run without one. These members can, so each makes
 * every import of the class count:
 *
 * - a member that is not a public method: another member of the class runs it;
 * - a method that a package type declares, or that runs by convention: `boot()`, `handle()`, a model
 *   event handler, an accessor, a magic method;
 * - a relation, which an eager load or a factory also runs;
 * - a method with an attribute, because a package can look for the attribute.
 *
 * A method that the application uses where the graph shows no call ({@see UntracedUses}), such as in
 * a Blade view, makes every import count too. A test that runs that place names neither the method nor
 * the place, and the import is then the only link to the change. The check goes by name alone. So for
 * a class that only calls the change it reads just the names that mean one method
 * ({@see distinctNames()}), and just the calls on a value: the callers of one change have enough
 * common names, such as `create()`, to keep most of their tests. A method of a custom query
 * builder or collection counts under any name, because a model often calls it on an untyped `$query`.
 *
 * A test of a model also runs the methods of the model's custom query builder and collection, and
 * names only the model, or a model with a relation to it. So the reached methods of those count as
 * methods of both models ({@see CustomEloquentClasses}). For a model that a test writes a pivot
 * through, the names are the calls that write it ({@see PivotWriters}).
 *
 * Every import also counts for a class that something other than its members links to the change, for
 * a controller, and for a class built on a package type, because that package decides which methods it
 * calls. An Eloquent model is the one exception: what Eloquent calls is known, and models are the
 * classes that most tests import.
 *
 * @internal
 */
final class ReachedMembers
{
    /** Methods that PHP or Laravel calls by name, with no package type that declares them. */
    private const string RUNS_BY_CONVENTION = '/^(?:__\w*|(?:boot|handle|initialize)\w*|before|compose|register|subscribe|terminate'
        . '|[gs]et\w+Attribute|routeNotificationFor\w*|receivesBroadcastNotificationsOn|broadcast\w+|getAuthIdentifierForBroadcasting'
        . '|creating|created|updating|updated|saving|saved|deleting|deleted|trashed|forceDeleting|forceDeleted|restoring|restored|replicating|retrieved)$/';

    /** PHP adds these interfaces to every enum itself. */
    private const array ENUM_TYPES = ['UnitEnum', 'BackedEnum'];

    /** Attributes that only PHP reads. */
    private const array PHP_ATTRIBUTES = ['Override', 'Deprecated', 'NoDiscard', 'ReturnTypeWillChange'];

    /** @var array<string, list<string>> class => the names of its reached members */
    private array $members = [];

    /** @var list<string>|null */
    private ?array $distinctNames = null;

    private ?CustomEloquentClasses $eloquent = null;

    /** @var array<string, non-empty-list<string>> model => how a test writes a reached pivot through it ({@see PivotWriters}) */
    private array $pivotWrites = [];

    /** @var array<string, string> the classes that change or reach the change, without those that {@see modelsRunning()} adds */
    private array $considered = [];

    /** @var array<string, true> every reached node, the changed ones included */
    private array $nodes = [];

    /** @var array<string, true> changed classes that ask for a name */
    private array $changed = [];

    /** @var array<string, true> changed classes of which any import counts */
    private array $changedAsWhole = [];

    /**
     * @param  list<string>  $nodes  the changed nodes and every node that reaches them
     * @param  list<ChangedFileSymbols>  $changed
     */
    public function __construct(array $nodes, private readonly ?CodeGraph $graph, array $changed, private readonly UntracedUses $uses)
    {
        foreach ($changed as $file) {
            $this->addChangedClass($file);
        }

        foreach ($nodes as $node) {
            $this->nodes[$node] = true;
            $parts = explode('::', $node, 2);

            if (isset($parts[1])) {
                $this->members[$parts[0]][] = $parts[1];
            }
        }
    }

    /**
     * The names of which a test must use one for its import of the class to count, or null when any
     * import counts.
     *
     * @return non-empty-list<string>|null
     */
    public function namesFor(string $class): ?array
    {
        try {
            if (! $this->graph instanceof CodeGraph || str_ends_with($class, 'Controller') || (! LoadableClass::exists($class) && ! trait_exists($class))) {
                return null;
            }

            if ($this->packageTypesOf($class) !== [] && ! is_subclass_of($class, Model::class)) {
                return null;
            }

            $appTypes = CustomEloquentClasses::appTypesOf($class);

            if (array_any($appTypes, fn (string $type): bool => $this->isLinkedItself($type, $class, $this->graph))) {
                return null;
            }

            $names = [];
            $queryNames = [];

            foreach ([$class, ...$this->eloquentIn($this->graph)->queriedThrough($appTypes)] as $source) {
                $types = CustomEloquentClasses::appTypesOf($source);
                $reached = array_any($types, fn (string $type): bool => isset($this->changedAsWhole[$type]))
                    ? null
                    : $this->namesOf($source, $this->withTraitAliases($this->membersOf($types, $this->graph), $types), $this->packageTypesOf($source));

                if ($reached === null) {
                    return null;
                }

                $names = [...$names, ...$reached];
                $queryNames = [...$queryNames, ...$source === $class ? [] : $reached];
                $appTypes = [...$appTypes, ...$types];
            }

            $writes = array_merge(...array_values(array_intersect_key($this->pivotWrites, array_flip($appTypes))));

            if ($names === []) {
                return $writes === [] || array_intersect_key($this->considered, array_flip($appTypes)) !== [] ? null : $writes;
            }

            $names = array_values(array_unique($names));
            $isUsedUnseen = array_any($appTypes, fn (string $type): bool => isset($this->changed[$type]))
                ? array_any($names, $this->uses->hasUseOf(...))
                : array_any([...array_intersect($names, $this->distinctNames()), ...$queryNames], $this->uses->hasCallOf(...));

            return $isUsedUnseen ? null : [...$names, ...$writes];
        } catch (Throwable) {
            // A class that cannot be inspected keeps every test that imports it.
            return null;
        }
    }

    /**
     * The models with a changed or reached method on their custom query builder or collection, and the
     * classes with a relation to one. The graph is a parameter, because this class holds none when the
     * selection is not determinable, and the models count then too.
     *
     * @return list<string>
     */
    public function modelsQuerying(?CodeGraph $graph): array
    {
        return $graph instanceof CodeGraph ? $this->eloquentIn($graph)->modelsQuerying(array_keys($this->members)) : [];
    }

    /**
     * The models that run the change through another class: those of {@see modelsQuerying()}, those on
     * either side of a relation whose pivot class counts as a whole, and those whose factory writes such a
     * pivot. A test names only these models, never the pivot.
     *
     * @param  array<string, 'changed'|'caller'|'reader'>  $classes
     * @return array<string, 'builder'|'pivot'>
     */
    public function modelsRunning(array $classes, ?CodeGraph $graph): array
    {
        $this->considered = $classes;

        if (! $graph instanceof CodeGraph) {
            return [];
        }

        $reached = array_keys($classes + $this->childrenOf($classes, $graph->parentClasses()));
        $this->pivotWrites = new PivotWriters($graph)->of(array_values(array_filter($reached, fn (string $class): bool => RelationMethods::isPivot($class) && $this->namesFor($class) === null)));

        return array_fill_keys($this->modelsQuerying($graph), 'builder') + array_fill_keys(array_keys($this->pivotWrites), 'pivot');
    }

    private function eloquentIn(CodeGraph $graph): CustomEloquentClasses
    {
        return $this->eloquent ??= new CustomEloquentClasses($graph);
    }

    /** @return list<string> the types from outside the app that the class builds on */
    private function packageTypesOf(string $class): array
    {
        return array_values(array_filter(ClassLineage::of($class), static fn (string $type): bool => ! AppNamespace::isInApp($type) && ! in_array($type, self::ENUM_TYPES, strict: true)));
    }

    /**
     * The classes below the given ones, which run the members they inherit. A test can build a child
     * and never name its parent. The graph links a child to an inherited member only where the
     * application calls that member on the child, and nothing in it calls `booted()` or `casts()`.
     *
     * A class that only a model event handler links to the change hands nothing down: Eloquent fires
     * an event under the name of the model's own class, so a handler registered on the parent does not
     * run for a child. {@see ModelEventTracer} links each child that a registration does cover.
     *
     * @param  array<string, 'changed'|'caller'|'reader'|'builder'|'pivot'>  $classes
     * @param  array<string, string>  $parents  {@see CodeGraph::parentClasses()}
     * @return array<string, 'child'>
     */
    public function childrenOf(array $classes, array $parents): array
    {
        $inherited = array_filter(
            array_keys($classes),
            fn (string $class): bool => $classes[$class] !== 'caller' || ! $this->graph instanceof CodeGraph || ! $this->isLinkedByEventsOnly($class, $this->graph),
        );

        return array_fill_keys(ParentClasses::descendantsOf(array_values($inherited), $parents), 'child');
    }

    /**
     * The reached methods that a test can be matched to by name alone. A test can get an object from
     * a relation of the class it imports, and then run a reached method of a class it never names.
     *
     * @return list<string>
     */
    public function distinctNames(): array
    {
        if ($this->distinctNames !== null) {
            return $this->distinctNames;
        }

        $classesOf = [];

        foreach ($this->members as $class => $members) {
            foreach (AppNamespace::isInApp($class) ? $members : [] as $member) {
                $classesOf[$member][] = $class;
            }
        }

        return $this->distinctNames = $this->graph instanceof CodeGraph ? array_map(strval(...), array_keys(ChangedMethodNames::distinctAmong($classesOf, $this->graph))) : [];
    }

    /**
     * A changed class asks for the names of its changed methods, the added ones included, because an
     * added method has no caller the walk starts from. Any other change can show in a test that names
     * no member, so then every import of the class counts. That holds for a constant, a property and
     * an enum case, for a new file, and for a file that the diff reaches by more than its members. It
     * holds for a removed method too: the graph no longer shows which methods called it.
     */
    private function addChangedClass(ChangedFileSymbols $file): void
    {
        foreach ($file->directSeeds as $seed) {
            $this->changedAsWhole[$seed] = true;
        }

        if ($file->isNewFile || $file->members === [] || $file->directSeeds !== [] || array_any($file->members, static fn (MemberChange $member): bool => $member->kind !== MemberChange::KIND_METHOD || $member->change === MemberChange::CHANGE_REMOVED)) {
            $this->changedAsWhole[$file->fqcn] = true;

            return;
        }

        $this->changed[$file->fqcn] = true;
        $this->members[$file->fqcn] = array_column($file->members, 'name');
    }

    /**
     * Whether the node of the type reaches the change by more than the members it holds, such as a
     * model by its observer. A structural edge only says where a member lives, and the member is read
     * itself. A model event handler of a parent is not a link of the class ({@see childrenOf()}).
     */
    private function isLinkedItself(string $type, string $class, CodeGraph $graph): bool
    {
        return array_diff($this->linksOf($type, $graph), CodeGraph::STRUCTURAL_EDGE_TYPES, $type === $class ? [] : [ModelEventTracer::EDGE_TYPE]) !== [];
    }

    private function isLinkedByEventsOnly(string $class, CodeGraph $graph): bool
    {
        return ! isset($this->members[$class]) && array_unique($this->linksOf($class, $graph)) === [ModelEventTracer::EDGE_TYPE];
    }

    /** @return list<string> the types of the edges from the class node to the nodes that reach the change */
    private function linksOf(string $class, CodeGraph $graph): array
    {
        $reached = array_filter($graph->edgesFrom($class), fn (array $edge): bool => isset($this->nodes[$edge['node']]));

        return array_values(array_diff(array_column($reached, 'via'), ImpactAnalyzer::SELECTION_EXCLUDED_EDGE_TYPES));
    }

    /**
     * The reached members of the class and of the app types it builds on, with every member of those
     * types that calls one. The walk to the change has a depth limit, and a test can call a method
     * that sits just past it.
     *
     * @param  list<string>  $types
     * @return list<string>
     */
    private function membersOf(array $types, CodeGraph $graph): array
    {
        $found = [];
        $pending = [];

        foreach ($types as $type) {
            foreach ($this->members[$type] ?? [] as $member) {
                $pending[] = "{$type}::{$member}";
            }
        }

        while ($pending !== []) {
            $found += array_fill_keys($pending, true);
            $callers = array_column($graph->callersOf($pending, 1, ImpactAnalyzer::SELECTION_EXCLUDED_EDGE_TYPES), 'node');
            $pending = array_values(array_filter(
                $callers,
                static fn (string $node): bool => ! isset($found[$node]) && str_contains($node, '::') && in_array(explode('::', $node, 2)[0], $types, strict: true),
            ));
        }

        return array_values(array_unique(array_map(static fn (string $node): string => explode('::', $node, 2)[1], array_keys($found))));
    }

    /**
     * The members, with the other name that `use Prints { print as printTicket; }` gives to one.
     *
     * @param  list<string>  $members
     * @param  list<string>  $types
     * @return list<string>
     */
    private function withTraitAliases(array $members, array $types): array
    {
        foreach ($types as $type) {
            foreach (class_exists($type) || trait_exists($type) ? new ReflectionClass($type)->getTraitAliases() : [] as $alias => $method) {
                if (in_array(explode('::', $method, 2)[1] ?? '', $members, strict: true)) {
                    $members[] = $alias;
                }
            }
        }

        return array_values(array_unique($members));
    }

    /**
     * @param  list<string>  $members
     * @param  list<string>  $packageTypes
     * @return list<string>|null
     */
    private function namesOf(string $class, array $members, array $packageTypes): ?array
    {
        $names = [];

        foreach ($members as $member) {
            if (! method_exists($class, $member) || $this->runsUnnamed(new ReflectionMethod($class, $member), $packageTypes)) {
                return null;
            }

            $names[] = $member;

            // `scopePublished()` runs as `published()`.
            if (str_starts_with($member, 'scope') && strlen($member) > 5) {
                $names[] = lcfirst(substr($member, 5));
            }
        }

        return $names;
    }

    /** @param  list<string>  $packageTypes */
    private function runsUnnamed(ReflectionMethod $method, array $packageTypes): bool
    {
        $name = $method->getName();
        $returns = $method->getReturnType();

        return ! $method->isPublic()
            || preg_match(self::RUNS_BY_CONVENTION, $name) === 1
            || ($returns instanceof ReflectionNamedType && (is_a($returns->getName(), Attribute::class, allow_string: true) || is_a($returns->getName(), Relation::class, allow_string: true)))
            || array_any($method->getAttributes(), static fn (ReflectionAttribute $attribute): bool => ! in_array($attribute->getName(), self::PHP_ATTRIBUTES, strict: true))
            || array_any($packageTypes, static fn (string $type): bool => method_exists($type, $name))
            || $this->isRelation($method);
    }

    private function isRelation(ReflectionMethod $method): bool
    {
        $nodes = ["{$method->class}::{$method->getName()}"];

        return $this->graph?->outgoingTargetsOfType($nodes, 'relation-to-model') !== [];
    }
}
