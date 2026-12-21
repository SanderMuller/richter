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
use SanderMuller\Richter\Tests\TestCase;

final class HydrationSurfaceTest extends TestCase
{
    private const string CAST = <<<'PHP'
        <?php
        namespace App\Casts;
        class Markdown {}
        PHP;

    private const string ENUM = <<<'PHP'
        <?php
        namespace App\Enums;
        enum Status: string { case Open = 'open'; }
        PHP;

    private const string COLLECTION = <<<'PHP'
        <?php
        namespace App\Collections;
        class CommentCollection extends \Illuminate\Database\Eloquent\Collection {}
        PHP;

    private const string BUILDER = <<<'PHP'
        <?php
        namespace App\Builders;
        class CommentBuilder extends \Illuminate\Database\Eloquent\Builder {}
        PHP;

    #[Test]
    public function a_casts_method_links_each_app_cast_class_it_names(): void
    {
        $edges = $this->edges([self::CAST, self::ENUM, <<<'PHP'
            <?php
            namespace App\Models;
            use App\Casts\Markdown;
            class Comment
            {
                protected function casts(): array
                {
                    return [
                        'body' => Markdown::class,
                        'summary' => Markdown::class . ':short',
                        'status' => \App\Enums\Status::class,
                        'meta' => 'array',
                        'missing' => \App\Casts\Unknown::class,
                    ];
                }
            }
            PHP]);

        $this->assertSame(['App\\Models\\Comment::casts casts App\\Casts\\Markdown'], $edges);
    }

    #[Test]
    public function a_casts_property_links_from_the_class(): void
    {
        $edges = $this->edges([self::CAST, <<<'PHP'
            <?php
            namespace App\Models;
            class Comment
            {
                protected $casts = ['body' => \App\Casts\Markdown::class];
            }
            PHP]);

        $this->assertSame(['App\\Models\\Comment casts App\\Casts\\Markdown'], $edges);
    }

    #[Test]
    public function a_relation_links_to_the_code_that_runs_when_it_loads_the_model(): void
    {
        $edges = $this->edges([self::CAST, <<<'PHP'
            <?php
            namespace App\Models;
            use Illuminate\Database\Eloquent\Casts\Attribute;
            trait HasStatus
            {
                public static function bootHasStatus(): void {}
                public function label(): string { return ''; }
            }
            abstract class Entry
            {
                protected static function booted(): void {}
            }
            class Comment extends Entry
            {
                use HasStatus;
                protected $casts = ['body' => \App\Casts\Markdown::class];
                protected function casts(): array { return []; }
                public function getTitleAttribute(): string { return ''; }
                protected function excerpt(): Attribute { return Attribute::get(fn () => ''); }
                public function publish(): void {}
            }
            PHP], [['source' => 'App\\Models\\Post::comments', 'target' => 'App\\Models\\Comment', 'type' => 'relation-to-model']]);

        $this->assertSame([
            'App\\Models\\Comment casts App\\Casts\\Markdown',
            'App\\Models\\Post::comments hydrates App\\Casts\\Markdown',
            'App\\Models\\Post::comments hydrates App\\Models\\Comment::casts',
            'App\\Models\\Post::comments hydrates App\\Models\\Comment::excerpt',
            'App\\Models\\Post::comments hydrates App\\Models\\Comment::getTitleAttribute',
            'App\\Models\\Post::comments hydrates App\\Models\\Entry::booted',
            'App\\Models\\Post::comments hydrates App\\Models\\HasStatus::bootHasStatus',
        ], $edges);
    }

    #[Test]
    public function a_relation_to_a_model_the_index_never_saw_links_nothing(): void
    {
        $this->assertSame([], $this->edges([], [['source' => 'App\\Models\\Post::comments', 'target' => 'App\\Models\\Comment', 'type' => 'relation-to-model']]));
    }

