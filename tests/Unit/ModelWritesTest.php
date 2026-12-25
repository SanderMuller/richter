<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Iterator;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\HydrationSurface;
use SanderMuller\Richter\Support\ModelObservers;
use SanderMuller\Richter\Support\Types\ReceiverType;
use SanderMuller\Richter\Tests\TestCase;
use SanderMuller\Richter\Tracers\ModelWrites;

final class ModelWritesTest extends TestCase
{
    private const string WRITER = 'App\\Actions\\ImportPosts::run';

    private const array INHERITANCE = [
        'App\\Observers\\PostObserver' => ['parent' => null, 'declared' => ['created', 'saved', 'deleting', 'restored', 'retrieved']],
    ];

    /** @return Iterator<string, array{ReceiverType, string, list<string>}> */
    public static function writes(): Iterator
    {
        $post = ReceiverType::object('App\\Models\\Post');
        $saved = ['created', 'saved'];

        yield 'a save on a model' => [$post, 'saveOrFail', $saved];
        yield 'a find or a create on a query' => [ReceiverType::builder('App\\Models\\Post'), 'firstOrCreate', $saved];
        yield 'a list that a relation creates' => [ReceiverType::relation('App\\Models\\User', 'App\\Models\\Post'), 'createMany', $saved];
        yield 'a save through a relation' => [ReceiverType::relation('App\\Models\\User', 'App\\Models\\Post'), 'save', $saved];
        yield 'an update on a model' => [$post, 'update', $saved];
        yield 'a static create' => [$post, 'create', $saved];
        yield 'a create on a query' => [ReceiverType::builder('App\\Models\\Post'), 'updateOrCreate', $saved];
        yield 'a save through a relation writes the related model' => [ReceiverType::relation('App\\Models\\User', 'App\\Models\\Post'), 'saveMany', $saved];
        yield 'a delete' => [$post, 'forceDelete', ['deleting']];
        yield 'a restore' => [$post, 'restore', ['restored', 'saved']];
        yield 'a restore or a create on a query' => [ReceiverType::builder('App\\Models\\Post'), 'restoreOrCreate', ['created', 'saved', 'restored']];
        yield 'a save that fires no event' => [$post, 'saveQuietly', []];
        yield 'a bulk update, which fires no event' => [ReceiverType::builder('App\\Models\\Post'), 'update', []];
        yield 'a bulk delete through a relation' => [ReceiverType::relation('App\\Models\\User', 'App\\Models\\Post'), 'delete', []];
        yield 'a call on a list' => [ReceiverType::many('App\\Models\\Post'), 'push', []];
        yield 'a read' => [$post, 'refresh', []];
    }

    /** @param  list<string>  $events */
    #[Test]
    #[DataProvider('writes')]
    public function a_write_runs_the_observer_methods_of_its_events(ReceiverType $on, string $method, array $events): void
    {
        $markers = ModelWrites::markers(self::WRITER, $on, $method);
        $observers = new ModelObservers([['source' => 'App\\Models\\Post', 'target' => 'App\\Observers\\PostObserver', 'type' => 'model-to-observer']], self::INHERITANCE);

        $edges = ModelWrites::observerEdges($markers, $observers);

        $this->assertSame(
            array_map(static fn (string $event): array => ['source' => self::WRITER, 'target' => "App\\Observers\\PostObserver::{$event}", 'type' => 'model-write'], $events),
            $edges,
        );
    }

    /** @return Iterator<string, array{string, list<string>}> */
    public static function pivotWrites(): Iterator
    {
        yield 'attach' => ['attach', ['created', 'saved']];
        yield 'update a row' => ['updateExistingPivot', ['created', 'saved']];
        yield 'detach' => ['detach', ['deleting']];
        yield 'sync' => ['sync', ['created', 'saved', 'deleting']];
        yield 'sync in a transaction' => ['syncOrFail', ['created', 'saved', 'deleting']];
        yield 'sync that keeps the other rows' => ['syncWithoutDetaching', ['created', 'saved']];
        yield 'sync with values' => ['syncWithPivotValues', ['created', 'saved', 'deleting']];
        yield 'toggle' => ['toggle', ['created', 'saved', 'deleting']];
        yield 'a model that the relation creates' => ['create', ['created', 'saved']];
        yield 'a bulk update of the models' => ['update', []];
        yield 'a read' => ['get', []];
    }

    /** @param  list<string>  $events */
    #[Test]
    #[DataProvider('pivotWrites')]
    public function a_write_of_a_relation_row_runs_the_observer_methods_of_the_pivot_class(string $method, array $events): void
    {
        $observers = new ModelObservers([['source' => 'App\\Models\\Membership', 'target' => 'App\\Observers\\PostObserver', 'type' => 'model-to-observer']], self::INHERITANCE);
        $markers = ModelWrites::markers(self::WRITER, ReceiverType::relation('App\\Models\\Club', 'App\\Models\\User', 'App\\Models\\Membership'), $method);

        $this->assertSame(
            array_map(static fn (string $event): string => "App\\Observers\\PostObserver::{$event}", $events),
            array_column(ModelWrites::observerEdges(ModelWrites::markersIn($markers), $observers), 'target'),
        );
        $this->assertSame([], ModelWrites::markers(self::WRITER, ReceiverType::relation('App\\Models\\Club', 'App\\Models\\User'), 'attach'));
    }

