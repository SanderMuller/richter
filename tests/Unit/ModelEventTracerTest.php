<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\TestCase;
use SanderMuller\Richter\Tracers\ModelEventTracer;

/**
 * The models and the called classes are the fixture project's, because the tracer loads them to
 * tell a model from another class and to find the class-like that declares each called method.
 */
final class ModelEventTracerTest extends TestCase
{
    /**
     * @param  array<string, array{parent: string|null, declared: list<string>}>  $inheritance
     * @return list<array{source: string, target: string, type: string}>
     */
    private function edges(string $boot, array $inheritance = []): array
    {
        return new ModelEventTracer()->edgesForSource(<<<PHP
            <?php
            namespace App\\Providers;

            use App\\Events\\PostPublished;
            use App\\Jobs\\Exports\\CsvExportJob;
            use App\\Jobs\\QueuedExport;
            use App\\Models\\Comment;
            use App\\Models\\Post;
            use App\\Models\\Review;
            use Illuminate\\Database\\Eloquent\\Model;
            use Illuminate\\Support\\Facades\\DB;

            final class ModelEventProvider
            {
                public function boot(): void
                {
                    {$boot}
                }
            }
            PHP, $inheritance);
    }

    /** @return array{source: string, target: string, type: string} */
    private function edge(string $model, string $target): array
    {
        return ['source' => $model, 'target' => $target, 'type' => 'model-event'];
    }

    #[Test]
    public function a_closure_registered_on_a_model_links_the_model_to_each_member_it_calls(): void
    {
        // The nested `afterCommit` closure runs the same handler later, so its call counts too. The
        // facade call itself is a framework method and draws nothing. `$this` in an anonymous class is
        // not the handler's, so the calls in that class are left out.
        $edges = $this->edges(<<<'PHP'
            Comment::saved(function (Comment $comment): void {
                CsvExportJob::forRows([]);
                DB::afterCommit(fn () => new CsvExportJob()->handle());
                new class { public function run(): void { Review::auditChannel(); } };
            });
            PHP);

        $this->assertSame([
            $this->edge('App\Models\Comment', 'App\Jobs\Exports\CsvExportJob::forRows'),
            $this->edge('App\Models\Comment', 'App\Jobs\Exports\CsvExportJob::handle'),
        ], $edges);
    }

    #[Test]
    public function a_first_class_callable_handler_links_the_method_it_names_on_its_declarer(): void
    {
        // `auditChannel()` comes from a trait, so the edge names the trait member whose body runs.
        $edges = $this->edges(<<<'PHP'
            Post::deleted(CsvExportJob::forRows(...));
            Post::created(Review::auditChannel(...));
            PHP);

        $this->assertSame([
            $this->edge('App\Models\Post', 'App\Jobs\Exports\CsvExportJob::forRows'),
            $this->edge('App\Models\Post', 'App\Models\Concerns\WithAudits::auditChannel'),
        ], $edges);
    }

    #[Test]
    public function a_soft_delete_handler_is_registered_by_its_own_name(): void
    {
        // `trashed()` asks whether one model is deleted. `softDeleted()` registers on the `trashed` event.
        $edges = $this->edges(<<<'PHP'
            Post::softDeleted(CsvExportJob::forRows(...));
            Review::trashed(CsvExportJob::forRows(...));
            PHP);

        $this->assertSame([$this->edge('App\Models\Post', 'App\Jobs\Exports\CsvExportJob::forRows')], $edges);
    }

    #[Test]
    public function a_call_on_the_model_the_handler_receives_links_the_model_to_its_own_method(): void
    {
        $edges = $this->edges(<<<'PHP'
            Review::saved(fn ($saved) => $saved->auditChannel());
            Post::saved(function (Post $post) use ($review): void { DB::afterCommit(fn () => $post->comments()); $review->auditChannel(); });
            foreach ([] as $model) { $model::saved(fn (Review $saved) => $saved?->auditChannel()); }
            PHP);

        $this->assertSame([
            $this->edge('App\Models\Review', 'App\Models\Concerns\WithAudits::auditChannel'),
            $this->edge('App\Models\Post', 'App\Models\Post::comments'),
        ], $edges);
    }

