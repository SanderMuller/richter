<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Use_;
use SanderMuller\Richter\Graph\CodeGraphBuilder;
use SanderMuller\Richter\Graph\InstanceCallResolution;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\HydrationSurface;
use SanderMuller\Richter\Support\ImportedNames;
use SanderMuller\Richter\Support\RelationIndex;
use SanderMuller\Richter\Support\Types\ClassTypeIndex;
use SanderMuller\Richter\Support\Types\ReceiverType;
use SanderMuller\Richter\Support\Types\ReturnedClasses;
use SanderMuller\Richter\Support\Types\TypeReader;
use SanderMuller\Richter\Support\Types\TypeResolver;
use SanderMuller\Richter\Support\Types\TypeTerm;

/**
 * A call on a value whose class the code states somewhere else than at the call: a typed parameter or
 * property, a local, a `foreach` value, an enum case, the result of another call.
 * {@see InstanceCallEdgeTracer} draws the two shapes that need no type (`$this->x()`, `new Foo()->x()`).
 * Without this lane a method that is only called on a typed value reads as called by nothing.
 *
 * The types come from what is written, never from a guess: declarations, docblocks, `instanceof`, a
 * relation's `hasMany(Comment::class)`, and the `@return` docblocks of Laravel's own query methods.
 * A value the code binds twice, or types as a union, can be either class, and each gets its edge.
 *
 * Emits `instance-call` to `Class::method`, which {@see InstanceCallResolution} keeps when the app
 * declares the method, and `loads-relation` when the method is a relation. A scope called on a query
 * links the scope method. A method of the model's custom query builder or collection links that
 * method, called on a query, a relation or a list of the model, or on the model itself.
 *
 * A call that saves or deletes a model runs the handlers of its model events, with no call to trace.
 * {@see ModelWrites} turns each such call into edges. A static call that builds the model, as
 * `Post::find()` does, runs the code that loads it ({@see HydrationSurface::loadedBy()}).
 *
 * Cross-file, so it accumulates via {@see collect()} across the consolidated AST pass in
 * {@see CodeGraphBuilder} and answers after it.
 *
 * @internal
 */
final class TypedCallTracer
{
    private readonly ClassTypeIndex $classes;

    /** @var array<string, list<array{on: TypeTerm, method: string, onThis: bool, static: bool}>> calling member => its calls */
    private array $calls = [];

    /** @var array<string, list<array{abilities: list<string>, model: TypeTerm|null}>> calling member => its ability checks */
    private array $abilityChecks = [];

    public function __construct()
    {
        $this->classes = new ClassTypeIndex();
    }

    /**
     * @param  list<ClassLike>  $classLikes  every class-like in one file, any depth
     * @param  list<Use_>  $uses  the file's imports, for the names in its docblocks
     */
    public function collect(array $classLikes, array $uses): void
    {
        $aliases = ImportedNames::aliases($uses);

        foreach ($classLikes as $node) {
            $fqcn = $node->namespacedName?->toString();

            if ($fqcn === null) {
                continue;
            }

            $reader = new TypeReader($aliases, (string) $node->namespacedName?->slice(0, -1)?->toString());
            $this->classes->collect($node, $fqcn, $reader);

            foreach ($node->getMethods() as $method) {
                $body = TypedCallCollector::read($method, $fqcn, $reader);

                if ($body->calls !== []) {
                    $this->calls["{$fqcn}::{$method->name->toString()}"] = $body->calls;
                }

                if ($body->abilityChecks !== []) {
                    $this->abilityChecks["{$fqcn}::{$method->name->toString()}"] = $body->abilityChecks;
                }

                // Only a method that declares an app type can give a dispatch its job.
                if ($method->stmts !== null && $reader->native($method->returnType) !== []) {
                    $this->classes->collectReturned($fqcn, $method->name->toString(), $body->returned());
                }
            }
        }
    }

    /** What the collected methods really return, for a dispatch of a method's result. */
    public function returnedClasses(RelationIndex $relations, ClassHierarchyTracer $hierarchy): ReturnedClasses
    {
        return new ReturnedClasses($this->classes, new TypeResolver($this->classes, $relations), $hierarchy);
    }