    #[Test]
    public function a_relation_links_to_the_retrieved_handler_of_the_observers_of_the_model_it_loads(): void
    {
        // Loading fires `retrieved` only. A save through the relation is linked from the method that saves.
        $inheritance = [
            'App\\Models\\Comment' => ['parent' => 'App\\Models\\Entry', 'declared' => []],
            'App\\Observers\\CommentObserver' => ['parent' => 'App\\Observers\\EntryObserver', 'declared' => ['saved']],
            'App\\Observers\\EntryObserver' => ['parent' => null, 'declared' => ['retrieved', 'deleted']],
        ];
        $edges = [
            ['source' => 'App\\Models\\Entry', 'target' => 'App\\Observers\\CommentObserver', 'type' => 'model-to-observer'],
            ['source' => 'App\\Models\\Post::comments', 'target' => 'App\\Models\\Comment', 'type' => 'relation-to-model'],
            ['source' => 'App\\Models\\Comment::post', 'target' => 'App\\Models\\Post', 'type' => 'relation-to-model'],
        ];

        $this->assertSame([
            ['source' => 'App\\Models\\Post::comments', 'target' => 'App\\Observers\\EntryObserver::retrieved', 'type' => 'hydrates'],
        ], HydrationSurface::observerEdges(new ModelObservers($edges, $inheritance), $edges));
    }

    #[Test]
    public function framework_hooks_and_a_nullable_attribute_accessor_are_hydration_members(): void
    {
        $edges = $this->edges([<<<'PHP'
            <?php
            namespace App\Models;
            use Illuminate\Database\Eloquent\Attributes\Initialize;
            use Illuminate\Database\Eloquent\Casts\Attribute;
            class Comment
            {
                #[Initialize]
                public function configure(): void {}
                public function __construct(array $attributes = []) {}
                public function newCollection(array $models = []) {}
                public function newQueryForRestoration($ids) {}
                public function getMorphClass() {}
                public function toArray() {}
                protected function excerpt(): ?Attribute { return null; }
                public function publish(): void {}
            }
            PHP], [['source' => 'App\\Models\\Post::comments', 'target' => 'App\\Models\\Comment', 'type' => 'relation-to-model']]);

        $this->assertSame([
            'App\\Models\\Post::comments hydrates App\\Models\\Comment::__construct',
            'App\\Models\\Post::comments hydrates App\\Models\\Comment::configure',
            'App\\Models\\Post::comments hydrates App\\Models\\Comment::excerpt',
            'App\\Models\\Post::comments hydrates App\\Models\\Comment::getMorphClass',
            'App\\Models\\Post::comments hydrates App\\Models\\Comment::newCollection',
            'App\\Models\\Post::comments hydrates App\\Models\\Comment::newQueryForRestoration',
            'App\\Models\\Post::comments hydrates App\\Models\\Comment::toArray',
        ], $edges);
    }

    #[Test]
    public function a_casts_property_in_a_grouped_declaration_is_read_by_name(): void
    {
        $edges = $this->edges([self::CAST, <<<'PHP'
            <?php
            namespace App\Models;
            class Comment
            {
                protected $hidden = [], $casts = ['body' => \App\Casts\Markdown::class];
            }
            PHP]);

        $this->assertSame(['App\\Models\\Comment casts App\\Casts\\Markdown'], $edges);
    }

    /** @return Iterator<string, array{0: string, 1?: list<string>}> */
    public static function namedCollectionsAndBuilders(): Iterator
    {
        yield 'attributes' => [<<<'PHP'
            #[\Illuminate\Database\Eloquent\Attributes\CollectedBy(\App\Collections\CommentCollection::class)]
            #[UseEloquentBuilder(CommentBuilder::class)]
            class Comment
            {
            }
            PHP];
        yield 'strings' => [<<<'PHP'
            #[\Illuminate\Database\Eloquent\Attributes\CollectedBy('App\Collections\CommentCollection')]
            #[UseEloquentBuilder('\App\Builders\CommentBuilder')]
            class Comment
            {
            }
            PHP];
        yield 'static properties' => [<<<'PHP'
            class Comment
            {
                protected static string $collectionClass = \App\Collections\CommentCollection::class;
                protected static string $builder = CommentBuilder::class;
            }
            PHP];
        yield 'methods that build them' => [<<<'PHP'
            class Comment
            {
                public function newCollection(array $models = []): \App\Collections\CommentCollection {}
                public function newEloquentBuilder($query): CommentBuilder {}
            }
            PHP, ['App\\Models\\Post::comments hydrates App\\Models\\Comment::newCollection', 'App\\Models\\Post::comments hydrates App\\Models\\Comment::newEloquentBuilder']];
    }

