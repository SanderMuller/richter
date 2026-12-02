<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Trait_;
use SanderMuller\Richter\Graph\CodeGraphBuilder;
use SanderMuller\Richter\Support\AppFiles;

/**
 * Class-Hierarchy Analysis (CHA). Brain resolves a method call to the receiver's STATIC type, so a
 * call on an abstract class or interface never reaches the concrete override that actually runs under
 * polymorphic dispatch (a config-registry driver, a factory, `app()->make($runtimeClass)`, plain
 * constructor-injected polymorphism). The concrete override is then orphaned in the graph — a change
 * to it reaches no entry point even though every polymorphic call site executes it.
 *
 * This tracer draws an `override` edge `Ancestor::method → Descendant::method` for every method a
 * class declares or gets from a trait (the target is then the trait's method) that an app-scanned
 * ancestor (a transitive parent class, or a directly/transitively implemented interface) also has.
 * When the ancestor has the method from a trait, an edge also runs from that trait's method. A
 * trait's abstract declaration gets an edge to each body that implements it. The edge is oriented ancestor → descendant so that
 * `callersOf(concrete::m)` walks UP to the abstract call site (and `dependenciesOf(abstract::m)`
 * reaches the override) — the same inversion the App-interface `implements` edges rely on. It is
 * strictly ADDITIVE: it only adds reachability, never removes it.
 *
 * The edges are emitted per hierarchy; which of them a WALK may chain is a separate decision that
 * lives in {@see CodeGraph::bfs()}. An `override` hop out of a node reached only through type
 * structure (`implements` → `declares` onto an interface method, say) is refused there, so one class
 * in a wide hierarchy does not drag in every sibling implementor. A path that carries a call still
 * fans out — that is the dispatch this tracer exists to follow.
 *
 * CHA is inherently cross-file — the inverse subclass/implementor map spans files — so it accumulates
 * every class-like via {@see collect()} across the whole consolidated AST pass and emits edges once,
 * via {@see overrideEdges()}, after every file has been collected.
 *
 * Scope decisions (spec `class-hierarchy-analysis.md`): overrides are matched by method NAME only
 * (OQ2); `private` methods (never polymorphic) and `static` methods (hidden, not overridden) are
 * excluded, as is `__construct` (called on the concrete type directly, not virtually dispatched);
 * ancestors are APP-SCOPED (OQ3) — a vendor base richter never scanned is simply absent here, so the
 * traversal stops at it and no edge to an unknown method is drawn. A trait method is copied into the
 * using class, so when the class has it from a trait and an ancestor has it too, the edge runs
 * from the ancestor to the trait's method: one hop, as for a declared override, because the walk
 * refuses a hierarchy hop after a path that is only structural ({@see CodeGraph::bfs()}). The
 * `insteadof` and `as` adaptations of a trait use decide which trait's method a name gives, for
 * both edge kinds. A trait
 * itself is never an ancestor. A call on the using class reaches the trait's method through an
 * `inherits` edge ({@see inheritedEdgesFor()}).
 *
 * @phpstan-import-type TraitUsage from TraitMethods
 *
 * @internal
 */
final class ClassHierarchyTracer
{
    /** @var array<string, array{parent: string|null, interfaces: list<string>, traits: TraitUsage, methods: list<string>, declared: list<string>, concrete: bool}> keyed by FQCN */
    private array $records = [];

    private readonly TraitMethods $traits;

    /** @var array<string, array<string, array{name: string, body: string}>> {@see dispatchableMethods()} per class, once computed */
    private array $dispatchable = [];

    /** @var array<string, true> types an anonymous class extends or implements directly */
    private array $anonymouslyExtended = [];

    public function __construct()
    {
        $this->traits = new TraitMethods();
    }