    #[Test]
    public function a_write_runs_the_registered_handlers_and_the_boot_hooks_of_that_model(): void
    {
        $surface = new HydrationSurface();
        $surface->collect(array_values(new NodeFinder()->findInstanceOf(AppFiles::parseResolved(<<<'PHP'
            <?php
            namespace App\Models;
            class Post
            {
                protected static function booted(): void {}
                protected function casts(): array { return []; }
            }
            PHP) ?? [], ClassLike::class)));
        $markers = ModelWrites::markers(self::WRITER, ReceiverType::object('App\\Models\\Post'), 'save');

        $edges = ModelWrites::edges($markers, [
            ['source' => 'App\\Models\\Post', 'target' => 'App\\Support\\PostCache::forget', 'type' => 'model-event'],
            ['source' => 'App\\Models\\Comment', 'target' => 'App\\Support\\CommentCache::forget', 'type' => 'model-event'],
        ], $surface);

        $this->assertSame(['App\\Support\\PostCache::forget', 'App\\Models\\Post::booted'], array_column($edges, 'target'));
    }

    #[Test]
    public function a_write_through_a_parent_type_counts_for_its_subclasses(): void
    {
        $markers = ModelWrites::markers(self::WRITER, ReceiverType::object('App\\Models\\Entry'), 'delete');
        $call = ['source' => self::WRITER, 'target' => 'App\\Models\\Entry::archive', 'type' => 'instance-call'];

        $edges = ModelWrites::withSubclasses([$call, ...$markers], [
            'App\\Models\\Entry' => ['parent' => null, 'declared' => []],
            'App\\Models\\Article' => ['parent' => 'App\\Models\\Entry', 'declared' => []],
            'App\\Models\\Column' => ['parent' => 'App\\Models\\Article', 'declared' => []],
            'App\\Models\\Post' => ['parent' => null, 'declared' => []],
        ]);

        $this->assertSame(
            ['App\\Models\\Entry::archive', 'App\\Models\\Entry', 'App\\Models\\Article', 'App\\Models\\Column'],
            array_column($edges, 'target'),
        );
        $this->assertCount(3, ModelWrites::markersIn($edges));
    }

    #[Test]
    public function an_observer_method_from_a_trait_is_named_on_the_trait(): void
    {
        $markers = ModelWrites::markers(self::WRITER, ReceiverType::object('App\\Models\\Post'), 'save');
        $observers = new ModelObservers(
            [['source' => 'App\\Models\\Post', 'target' => 'App\\Observers\\PostObserver', 'type' => 'model-to-observer']],
            ['App\\Observers\\PostObserver' => ['parent' => null, 'declared' => ['created'], 'given' => ['saved' => 'App\\Observers\\LogsChanges::saved']]],
        );

        $this->assertSame(
            ['App\\Observers\\PostObserver::created', 'App\\Observers\\LogsChanges::saved'],
            array_column(ModelWrites::observerEdges($markers, $observers), 'target'),
        );
    }

    #[Test]
    public function a_write_runs_the_boot_hook_of_a_trait(): void
    {
        $ast = AppFiles::parseResolved("<?php\nnamespace App\\Models;\nclass Post { public static function bootHasSlug(): void {} }");
        $surface = new HydrationSurface();
        $surface->collect(array_values(new NodeFinder()->findInstanceOf($ast ?? [], ClassLike::class)));

        $markers = ModelWrites::markers(self::WRITER, ReceiverType::object('App\\Models\\Post'), 'save');

        $this->assertSame(['App\\Models\\Post::bootHasSlug'], array_column(ModelWrites::edges($markers, [], $surface), 'target'));
    }

    /** @return Iterator<string, array{string, list<string>}> */
    public static function eventsOfWrites(): Iterator
    {
        yield 'a save' => ['save', ['creating', 'created', 'updating', 'updated', 'saving', 'saved']];
        yield 'a delete' => ['delete', ['deleting', 'deleted', 'trashed', 'forceDeleting', 'forceDeleted']];
        yield 'a restore' => ['restore', ['updating', 'updated', 'saving', 'saved', 'restoring', 'restored']];
    }

    /** @param  list<string>  $events */
    #[Test]
    #[DataProvider('eventsOfWrites')]
    public function a_write_runs_every_observer_method_of_its_events(string $method, array $events): void
    {
        $every = ['creating', 'created', 'updating', 'updated', 'saving', 'saved', 'deleting', 'deleted', 'trashed', 'forceDeleting', 'forceDeleted', 'restoring', 'restored', 'retrieved', 'replicating'];
        $observers = new ModelObservers(
            [['source' => 'App\\Models\\Post', 'target' => 'App\\Observers\\PostObserver', 'type' => 'model-to-observer']],
            ['App\\Observers\\PostObserver' => ['parent' => null, 'declared' => $every]],
        );
        $markers = ModelWrites::markers(self::WRITER, ReceiverType::object('App\\Models\\Post'), $method);

        $this->assertEqualsCanonicalizing(
            array_map(static fn (string $event): string => "App\\Observers\\PostObserver::{$event}", $events),
            array_column(ModelWrites::observerEdges($markers, $observers), 'target'),
        );
    }

    #[Test]
    public function a_handler_that_saves_its_own_model_again_draws_no_loop(): void
    {
        $handler = 'App\\Observers\\PostObserver::saved';
        $markers = ModelWrites::markers($handler, ReceiverType::object('App\\Models\\Post'), 'save');
        $observers = new ModelObservers([['source' => 'App\\Models\\Post', 'target' => 'App\\Observers\\PostObserver', 'type' => 'model-to-observer']], self::INHERITANCE);

        $this->assertSame(['App\\Observers\\PostObserver::created'], array_column(ModelWrites::observerEdges($markers, $observers), 'target'));
    }
}
