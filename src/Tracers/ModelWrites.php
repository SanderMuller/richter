<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\HydrationSurface;
use SanderMuller\Richter\Support\ModelObservers;
use SanderMuller\Richter\Support\Types\ReceiverType;

/**
 * The code that runs when a method saves, deletes or restores a model: the handlers another class
 * registers on the model ({@see ModelEventTracer}), the model's own boot hooks, the methods a booted
 * package trait calls back ({@see ModelFactoryTracer::packageCallbacks()}), and its observers.
 * `$post->saveOrFail()` names none of them, so a change to a handler reached no method that saves a
 * post, and no test that only runs such a method.
 *
 * {@see TypedCallTracer} marks each writing call with an edge from the method to the model. The marker
 * never reaches the graph: an edge to the model's class node would link every writer to every change
 * in the model. {@see edges()} and {@see observerEdges()} replace it with `model-write` edges to the
 * handlers, and {@see withoutMarkers()} drops it.
 *
 * A write of a many-to-many relation with a pivot class (`->using()`) marks that class too, and links
 * to its constructor. That edge is no marker, and stays.
 *
 * A `model-event` edge does not say which event it is for, so a writer is linked to all of them. An
 * observer method is named after its event, so only the events of that write are linked.
 *
 * @internal
 */
final class ModelWrites
{
    public const string EDGE_TYPE = 'model-write';

    private const string MARKER = 'writes-model:';

    /** Calls on a model that write it. `saveQuietly()` and its kin fire no event. */
    private const array ON_MODEL = [
        'save' => 'save', 'saveOrFail' => 'save', 'push' => 'save', 'update' => 'save', 'updateOrFail' => 'save',
        'touch' => 'save', 'increment' => 'save', 'decrement' => 'save',
        'delete' => 'delete', 'deleteOrFail' => 'delete', 'forceDelete' => 'delete', 'forceDestroy' => 'delete', 'destroy' => 'delete',
        'restore' => 'restore',
    ];

    /** Calls on a query or a relation that build or load a model and then save it. A bulk `update()` fires no event. */
    private const array ON_QUERY = [
        'create' => 'save', 'forceCreate' => 'save', 'createOrFirst' => 'save', 'firstOrCreate' => 'save', 'updateOrCreate' => 'save',
        'incrementOrCreate' => 'save', 'restoreOrCreate' => 'restore-or-create', 'createOrRestore' => 'restore-or-create', 'createMany' => 'save', 'save' => 'save', 'saveMany' => 'save',
    ];

    /**
     * Calls on a many-to-many relation that write its rows. With a pivot class (`->using()`), Eloquent
     * builds, saves or deletes one object of that class for each row, so its events fire.
     */
    public const array ON_PIVOT = [
        'attach' => ['save'], 'updateExistingPivot' => ['save'], 'detach' => ['delete'], 'toggle' => ['save', 'delete'],
        'sync' => ['save', 'delete'], 'syncWithoutDetaching' => ['save'], 'syncWithPivotValues' => ['save', 'delete'],
    ];

    /** Calls on a many-to-many relation that save or find the related model, and attach it. */
    public const array ATTACHING = ['save', 'saveMany', 'create', 'createMany', 'forceCreate', 'firstOrCreate', 'createOrFirst', 'updateOrCreate', 'restoreOrCreate', 'createOrRestore', 'incrementOrCreate'];

    private const array EVENTS = [
        'save' => ['creating', 'created', 'updating', 'updated', 'saving', 'saved'],
        'delete' => ['deleting', 'deleted', 'trashed', 'forceDeleting', 'forceDeleted'],
        'restore' => ['restoring', 'restored', 'updating', 'updated', 'saving', 'saved'],
        'restore-or-create' => ['creating', 'created', 'updating', 'updated', 'saving', 'saved', 'restoring', 'restored'],
    ];