    /**
     * Record every class-like in one file. Fed per file by the consolidated AST loop in
     * {@see CodeGraphBuilder}; call once per file, then {@see overrideEdges()}.
     *
     * @param  list<ClassLike>  $classLikes  every ClassLike in the file, any depth
     */
    public function collect(array $classLikes): void
    {
        foreach ($classLikes as $node) {
            // A trait is never an ancestor; its methods feed the classes that use it.
            if ($node instanceof Trait_) {
                $this->traits->collect($node);

                continue;
            }

            $fqcn = $node->namespacedName?->toString();

            // Anonymous classes carry no namespacedName and can be neither an override source nor a
            // target (nothing statically refers to them by name).
            if ($fqcn === null) {
                // An anonymous class is a subtype no FQCN names, so its bases cannot list their subtypes.
                if ($node instanceof Class_) {
                    foreach ([$this->parentOf($node), ...$this->interfacesOf($node)] as $base) {
                        if ($base !== null) {
                            $this->anonymouslyExtended[$base] = true;
                        }
                    }
                }

                continue;
            }

            $this->records[$fqcn] = [
                'parent' => $this->parentOf($node),
                'interfaces' => $this->interfacesOf($node),
                'traits' => TraitMethods::usageOf($node),
                'methods' => $this->overridableMethods($node),
                // Every method name the class writes out, including the private/static/__construct
                // ones `methods` filters away: "does this class declare m itself?" is a different
                // question from "can m be overridden?", and inheritedEdges() asks the first.
                'declared' => $this->declaredMethods($node),
                'concrete' => ($node instanceof Class_ && ! $node->isAbstract()) || $node instanceof Enum_,
            ];
        }
    }

    /** @return list<array{source: string, target: string, type: string}> */
    public function overrideEdges(): array
    {
        $edges = [];

        foreach (array_keys($this->records) as $fqcn) {
            $methods = $this->dispatchableMethods($fqcn);
            $ancestors = $this->ancestorsOf($fqcn);

            foreach ($ancestors as $ancestor) {
                $ancestorMethods = $this->dispatchableMethods($ancestor);

                // PHP method names ignore case, so the maps are keyed by the lower-cased name.
                foreach ($methods as $key => $method) {
                    if (! isset($ancestorMethods[$key])) {
                        continue;
                    }

                    $ancestorNode = "{$ancestor}::{$ancestorMethods[$key]['name']}";
                    $edges[] = ['source' => $ancestorNode, 'target' => $method['body'], 'type' => 'override'];

                    // A call written in the ancestor's trait resolves to the trait's member, not to the
                    // ancestor's, so that member needs the edge too.
                    if ($ancestorMethods[$key]['body'] !== $ancestorNode) {
                        $edges[] = ['source' => $ancestorMethods[$key]['body'], 'target' => $method['body'], 'type' => 'override'];
                    }
                }
            }

            array_push($edges, ...$this->abstractTraitEdges($fqcn, $methods, $ancestors));
        }

        // A class and its parent can use the same trait, which would join a member to itself, and
        // an abstract trait declaration can draw an edge an override already drew.
        $keyed = array_column(array_map(static fn (array $edge): array => [...$edge, 'key' => "{$edge['source']}>{$edge['target']}"], $edges), null, 'key');

        return array_values(array_map(
            static fn (array $edge): array => ['source' => $edge['source'], 'target' => $edge['target'], 'type' => $edge['type']],
            array_filter($keyed, static fn (array $edge): bool => $edge['source'] !== $edge['target']),
        ));
    }

    /**
     * The classes an object declared as `$type` can be at runtime: `$type` itself when it is concrete,
     * and every concrete app class that extends or implements it. Null when richter never scanned
     * `$type`, because then its subtypes are unknown — a vendor type, or an app class whose file did
     * not parse — and null when an anonymous class extends `$type` or one of its subtypes, because
     * that subtype has no name to list. An enum counts as concrete: its cases are instances.
     *
     * The walk runs over ancestors, the same app-scoped relation {@see overrideEdges()} reads, so a
     * subtype reached only through a vendor class in between is not found. That is the same scope
     * every override edge has.
     *
     * @return list<string>|null
     */
    public function concreteSubtypesOf(string $type): ?array
    {
        if (! isset($this->records[$type])) {
            return null;
        }

        $subtypes = [];

        foreach ($this->records as $fqcn => $record) {
            if ($fqcn !== $type && ! in_array($type, $this->ancestorsOf($fqcn), true)) {
                continue;
            }

            if (isset($this->anonymouslyExtended[$fqcn])) {
                return null;
            }

            if ($record['concrete']) {
                $subtypes[] = $fqcn;
            }
        }

        return $subtypes;
    }