    /** @return list<array{source: string, target: string, type: string}> */
    public function edges(RelationIndex $relations, HydrationSurface $surface): array
    {
        $resolver = new TypeResolver($this->classes, $relations);
        $edges = [];

        foreach ($this->calls as $source => $calls) {
            foreach ($calls as $call) {
                foreach ($resolver->typesOf($call['on']) as $type) {
                    $edges[] = $call['onThis'] ? $this->forwardedEdge($source, $type, $call['method']) : $this->callEdge($source, $type, $call['method'], $relations);
                    array_push($edges, ...ModelWrites::markers($source, $type, $call['method']));

                    if ($call['static'] && $type->kind === ReceiverType::OBJECT && $this->classes->buildsModel($type->class, $call['method'])) {
                        array_push($edges, ...$surface->loadedBy($source, $type->class));
                    }
                }
            }
        }

        return AppFiles::dedupeEdges(array_values(array_filter($edges, is_array(...))), byType: true);
    }

    /**
     * The {@see PolicyChecks} markers for the ability checks in the app's methods: one for each known model,
     * and one without a model when the value can be something else.
     *
     * @return list<array{source: string, target: string, type: string}>
     */
    public function abilityMarkers(RelationIndex $relations): array
    {
        $resolver = new TypeResolver($this->classes, $relations);
        $markers = [];

        foreach ($this->abilityChecks as $source => $checks) {
            foreach ($checks as $check) {
                $types = $check['model'] instanceof TypeTerm ? $resolver->typesOf($check['model']) : [];
                $models = array_values(array_filter($types, static fn (ReceiverType $type): bool => $type->kind === ReceiverType::OBJECT));

                // One for each class, so that a known policy of one does not hide that another has none.
                foreach (array_column($models, 'class') as $model) {
                    $markers[] = PolicyChecks::marker($source, $check['abilities'], $model);
                }

                // The value can also be something that the code does not show.
                if ($models === [] || count($models) < count($types) || ($check['model'] instanceof TypeTerm && $resolver->hasUnknownPart($check['model']))) {
                    $markers[] = PolicyChecks::marker($source, $check['abilities'], null);
                }
            }
        }

        return $markers;
    }

    /** @return array{source: string, target: string, type: string}|null */
    private function callEdge(string $source, ReceiverType $type, string $method, RelationIndex $relations): ?array
    {
        $custom = $this->classes->customClassOf($type);

        if ($custom !== null && $this->classes->returnOf($custom, $method) !== null) {
            return ['source' => $source, 'target' => "{$custom}::{$method}", 'type' => 'instance-call'];
        }

        if ($type->kind === ReceiverType::MANY) {
            return null;
        }

        if ($type->kind !== ReceiverType::OBJECT) {
            $scope = $relations->scopeOf($type->class, $method);

            return $scope === null ? null : ['source' => $source, 'target' => $scope, 'type' => 'instance-call'];
        }

        $relation = $relations->relationOf($type->class, $method);

        if ($relation !== null) {
            return ['source' => $source, 'target' => "{$relation['owner']}::{$method}", 'type' => 'loads-relation'];
        }

        $target = "{$type->class}::{$method}";

        // Recursion is not reach, as in InstanceCallEdgeTracer.
        if ($target === $source) {
            return null;
        }

        return $this->classes->returnOf($type->class, $method) === null
            ? $this->forwardedEdge($source, $type, $method)
            : ['source' => $source, 'target' => $target, 'type' => 'instance-call'];
    }

    /**
     * A builder method called on the model itself, as `Post::published()` or `$post->published()`.
     * {@see StaticCallEdgeTracer} and {@see InstanceCallEdgeTracer} draw the call to the model, where
     * no such method is.
     *
     * @return array{source: string, target: string, type: string}|null
     */
    private function forwardedEdge(string $source, ReceiverType $type, string $method): ?array
    {
        $builder = $type->kind === ReceiverType::OBJECT ? $this->classes->forwardedTo($type->class, $method) : null;

        return $builder === null ? null : ['source' => $source, 'target' => "{$builder}::{$method}", 'type' => 'instance-call'];
    }
}