    /** @param  list<string>  $hooks  the `hydrates` edges to the model's own methods */
    #[Test]
    #[DataProvider('namedCollectionsAndBuilders')]
    public function a_model_links_the_collection_and_builder_it_names_and_a_relation_loads_them(string $model, array $hooks = []): void
    {
        $edges = $this->edges([self::COLLECTION, self::BUILDER, "<?php\nnamespace App\\Models;\nuse App\\Builders\\CommentBuilder;\nuse Illuminate\\Database\\Eloquent\\Attributes\\UseEloquentBuilder;\n{$model}\n"], [['source' => 'App\\Models\\Post::comments', 'target' => 'App\\Models\\Comment', 'type' => 'relation-to-model']]);

        $this->assertSame([
            'App\\Models\\Comment eloquent-class App\\Builders\\CommentBuilder',
            'App\\Models\\Comment eloquent-class App\\Collections\\CommentCollection',
            'App\\Models\\Post::comments hydrates App\\Builders\\CommentBuilder',
            'App\\Models\\Post::comments hydrates App\\Collections\\CommentCollection',
            ...$hooks,
        ], $edges);
    }

    #[Test]
    public function a_model_takes_the_collection_and_builder_its_ancestors_name_apart_from_its_load_surface(): void
    {
        $surface = $this->surface([self::COLLECTION, self::BUILDER, <<<'PHP'
            <?php
            namespace App\Models;
            abstract class BaseModel
            {
                protected static string $builder = \App\Builders\CommentBuilder::class;
            }
            #[\Illuminate\Database\Eloquent\Attributes\CollectedBy(\App\Collections\CommentCollection::class)]
            class Comment extends BaseModel
            {
                protected static function booted(): void {}
            }
            PHP]);

        $this->assertSame(['App\\Models\\Comment::booted'], $surface->surfaceOf('App\\Models\\Comment'));
        $this->assertSame(['App\\Collections\\CommentCollection', 'App\\Builders\\CommentBuilder'], $surface->eloquentClassesOf('App\\Models\\Comment'));
    }

    #[Test]
    public function a_method_that_builds_the_model_links_its_load_surface_and_the_constructors_of_its_builder_and_collection(): void
    {
        $surface = $this->surface([self::COLLECTION, self::BUILDER, <<<'PHP'
            <?php
            namespace App\Models;
            #[\Illuminate\Database\Eloquent\Attributes\CollectedBy(\App\Collections\CommentCollection::class)]
            class Comment
            {
                protected static string $builder = \App\Builders\CommentBuilder::class;

                protected static function booted(): void {}

                protected function casts(): array { return []; }
            }
            PHP]);

        $lines = array_map(static fn (array $edge): string => "{$edge['source']} {$edge['type']} {$edge['target']}", $surface->loadedBy('App\\Models\\Comment::booted', 'App\\Models\\Comment'));

        $this->assertSame([
            'App\\Models\\Comment::booted hydrates App\\Models\\Comment::casts',
            'App\\Models\\Comment::booted hydrates App\\Builders\\CommentBuilder::__construct',
            'App\\Models\\Comment::booted hydrates App\\Collections\\CommentCollection::__construct',
        ], $lines);
    }

    #[Test]
    public function a_framework_collection_a_class_no_file_declares_or_an_instance_property_links_nothing(): void
    {
        $edges = $this->edges([self::BUILDER, <<<'PHP'
            <?php
            namespace App\Models;
            #[\Illuminate\Database\Eloquent\Attributes\CollectedBy(\Illuminate\Database\Eloquent\Collection::class)]
            class Comment
            {
                protected static string $builder = \App\Builders\MissingBuilder::class;
            }
            final class CommentReport
            {
                protected string $builder = \App\Builders\CommentBuilder::class;
            }
            PHP]);

        $this->assertSame([], $edges);
    }

    /**
     * @param  list<string>  $sources
     * @param  list<array{source: string, target: string, type: string}>  $relationEdges
     * @return list<string>
     */
    private function edges(array $sources, array $relationEdges = []): array
    {
        $lines = array_map(static fn (array $edge): string => "{$edge['source']} {$edge['type']} {$edge['target']}", $this->surface($sources)->edges($relationEdges));
        sort($lines);

        return $lines;
    }

    /** @param  list<string>  $sources */
    private function surface(array $sources): HydrationSurface
    {
        $surface = new HydrationSurface();

        foreach ($sources as $source) {
            $ast = AppFiles::parseResolved($source);
            $this->assertNotNull($ast);
            $surface->collect(array_values(new NodeFinder()->findInstanceOf($ast, ClassLike::class)));
        }

        return $surface;
    }
}