    /**
     * The upward complement of {@see overrideEdges()}: a method a class INHERITS without overriding
     * runs in the parent, but Brain resolves the call against the receiver's static type, so it lands
     * on `Subclass::m` while the code lives at `Parent::m` — two unconnected nodes. The parent then
     * reports no callers even though every real call arrives through the subclass, and the parent's
     * own outbound work is cut off from everything upstream. Richter already resolves class CONSTANTS
     * to their declaring class ("an inherited constant still connects"); this is the method lane
     * catching up.
     *
     * Driven by the edge set rather than the records, and therefore emitted after the consolidated
     * loop the way {@see CodeGraphBuilder::declaresEdges()} is: an edge is drawn only for a member
     * node something already references. Emitting one per inherited method regardless would fan out
     * (a base class with 20 methods and 50 subclasses is 1000 edges) and, worse, invent
     * `Subclass::m` nodes nothing calls — which `seedsFor()`'s substring lookup would still match, so
     * a changed member could seed against a node no caller reaches.
     *
     * Oriented `Subclass::m → Ancestor::m`, so `callersOf(Ancestor::m)` climbs to the subclass's real
     * callers and `dependenciesOf(Subclass::m)` reaches the parent's outbound work.
     *
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @return list<array{source: string, target: string, type: string}>
     */
    public function inheritedEdges(array $edges): array
    {
        return self::inheritedEdgesFor($this->inheritanceMap(), $edges);
    }

    /**
     * The parent chain, declared-method names and trait bodies per class — everything {@see inheritedEdgesFor()}
     * needs, in a JSON-serialisable shape. The tracer runs inside the tracer branch, which may be a
     * child process, while the edge set it must be applied to only exists in the parent after both
     * branches merge; carrying the map out is what lets the two meet.
     *
     * `given` maps each method the class has from its traits, by lower-cased name, to the trait body
     * the name resolves to, after the `insteadof` and `as` adaptations. It is left out when richter did not scan
     * every trait the class uses, so the caller falls back to the trait declarations it can see.
     *
     * @return array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>}>
     */
    public function inheritanceMap(): array
    {
        return array_map(
            fn (array $record): array => ['parent' => $record['parent'], 'declared' => $record['declared']]
                + ($this->traits->knowsAll($record['traits']) ? ['given' => $this->traits->bodiesGivenBy($record['traits'])] : []),
            $this->records,
        );
    }

