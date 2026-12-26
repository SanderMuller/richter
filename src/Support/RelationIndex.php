<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

use LaraMint\LaravelBrain\Analysis\ModelAnalyzer;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUse;
use SanderMuller\Richter\Analysis\ImpactAnalyzer;
use SanderMuller\Richter\Graph\CodeGraphBuilder;
use SanderMuller\Richter\Tracers\ClassHierarchyTracer;
use SanderMuller\Richter\Tracers\ConstantReferenceTracer;

/**
 * Which model a relation method returns — the map Laravel Brain almost builds and then discards.
 *
 * Brain reads the same `$this->hasMany(Comment::class)` call ({@see ModelAnalyzer::RELATIONSHIP_METHODS})
 * but keeps only `['type' => …, 'related' => …]`, dropping the method that declared it, so its graph
 * can say "Post relates to Comment" and never "`comments` returns a Comment". Without the method
 * name, a traversal or a dotted eager-load path has nothing to resolve its next hop against.
 *
 * The target is read from the CALL ARGUMENT, not from a return type, which is what keeps this an
 * index rather than type inference: every hop after the first is a lookup here, and only the root of
 * a chain needs a declared type. A relation that narrows another one, such as
 * `return $this->members()->wherePivot(...)`, has the target of that one, and its declared return type
 * gives only the kind.
 *
 * Cross-file by nature — the model, the trait it uses and the code that traverses it are different
 * files — so it accumulates via {@see collect()} across the consolidated AST pass in
 * {@see CodeGraphBuilder} and answers only after every file has been collected.
 *
 * @internal
 */
final class RelationIndex
{
    /** Marks a method as a query scope under its own name (Laravel 12). */
    private const string SCOPE_ATTRIBUTE = 'Illuminate\\Database\\Eloquent\\Attributes\\Scope';

    /**
     * @var array<string, array{parent: string|null, traits: list<string>, isTrait: bool, relations: array<string, array{related: string, toMany: bool, isStatic?: true, pivot?: string}>, narrowed: array<string, array{narrows: string, toMany: bool, pivot?: string}>, scopes: array<string, string>}>
     *   keyed by FQCN
     */
    private array $records = [];

    /** Trait relations are copied in once, on first lookup — every file must be collected first. */
    private bool $traitsMerged = false;

    /**
     * Record every class-like in one file. Fed per file by the consolidated AST loop in
     * {@see CodeGraphBuilder}; call once per file, then query.
     *
     * @param  list<ClassLike>  $classLikes  every ClassLike in the file, any depth
     */
    public function collect(array $classLikes): void
    {
        foreach ($classLikes as $node) {
            $fqcn = $node->namespacedName?->toString();

            if ($fqcn === null) {
                continue;
            }

            $this->records[$fqcn] = [
                'parent' => $node instanceof Class_ && $node->extends instanceof Name ? AppFiles::resolveName($node->extends) : null,
                'traits' => $this->traitsUsedBy($node),
                'isTrait' => $node instanceof Trait_,
                'relations' => RelationMethods::in($node, $fqcn),
                'narrowed' => RelationMethods::narrowedIn($node, $fqcn),
                'scopes' => $this->scopesIn($node),
            ];

            $this->traitsMerged = false;
        }
    }

    /**
     * The relation `$class::$method` resolves to, or null when neither the class, its ancestors, nor
     * its traits declare one.
     *
     * `owner` is the class an edge should name: the declaring ancestor for an inherited relation, and
     * the USING class for one a trait supplies. That split is not a preference — this package treats
     * a trait method as copied into the using class rather than dispatched (the rule
     * {@see ClassHierarchyTracer} and
     * {@see ConstantReferenceTracer} both follow), so a
     * `SomeTrait::comments` node would name code no call ever reaches.
     *
     * `static::class` in a parent is the class of the model that the call is on, so that is the answer.
     *
     * @return array{owner: string, method: string, related: string, toMany: bool, pivot?: string}|null
     */
    public function relationOf(string $class, string $method): ?array
    {
        $this->mergeTraits();

        return $this->declaredRelationOf(ltrim($class, '\\'), $method, []);
    }

