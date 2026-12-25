<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\ClassLineage;
use SanderMuller\Richter\Support\HydrationSurface;
use SanderMuller\Richter\Support\LoadableClass;
use SanderMuller\Richter\Support\ParentClasses;

/**
 * The custom query builders and collections of the graph, and the models that query through them.
 *
 * A model links only to the members that Eloquent runs of such a class ({@see HydrationSurface}). A
 * method that the class adds runs where code calls it, on a query or a list that names the model or a
 * relation to it, and never the class. This says which models those are.
 *
 * @internal
 */
final readonly class CustomEloquentClasses
{
    /** @var array<string, list<class-string>> class-like that names them => the classes, where they load */
    private array $namedBy;

    public function __construct(private CodeGraph $graph)
    {
        $namedBy = [];

        foreach ($graph->nodes() as $node) {
            $classes = array_map(self::classOf(...), $graph->outgoingTargetsOfType([$node], 'eloquent-class'));
            $classes = array_values(array_filter(array_unique($classes), LoadableClass::exists(...)));

            if ($classes !== []) {
                $namedBy[$node] = $classes;
            }
        }

        $this->namedBy = $namedBy;
    }

    /**
     * The classes that a query runs which starts at one of the types: those the types name, and those
     * of the models that their relations return.
     *
     * @param  list<string>  $types  a class and the app types it builds on
     * @return list<string>
     */
    public function queriedThrough(array $types): array
    {
        $related = $this->graph->outgoingTargetsOfType($this->graph->outgoingTargetsOfType($types, 'declares'), 'relation-to-model');
        $sources = array_flip([...$types, ...array_merge(...array_map(self::appTypesOf(...), $related))]);

        return array_values(array_unique(array_merge(...array_values(array_intersect_key($this->namedBy, $sources)))));
    }

    /**
     * The models that query through a class built on one of the types, and the classes with a relation
     * to such a model.
     *
     * @param  list<string>  $types
     * @return list<string>
     */
    public function modelsQuerying(array $types): array
    {
        $wanted = array_flip($types);
        $sources = array_keys(array_filter($this->namedBy, static fn (array $classes): bool => array_any($classes, static fn (string $class): bool => array_intersect_key(array_flip(self::appTypesOf($class)), $wanted) !== [])));
        $models = $this->withTraitUsers($sources);
        $models = [...$models, ...ParentClasses::descendantsOf($models, $this->graph->parentClasses())];

        $owners = array_map(self::classOf(...), $this->sourcesOf($models, 'relation-to-model'));

        return array_values(array_unique([...$models, ...$this->withTraitUsers($owners)]));
    }

    /**
     * The constructors of the custom classes built on the type, from which every query or list of
     * their models is reached. Empty for a type that no such class builds on.
     *
     * @return list<string>
     */
    public function constructorsOf(string $type): array
    {
        $classes = array_filter(array_unique(array_merge(...array_values($this->namedBy))), static fn (string $class): bool => in_array($type, self::appTypesOf($class), strict: true));

        return array_values(array_map(static fn (string $class): string => "{$class}::__construct", $classes));
    }

    /**
     * Whether the type is part of a custom class and no code outside that class calls one of the nodes.
     * Such a method shows no query that runs it.
     *
     * @param  list<string>  $nodes
     */
    public function isCalledOnlyByItself(array $nodes, string $type): bool
    {
        $constructors = $this->constructorsOf($type);

        if ($constructors === []) {
            return false;
        }

        $family = array_merge(...array_map(static fn (string $constructor): array => self::appTypesOf(self::classOf($constructor)), $constructors));
        $callers = $this->graph->callersOf($nodes, excludeTypes: ImpactAnalyzer::SELECTION_EXCLUDED_EDGE_TYPES, freeTypes: ImpactAnalyzer::SELECTION_FREE_EDGE_TYPES);

        return ! array_any($callers, static fn (array $hop): bool => ! in_array($hop['via'], CodeGraph::STRUCTURAL_EDGE_TYPES, strict: true) && ! in_array(self::classOf($hop['node']), $family, strict: true));
    }

    /** @return list<string> the class and the app types it builds on */
    public static function appTypesOf(string $class): array
    {
        return array_values(array_filter([$class, ...LoadableClass::exists($class) || trait_exists($class) ? ClassLineage::of($class) : []], AppNamespace::isInApp(...)));
    }

    /**
     * @param  list<string>  $types
     * @return list<string>
     */
    private function withTraitUsers(array $types): array
    {
        for ($pending = $types; $pending !== [];) {
            $pending = array_values(array_diff($this->sourcesOf($pending, 'uses-trait'), $types));
            $types = [...$types, ...$pending];
        }

        return $types;
    }

    /**
     * @param  list<string>  $targets
     * @return list<string>
     */
    private function sourcesOf(array $targets, string $type): array
    {
        $edges = array_filter(array_merge(...array_map($this->graph->edgesTo(...), $targets)), static fn (array $edge): bool => $edge['via'] === $type);

        return array_values(array_unique(array_column($edges, 'node')));
    }

    private static function classOf(string $node): string
    {
        return explode('::', $node, 2)[0];
    }
}