    /**
     * @param  array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>}>  $inheritance
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function inheritedEdgesFor(array $inheritance, array $edges): array
    {
        $inherited = [];
        $traits = TraitMethods::declarationsIn($edges);

        foreach ($edges as $edge) {
            foreach ([$edge['source'], $edge['target']] as $node) {
                if (preg_match('/^([\\w\\\\]+)::(\\w+)$/', $node, $matches) !== 1) {
                    continue;
                }

                [, $class, $method] = $matches;
                $record = $inheritance[$class] ?? null;
                if ($record === null) {
                    continue;
                }

                if (in_array($method, $record['declared'], true)) {
                    continue;
                }

                $body = self::nearestBodyIn($inheritance, $traits, $class, $method);

                if ($body !== null) {
                    $inherited["{$class}::{$method}"] = ['source' => "{$class}::{$method}", 'target' => $body, 'type' => 'inherits'];
                }
            }
        }

        return array_values($inherited);
    }

    /**
     * The member node whose body runs for the method, in a trait or an ancestor class. A class's own
     * traits come first, then its parent and the parent's traits, the same order PHP resolves them
     * in. An interface declares no body, so an edge to it would carry reachability to code that does
     * not exist. Stops at the first ancestor richter did not scan, matching {@see ancestorsOf()}'s
     * app-scoped rule. A map without `given` falls back to the trait declarations in the edge set,
     * which know no `insteadof` or `as`.
     *
     * @param  array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>}>  $inheritance
     * @param  array{uses: array<string, list<string>>, declared: array<string, array<string, true>>}  $traits
     */
    private static function nearestBodyIn(array $inheritance, array $traits, string $fqcn, string $method): ?string
    {
        $trait = TraitMethods::bodyFor($inheritance, $traits, $fqcn, $method);

        if ($trait !== null) {
            return $trait;
        }

        $seen = [];
        $parent = $inheritance[$fqcn]['parent'] ?? null;

        while ($parent !== null && ! isset($seen[$parent])) {
            $seen[$parent] = true;
            $record = $inheritance[$parent] ?? null;

            if ($record === null) {
                return null;
            }

            if (in_array($method, $record['declared'], true)) {
                return "{$parent}::{$method}";
            }

            $trait = TraitMethods::bodyFor($inheritance, $traits, $parent, $method);

            if ($trait !== null) {
                return $trait;
            }

            $parent = $record['parent'];
        }

        return null;
    }

    /**
     * A trait can call a method it only declares abstract; the call lands on that declaration, and
     * the class that uses the trait, a descendant of it, or an ancestor of it gives the body that runs.
     *
     * @param  array<string, array{name: string, body: string}>  $methods  the class's dispatchable methods
     * @param  list<string>  $ancestors
     * @return list<array{source: string, target: string, type: string}>
     */
    private function abstractTraitEdges(string $fqcn, array $methods, array $ancestors): array
    {
        $edges = [];

        foreach ([$fqcn, ...$ancestors] as $user) {
            foreach ($this->traits->abstractsBy($this->records[$user]['traits']) as $key => $declarations) {
                $bodies = $this->bodiesImplementing($fqcn, $key, $methods, $user === $fqcn ? $ancestors : null);

                // A call typed as the using class, or as a class between it and this one, lands on
                // that class's member node, and the walk takes no second hierarchy hop after the
                // `inherits` one, so each of those nodes needs the edge too.
                $name = (string) strstr($declarations[0], '::');
                $sources = [...$declarations, ...array_map(static fn (string $class): string => $class . $name, $this->classesFrom($fqcn, $user, $ancestors))];

                foreach ($sources as $source) {
                    array_push($edges, ...array_map(static fn (string $body): array => ['source' => $source, 'target' => $body, 'type' => 'override'], $bodies));
                }
            }
        }

        return $edges;
    }

    /**
     * The class and each of its ancestors that is the user or descends from it.
     *
     * @param  list<string>  $ancestors
     * @return list<string>
     */
    private function classesFrom(string $fqcn, string $user, array $ancestors): array
    {
        return array_values(array_filter(
            [$fqcn, ...$ancestors],
            fn (string $class): bool => $class === $user || in_array($user, $this->ancestorsOf($class), true),
        ));
    }

    /**
     * The bodies that implement an abstract trait method in the class: a method it declares or gets
     * from a trait. When the class itself uses the trait, its own private method counts too, and
     * else each ancestor's method: the ancestors come breadth first with interfaces among them, so
     * every candidate gets the edge rather than a guess at the nearest.
     *
     * @param  array<string, array{name: string, body: string}>  $methods
     * @param  list<string>|null  $ancestors  null when an ancestor uses the trait, not the class
     * @return list<string>
     */
    private function bodiesImplementing(string $fqcn, string $key, array $methods, ?array $ancestors): array
    {
        if (isset($methods[$key])) {
            return [$methods[$key]['body']];
        }

        if ($ancestors === null) {
            return [];
        }

        $own = array_find($this->records[$fqcn]['declared'], static fn (string $name): bool => strtolower($name) === $key);

        if ($own !== null) {
            return ["{$fqcn}::{$own}"];
        }

        return array_values(array_filter(
            array_map(fn (string $ancestor): ?string => $this->dispatchableMethods($ancestor)[$key]['body'] ?? null, $ancestors),
            static fn (?string $body): bool => $body !== null,
        ));
    }