    #[Test]
    public function a_variable_receiver_takes_the_model_from_the_closure_parameter(): void
    {
        $edges = $this->edges(<<<'PHP'
            foreach ([Comment::class] as $model) {
                $model::saved(function (Comment $comment): void { CsvExportJob::forRows([]); });
            }
            PHP);

        $this->assertSame([$this->edge('App\Models\Comment', 'App\Jobs\Exports\CsvExportJob::forRows')], $edges);
    }

    #[Test]
    public function a_variable_receiver_links_the_subclasses_of_the_parameter_type_and_a_named_one_does_not(): void
    {
        // A loop over model classes can register the handler on any subclass of the parameter type.
        // A named receiver registers on that class alone.
        $inheritance = [
            'App\Models\Comment' => ['parent' => null, 'declared' => []],
            'App\Models\PinnedComment' => ['parent' => 'App\Models\Comment', 'declared' => []],
            'App\Models\ArchivedPinnedComment' => ['parent' => 'App\Models\PinnedComment', 'declared' => []],
            'App\Models\Post' => ['parent' => null, 'declared' => []],
        ];

        $viaVariable = $this->edges('foreach ([] as $model) { $model::saved(function (Comment $comment): void { CsvExportJob::forRows([]); }); }', $inheritance);
        $viaName = $this->edges('Comment::saved(fn () => CsvExportJob::forRows([]));', $inheritance);

        $this->assertSame([
            $this->edge('App\Models\Comment', 'App\Jobs\Exports\CsvExportJob::forRows'),
            $this->edge('App\Models\ArchivedPinnedComment', 'App\Jobs\Exports\CsvExportJob::forRows'),
            $this->edge('App\Models\PinnedComment', 'App\Jobs\Exports\CsvExportJob::forRows'),
        ], $viaVariable);
        $this->assertSame([$this->edge('App\Models\Comment', 'App\Jobs\Exports\CsvExportJob::forRows')], $viaName);
    }

    #[Test]
    public function a_handler_with_no_model_type_counts_for_each_model_the_registering_class_names(): void
    {
        $edges = $this->edges(<<<'PHP'
            foreach ([Comment::class, Review::class, CsvExportJob::class] as $model) {
                $model::saved(fn (Model $saved) => CsvExportJob::forRows([]));
                $model::deleted(fn ($deleted) => $deleted->auditChannel());
            }
            PHP);

        $this->assertSame([
            $this->edge('App\Models\Comment', 'App\Jobs\Exports\CsvExportJob::forRows'),
            $this->edge('App\Models\Review', 'App\Jobs\Exports\CsvExportJob::forRows'),
            $this->edge('App\Models\Review', 'App\Models\Concerns\WithAudits::auditChannel'),
        ], $edges);
    }

    #[Test]
    public function a_union_parameter_counts_for_each_model_in_it(): void
    {
        $edges = $this->edges('foreach ([] as $model) { $model::saved(fn (Comment|Review|null $saved) => CsvExportJob::forRows([])); }');

        $this->assertSame([
            $this->edge('App\Models\Comment', 'App\Jobs\Exports\CsvExportJob::forRows'),
            $this->edge('App\Models\Review', 'App\Jobs\Exports\CsvExportJob::forRows'),
        ], $edges);
    }