    /**
     * A relation that narrows another one is read against the class of the call too, because a child can
     * replace the other one.
     *
     * @param  array<string, true>  $narrowing  the relations that lead here, for two that narrow each other
     * @return array{owner: string, method: string, related: string, toMany: bool, pivot?: string}|null
     */
    private function declaredRelationOf(string $class, string $method, array $narrowing): ?array
    {
        $fqcn = $class;
        $seen = [];

        while (isset($this->records[$fqcn]) && ! isset($seen[$fqcn])) {
            $seen[$fqcn] = true;
            $relation = $this->records[$fqcn]['relations'][$method] ?? null;
            $narrowed = $this->records[$fqcn]['narrowed'][$method] ?? null;

            if ($relation === null && $narrowed !== null && ! isset($narrowing[$method])) {
                $relation = $this->declaredRelationOf($class, $narrowed['narrows'], [...$narrowing, $method => true]);
                $relation = $relation === null ? null : [...$relation, ...$narrowed];
            }

            if ($relation !== null) {
                return [
                    'owner' => $fqcn,
                    'method' => $method,
                    'related' => isset($relation['isStatic']) ? $class : $relation['related'],
                    'toMany' => $relation['toMany'],
                    ...isset($relation['pivot']) ? ['pivot' => $relation['pivot']] : [],
                ];
            }

            $fqcn = $this->records[$fqcn]['parent'] ?? '';
        }

        return null;
    }

    /**
     * The method a query scope call runs, as `Owner::method`, or null when neither the class, its
     * ancestors, nor its traits declare that scope. `published()` runs `scopePublished()`, or a method
     * named `published` with the `#[Scope]` attribute. Owner follows the rule {@see relationOf()} uses.
     */
    public function scopeOf(string $class, string $name): ?string
    {
        $this->mergeTraits();

        $fqcn = ltrim($class, '\\');
        $seen = [];

        while (isset($this->records[$fqcn]) && ! isset($seen[$fqcn])) {
            $seen[$fqcn] = true;
            $method = $this->records[$fqcn]['scopes'][strtolower($name)] ?? null;

            if ($method !== null) {
                return "{$fqcn}::{$method}";
            }

            $fqcn = $this->records[$fqcn]['parent'] ?? '';
        }

        return null;
    }

    /**
     * An edge from each indexed relation METHOD to the model it returns, and to the pivot class that
     * `->using()` names.
     *
     * Brain's `model-relationship` says two models are related, class to class. That is a different
     * claim, and it leaves a traversal's terminus unreachable: an edge into `Post::comments` names a
     * member, so walking back from `Comment` lands on the `Post` class node and stops there, never
     * reaching the code that read `$post->comments`. Changing the model a traversal ARRIVES at then
     * reports no callers at all.
     *
     * Counted toward risk, unlike the class-level association: `comments()` demonstrably returns a
     * `Comment` — the `hasMany(Comment::class)` argument says so — so a change to `Comment` really
     * does affect that method. It is a call-like dependency read from a declaration, neither an
     * association nor an over-approximation ({@see ImpactAnalyzer}). Each model that such a relation
     * loads holds a pivot, so that edge counts too.
     *
     * @return list<array{source: string, target: string, type: string}>
     */
    public function modelEdges(): array
    {
        $this->mergeTraits();

        $edges = [];

        foreach ($this->records as $fqcn => $record) {
            foreach (array_keys($record['relations'] + $record['narrowed']) as $method) {
                $relation = $this->relationOf($fqcn, $method);

                if ($relation === null || ($this->records[$relation['related']]['isTrait'] ?? false)) {
                    continue;
                }

                foreach ([$relation['related'], ...isset($relation['pivot']) ? [$relation['pivot']] : []] as $model) {
                    $edges[] = ['source' => "{$fqcn}::{$method}", 'target' => $model, 'type' => 'relation-to-model'];
                }
            }
        }

        return AppFiles::dedupeEdges($edges, byType: true);
    }