    /**
     * The overridable methods a class declares or gets from its traits, keyed by lower-cased name,
     * each with its name and the member node whose body runs. The class's own declaration wins over
     * its traits.
     *
     * @return array<string, array{name: string, body: string}>
     */
    private function dispatchableMethods(string $fqcn): array
    {
        if (! isset($this->dispatchable[$fqcn])) {
            $own = [];

            foreach ($this->records[$fqcn]['methods'] as $method) {
                $own[strtolower($method)] = ['name' => $method, 'body' => "{$fqcn}::{$method}"];
            }

            $this->dispatchable[$fqcn] = $own + $this->traits->givenBy($this->records[$fqcn]['traits']);
        }

        return $this->dispatchable[$fqcn];
    }

    /** @return list<string> */
    private function declaredMethods(ClassLike $node): array
    {
        return array_values(array_map(static fn (ClassMethod $method): string => $method->name->toString(), $node->getMethods()));
    }

    private function parentOf(ClassLike $node): ?string
    {
        // Only a class has a single parent; an interface's `extends` is a list, handled as interfaces.
        return $node instanceof Class_ && $node->extends instanceof Name
            ? AppFiles::resolveName($node->extends)
            : null;
    }

    /** @return list<string> */
    private function interfacesOf(ClassLike $node): array
    {
        $names = match (true) {
            $node instanceof Class_, $node instanceof Enum_ => $node->implements,
            // interface-extends-interface: the extended interfaces are contracts too.
            $node instanceof Interface_ => $node->extends,
            default => [],
        };

        return array_values(array_map(AppFiles::resolveName(...), $names));
    }

    /**
     * Names of the methods a class declares that can participate in an override: public/protected
     * instance methods, excluding the constructor. See the class docblock for the rationale.
     *
     * @return list<string>
     */
    private function overridableMethods(ClassLike $node): array
    {
        $methods = [];

        foreach ($node->getMethods() as $method) {
            if ($method->isPrivate()) {
                continue;
            }

            if ($method->isStatic()) {
                continue;
            }

            if ($method->name->toLowerString() === '__construct') {
                continue;
            }

            $methods[] = $method->name->toString();
        }

        return $methods;
    }

    /**
     * All app-scanned ancestors of a class, transitively: the parent chain plus implemented interfaces
     * and their parents. An ancestor richter never scanned (a vendor base) is absent from the records,
     * so the traversal records it but does not recurse through it — CHA is app-scoped (OQ3). Only
     * scanned ancestors are returned, since only they have known methods to match.
     *
     * @return list<string>
     */
    private function ancestorsOf(string $fqcn): array
    {
        $seen = [];
        $queue = $this->directAncestors($fqcn);

        while ($queue !== []) {
            $ancestor = array_shift($queue);

            if (isset($seen[$ancestor])) {
                continue;
            }

            $seen[$ancestor] = true;

            // Traverse THROUGH an ancestor only when richter scanned it; a vendor base's own ancestors
            // are unknown, so recursion stops there.
            if (isset($this->records[$ancestor])) {
                $queue = [...$queue, ...$this->directAncestors($ancestor)];
            }
        }

        return array_values(array_filter(array_keys($seen), fn (string $ancestor): bool => isset($this->records[$ancestor])));
    }

    /** @return list<string> */
    private function directAncestors(string $fqcn): array
    {
        $record = $this->records[$fqcn] ?? null;

        if ($record === null) {
            return [];
        }

        return array_values(array_filter(
            [$record['parent'], ...$record['interfaces']],
            static fn (?string $ancestor): bool => $ancestor !== null,
        ));
    }
}