    /** @return list<array{source: string, target: string, type: string}> */
    public static function markers(string $source, ReceiverType $type, string $method): array
    {
        $write = match ($type->kind) {
            // A static call names the model too: `Post::create()`.
            ReceiverType::OBJECT => self::ON_MODEL[$method] ?? self::ON_QUERY[$method] ?? null,
            ReceiverType::BUILDER, ReceiverType::RELATION => self::ON_QUERY[$method] ?? null,
            default => null,
        };

        $markers = $write === null ? [] : [['source' => $source, 'target' => $type->class, 'type' => self::MARKER . $write]];

        foreach ($type->pivot === '' ? [] : self::pivotWrites($method) as $pivotWrite) {
            $markers[] = ['source' => $source, 'target' => $type->pivot, 'type' => self::MARKER . $pivotWrite];
            // Each row is an object of the pivot class, and the methods of Eloquent that it replaces run. No
            // `constructs` edge: Eloquent builds the object, which {@see FrameworkBuiltClasses} asks about.
            $markers[] = ['source' => $source, 'target' => "{$type->pivot}::__construct", 'type' => self::EDGE_TYPE];
        }

        return $markers;
    }

    /** @return list<'save'|'delete'> */
    private static function pivotWrites(string $method): array
    {
        // `attachOrFail()` runs `attach()` in a transaction, and every other pivot write has such a twin.
        return in_array($method, self::ATTACHING, true) ? ['save'] : self::ON_PIVOT[(string) preg_replace('/OrFail$/', '', $method)] ?? [];
    }

    /**
     * The edges, with each marker repeated for every app subclass of its model. A value typed as the
     * parent can be any of them, and then the write runs the subclass's hooks and observers too.
     *
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @param  array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>, abstract?: array<string, list<string>>}>  $inheritance
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function withSubclasses(array $edges, array $inheritance): array
    {
        $subclasses = [];
        $all = [];

        foreach ($edges as $edge) {
            $all[] = $edge;

            if (str_starts_with($edge['type'], self::MARKER)) {
                $subclasses[$edge['target']] ??= ModelEventTracer::subclassesOf($edge['target'], $inheritance);

                foreach ($subclasses[$edge['target']] as $subclass) {
                    $all[] = ['source' => $edge['source'], 'target' => $subclass, 'type' => $edge['type']];
                }
            }
        }

        return $all;
    }

    /**
     * Each writer to the registered handlers, the boot hooks and the package callbacks of the model it writes.
     *
     * @param  list<array{source: string, target: string, type: string}>  $edges  the edges that hold the markers
     * @param  list<array{source: string, target: string, type: string}>  $modelEventEdges  {@see ModelEventTracer::edges()}
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function edges(array $edges, array $modelEventEdges, HydrationSurface $surface): array
    {
        $runs = [];

        foreach ($modelEventEdges as $edge) {
            $runs[$edge['source']][] = $edge['target'];
        }

        $hooks = [];
        $writes = [];

        foreach (self::markersIn($edges) as $marker) {
            $model = $marker['target'];
            $hooks[$model] ??= [
                ...array_filter($surface->surfaceOf($model), static fn (string $node): bool => preg_match('/::boot\w*$/', $node) === 1),
                ...ModelFactoryTracer::packageCallbacks($model),
            ];

            foreach ([...$runs[$model] ?? [], ...$hooks[$model]] as $target) {
                $writes[] = ['source' => $marker['source'], 'target' => $target, 'type' => self::EDGE_TYPE];
            }
        }

        return self::withoutLoops($writes);
    }

    /**
     * Each writer to the observer methods that its write runs.
     *
     * @param  list<array{source: string, target: string, type: string}>  $markers  {@see markersIn()}
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function observerEdges(array $markers, ModelObservers $observers): array
    {
        $writes = [];

        foreach ($markers as $marker) {
            foreach ($observers->handlersOf($marker['target'], self::EVENTS[substr($marker['type'], strlen(self::MARKER))] ?? []) as $handler) {
                $writes[] = ['source' => $marker['source'], 'target' => $handler, 'type' => self::EDGE_TYPE];
            }
        }

        return self::withoutLoops($writes);
    }

    /**
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function markersIn(array $edges): array
    {
        return array_values(array_filter($edges, static fn (array $edge): bool => str_starts_with($edge['type'], self::MARKER)));
    }

    /**
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function withoutMarkers(array $edges): array
    {
        return array_values(array_filter($edges, static fn (array $edge): bool => ! str_starts_with($edge['type'], self::MARKER)));
    }

    /**
     * A handler that saves the model again is no new reach.
     *
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @return list<array{source: string, target: string, type: string}>
     */
    private static function withoutLoops(array $edges): array
    {
        return AppFiles::dedupeEdges(array_values(array_filter($edges, static fn (array $edge): bool => $edge['source'] !== $edge['target'])), byType: true);
    }
}