    /**
     * Whether this class has any relation at all here — the test for "the index can speak for this
     * model". A class it knows nothing about (never scanned, or every relation pointing at a vendor
     * model) must not have a missing relation reported against it: absence there is ignorance, not
     * evidence.
     */
    public function declaresAnyRelation(string $class): bool
    {
        $this->mergeTraits();

        $fqcn = ltrim($class, '\\');
        $seen = [];

        while (isset($this->records[$fqcn]) && ! isset($seen[$fqcn])) {
            $seen[$fqcn] = true;

            if ($this->records[$fqcn]['relations'] !== []) {
                return true;
            }

            $fqcn = $this->records[$fqcn]['parent'] ?? '';
        }

        return false;
    }

    /**
     * Whether any indexed class declares a relation by this NAME. The evidence that a segment is a
     * relation name at all, wherever it lives — which is what separates "pointed at the wrong model"
     * from "a method this index simply cannot read as a relation".
     */
    public function isRelationName(string $method): bool
    {
        $this->mergeTraits();

        return array_any($this->records, static fn (array $record): bool => isset($record['relations'][$method]));
    }

    /**
     * Copy the relations and the scopes of each trait into the classes that use it, for traits that
     * were themselves collected. Runs once per collection round rather than per lookup: a chain resolves hop by hop,
     * so a per-lookup merge would repeat the whole walk on every hop.
     */
    private function mergeTraits(): void
    {
        if ($this->traitsMerged) {
            return;
        }

        $this->traitsMerged = true;

        foreach ($this->records as $fqcn => $record) {
            foreach ($this->traitsOf($record['traits'], []) as $trait) {
                // A relation the class declares itself wins: the trait's copy is what the class overrode,
                // and the override is the code that runs.
                $declared = $this->records[$fqcn]['relations'] + $this->records[$fqcn]['narrowed'];

                foreach (array_diff_key($this->records[$trait]['relations'], $declared) as $method => $relation) {
                    // `self::class` in a trait is the class that uses it.
                    if ($this->records[$relation['related']]['isTrait'] ?? false) {
                        $relation['related'] = $fqcn;
                    }

                    $this->records[$fqcn]['relations'][$method] = $relation;
                }

                $this->records[$fqcn]['narrowed'] += array_diff_key($this->records[$trait]['narrowed'], $declared);
                $this->records[$fqcn]['scopes'] += $this->records[$trait]['scopes'];
            }
        }
    }

    /**
     * The collected traits in a list, each before the traits that it uses itself. `$seen` stops a
     * cyclic `use` from recursing forever — invalid PHP, but a parse of it must not hang a build.
     *
     * @param  list<string>  $traits
     * @param  array<string, true>  $seen
     * @return list<string>
     */
    private function traitsOf(array $traits, array $seen): array
    {
        $all = [];

        foreach ($traits as $trait) {
            if (isset($seen[$trait]) || ! isset($this->records[$trait])) {
                continue;
            }

            $seen[$trait] = true;
            $all = [...$all, $trait, ...$this->traitsOf($this->records[$trait]['traits'], $seen)];
        }

        return $all;
    }

    /**
     * The query scopes one class-like declares, keyed by the lowercased name a call uses: a
     * `scopeX()` method, or a method with the `#[Scope]` attribute.
     *
     * @return array<string, string>
     */
    private function scopesIn(ClassLike $node): array
    {
        $scopes = [];

        foreach ($node->getMethods() as $method) {
            $name = $method->name->toString();

            if (preg_match('/^scope([A-Z].*)$/', $name, $match) === 1) {
                $scopes[strtolower($match[1])] = $name;
            }

            foreach ($method->attrGroups as $group) {
                foreach ($group->attrs as $attribute) {
                    // Laravel skips a private method with the attribute.
                    if (! $method->isPrivate() && AppFiles::resolveName($attribute->name) === self::SCOPE_ATTRIBUTE) {
                        $scopes[strtolower($name)] = $name;
                    }
                }
            }
        }

        return $scopes;
    }

    /**
     * The traits one class-like uses, read from its own statements rather than from the file's flat
     * trait-use list: a file declaring two classes would otherwise give each the other's traits.
     *
     * @return list<string>
     */
    private function traitsUsedBy(ClassLike $node): array
    {
        $traits = [];

        foreach ($node->stmts as $statement) {
            if (! $statement instanceof TraitUse) {
                continue;
            }

            foreach ($statement->traits as $trait) {
                $traits[] = AppFiles::resolveName($trait);
            }
        }

        return $traits;
    }
}