    #[Test]
    public function a_job_or_an_event_that_the_handler_dispatches_is_linked(): void
    {
        $edges = $this->edges(<<<'PHP'
            Post::saved(fn (Post $post) => CsvExportJob::dispatch($post)->onQueue('low'));
            Post::saved(fn (Post $post) => dispatch(new QueuedExport()));
            Post::saved(fn (Post $post) => PostPublished::dispatch($post));
            Review::saved(fn (Review $review) => event(new PostPublished($review)));
            PHP);

        $this->assertSame([
            $this->edge('App\Models\Post', 'App\Jobs\Exports\CsvExportJob::handle'),
            $this->edge('App\Models\Post', 'App\Jobs\QueuedExport::handle'),
            $this->edge('App\Models\Post', 'App\Events\PostPublished'),
            $this->edge('App\Models\Review', 'App\Events\PostPublished'),
        ], $edges);
    }

    #[Test]
    public function a_model_with_a_factory_links_its_factory_node_too(): void
    {
        // A test that builds a comment through the post factory does not import `Comment`. `Review` has
        // no factory node, so it gets no link.
        $modelEvents = [
            $this->edge('App\Models\Comment', 'App\Jobs\Exports\CsvExportJob::forRows'),
            $this->edge('App\Models\Review', 'App\Jobs\Exports\CsvExportJob::forRows'),
        ];
        $factories = [['source' => 'App\Models\Post::factory', 'target' => 'App\Models\Comment::factory', 'type' => 'factory']];

        $this->assertSame(
            [['source' => 'App\Models\Comment::factory', 'target' => 'App\Jobs\Exports\CsvExportJob::forRows', 'type' => 'factory']],
            ModelEventTracer::factoryEdges($modelEvents, $factories),
        );
    }

    #[Test]
    public function an_app_static_method_on_the_model_counts_as_a_registrar(): void
    {
        // An app helper such as `savedOrDeleted()` registers on more than one event, and its name
        // says nothing the tracer can check. Any static method the app declares on the model is read
        // as one, which can select more tests, never fewer.
        $edges = $this->edges('Review::auditChannel(fn () => CsvExportJob::forRows([]));');

        $this->assertSame([$this->edge('App\Models\Review', 'App\Jobs\Exports\CsvExportJob::forRows')], $edges);
    }

    #[Test]
    public function a_query_callback_a_framework_method_or_a_class_that_is_no_model_registers_nothing(): void
    {
        $edges = $this->edges(<<<'PHP'
            Comment::where(fn ($query) => CsvExportJob::forRows([]));
            Comment::withoutEvents(fn () => CsvExportJob::forRows([]));
            CsvExportJob::created(fn () => CsvExportJob::forRows([]));
            Comment::saved(fn () => DB::flushQueryLog());
            PHP);

        $this->assertSame([], $edges);
    }

    #[Test]
    public function a_model_that_registers_on_itself_is_left_to_its_boot_hook(): void
    {
        $edges = $this->edges('static::saved(fn () => CsvExportJob::forRows([]));');

        $this->assertSame([], $edges);
    }

    #[Test]
    public function each_event_of_eloquent_registers_a_handler(): void
    {
        foreach (['retrieved', 'creating', 'created', 'updating', 'updated', 'saving', 'saved', 'deleting', 'deleted', 'softDeleted', 'forceDeleting', 'forceDeleted', 'restoring', 'restored', 'replicating'] as $event) {
            $this->assertCount(1, $this->edges("Post::{$event}(CsvExportJob::forRows(...));"), $event);
        }
    }

    #[Test]
    public function the_gate_skips_a_file_with_no_closure_and_no_callable(): void
    {
        $this->assertFalse(ModelEventTracer::mayMatch("<?php\nclass A { public function run(): void { B::go(); } }"));
        $this->assertTrue(ModelEventTracer::mayMatch("<?php\nclass A { public function run(): void { B::saved(fn () => 1); } }"));
        $this->assertTrue(ModelEventTracer::mayMatch("<?php\nclass A { public function run(): void { B::saved(static function () {}); } }"));
        $this->assertTrue(ModelEventTracer::mayMatch("<?php\nclass A { public function run(): void { B::saved(C::go(...)); } }"));
    }
}
