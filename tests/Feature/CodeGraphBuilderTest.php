<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use App\Contracts\PostPublisher;
use App\Contracts\PostTranscoder;
use App\Contracts\ThumbnailRenderer;
use App\Events\PostPublished;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\Post\ReviewController;
use App\Http\Middleware\Authenticate;
use App\Http\Resources\Api\v2\Post\ReviewPlayerResource;
use App\Http\Resources\Api\v2\Post\ReviewResource;
use App\Jobs\ProcessPostJob;
use App\Listeners\SendPostNotification;
use App\Models\Concerns\WithAudits;
use App\Models\Post;
use App\Models\Review;
use App\Policies\PostPolicy;
use App\Services\FfmpegTranscoder;
use App\Services\GdThumbnailRenderer;
use App\Services\YoutubePublisher;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Analysis\ImpactAnalyzer;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Graph\CodeGraphBuilder;
use SanderMuller\Richter\Tests\TestCase;
use SanderMuller\Richter\Tracers\EntryPointTracer;

/**
 * End-to-end: builds the real graph (Laravel Brain analysis + every tracer) from the fixture
 * project in tests/Fixtures/project and asserts the edges each layer contributes.
 */
final class CodeGraphBuilderTest extends TestCase
{
    /** Built once per process — the build runs Brain plus every tracer over the fixture tree. */
    private static ?CodeGraph $graph = null;

    private function graph(): CodeGraph
    {
        return self::$graph ??= new CodeGraphBuilder()->build(self::fixtureProjectPath());
    }

    #[Test]
    public function a_filament_resource_traces_as_an_upstream_entry_surface_of_its_model(): void
    {
        // The fixture PostResource (app/Filament, a traced entry-point root) touches Post — a
        // change to the model must surface the resource as a caller, and the analyzer must report
        // it as a user-facing entry point even though no route:: node exists for it.
        $callers = new ImpactAnalyzer($this->graph())->impact(Post::class)['callers'];
        $callerNodes = array_column($callers, 'node');

        $this->assertContains('App\Filament\Resources\PostResource::table', $callerNodes);
    }

    #[Test]
    public function a_change_to_a_command_handle_reaches_its_command_node(): void
    {
        // Brain folds handle() into the command node: the node carries handle()'s callees, and no
        // edge leads from the class back to it. A change to the body itself must still reach it.
        $callers = new ImpactAnalyzer($this->graph())->impact('App\\Console\\Commands\\CodeDetectChangesCommand::handle')['callers'];

        $this->assertContains('command::code:detect-changes {--base=origin/develop : Git ref to diff against}', array_column($callers, 'node'));
    }

    #[Test]
    public function a_route_node_carries_its_defining_file_from_brain(): void
    {
        $location = $this->graph()->locationOf('route::GET::/posts/{post}/edit');

        $this->assertNotNull($location);
        $this->assertStringEndsWith('routes/web.php', $location['file']);
    }

    #[Test]
    public function a_class_only_reached_by_tracer_edges_gets_its_file_from_the_fqcn_fallback(): void
    {
        $location = $this->graph()->locationOf(Post::class);

        $this->assertNotNull($location);
        $this->assertSame('app/Models/Post.php', $location['file']);
    }

    #[Test]
    public function a_pennant_gated_route_carries_its_flags_through_the_full_build(): void
    {
        // End-to-end guard on the ordering constraint: gates are read from the raw
        // `middleware::features:…` edge BEFORE the alias rewrite strips the parameters — if that
        // order ever flips, this is the test that goes red.
        $this->assertSame(['interactive-post'], $this->graph()->gatesOf('route::GET::/posts/{post}/interactive'));
    }

    #[Test]
    public function a_route_node_carries_brains_security_surface(): void
    {
        // The fixture's edit route is guarded by the aliased `auth` middleware — whatever exposure
        // Brain assigns, the surface must be present and shaped.
        $security = $this->graph()->securityOf('route::GET::/posts/{post}/edit');

        $this->assertNotNull($security);
        $this->assertContains($security['exposure'], ['public', 'guest', 'authed', 'admin']);
    }

    #[Test]
    public function a_route_links_to_its_controller(): void
    {
        $this->assertSame([
            'route::GET::/posts/{post}/edit' => 'route-to-controller',
            'route::GET::/posts/{post}/reviews' => 'route-to-controller',
        ], $this->directCallersOf(ReviewController::class));
    }

    #[Test]
    public function a_real_routes_reach_yields_the_policy_it_authorizes(): void
    {
        // End-to-end id-join for the PUBLIC_WRITE auth cross-check: a real route's downstream reachable
        // set (Brain route node → short-controller-resolved action) intersected with the PolicyEdgeTracer
        // `authorizes` edge (`ReviewController::edit` → `PostPolicy`, from `->can(PostPolicy::UPDATE, …)`)
        // must surface the policy. Proves the analyzer's evidence works on real ids, not just hand-built graphs.
        $reached = array_column($this->graph()->dependenciesOf(['route::GET::/posts/{post}/edit']), 'node');

        $this->assertContains(PostPolicy::class, $this->graph()->outgoingTargetsOfType($reached, 'authorizes'));
    }

    #[Test]
    public function an_alias_registered_middleware_resolves_onto_its_fqcn(): void
    {
        // The route registers `->middleware('auth')`; the Kernel fixture aliases it. Without the
        // alias rewrite this edge would target the unjoinable `middleware::auth` node.
        $this->assertSame(['route::GET::/posts/{post}/edit' => 'route-to-middleware'], $this->directCallersOf(Authenticate::class));
    }

    #[Test]
    public function a_dispatched_job_links_back_to_its_dispatching_action(): void
    {
        $this->assertSame('action-to-job', $this->directCallersOf(ProcessPostJob::class . '::handle')[ReviewController::class . '::show'] ?? null);
    }

    #[Test]
    public function a_listen_registered_listener_links_to_its_event(): void
    {
        // Brain owns this link and, since v2.7.0, draws it from the event CLASS rather than from the
        // constructor. Asserted on reach, which is the contract.
        $callers = array_column(new ImpactAnalyzer($this->graph())->impact(SendPostNotification::class . '::handle')['callers'], 'node');

        $this->assertContains(PostPublished::class, $callers);
    }

    #[Test]
    public function a_controller_action_links_its_resource_relation_and_view(): void
    {
        $show = $this->directDependenciesOf(ReviewController::class . '::show');

        $this->assertSame('resource', $show[ReviewResource::class] ?? null);
        $this->assertSame('loads-relation', $show[Post::class . '::reviews'] ?? null);

        $edit = $this->directDependenciesOf(ReviewController::class . '::edit');

        $this->assertSame('authorizes', $edit[PostPolicy::class] ?? null);
        $this->assertSame('action-to-view', $edit['view::blade__posts.show'] ?? null);
    }

    #[Test]
    public function a_legacy_string_route_action_reaches_the_controller_that_exists(): void
    {
        // The fixture registers `'SocialAuthController@login'` under `->namespace('Auth')`, so the
        // action reaches the graph as `Auth\SocialAuthController` — FQCN-shaped, and therefore a node
        // of its own beside the real class unless the rewrite lands it. Both nodes existing is what
        // makes the untreated case invisible: the route reads connected while every code edge hangs
        // off the class the route never reaches.
        $graph = $this->graph();

        $this->assertFalse($graph->hasNode('Auth\SocialAuthController'));
        $this->assertContains(
            SocialAuthController::class,
            array_column($graph->dependenciesOf(['route::GET::/auth/login'], maxDepth: 1), 'node'),
        );
    }

    #[Test]
    public function a_nested_resource_links_to_the_resource_it_composes(): void
    {
        $this->assertSame('resource', $this->directDependenciesOf(ReviewResource::class . '::toArray')[ReviewPlayerResource::class] ?? null);
    }

    #[Test]
    public function a_blade_view_links_its_includes_and_the_policy_it_gates_on(): void
    {
        $view = $this->directDependenciesOf('view::blade__posts.show');

        $this->assertSame('view-to-view', $view['view::blade__posts.partials.header'] ?? null);
        $this->assertSame('authorizes', $view[PostPolicy::class] ?? null);
    }

    #[Test]
    public function a_container_binding_links_the_contract_to_its_concrete(): void
    {
        // AppServiceProvider::register() binds the contract via `$this->app->bind(...)`. The
        // provider opens with declare(strict_types=1) — the case Brain's analyzer silently skips.
        $this->assertSame('binding', $this->directDependenciesOf(PostTranscoder::class)[FfmpegTranscoder::class] ?? null);
    }

    #[Test]
    public function a_singletons_property_links_the_contract_to_its_concrete(): void
    {
        // Registered declaratively via AppServiceProvider's `$singletons` property, not register().
        $this->assertSame('binding', $this->directDependenciesOf(ThumbnailRenderer::class)[GdThumbnailRenderer::class] ?? null);
    }

    #[Test]
    public function the_tail_of_a_dotted_eager_load_path_links_its_own_relation(): void
    {
        // `Post::REVIEWS . '.' . Review::ANSWERS` names two relations. The first belongs to Post and
        // was always linked; the second belongs to whatever `reviews` returns, which needs the
        // relation index to know at all.
        $dependencies = $this->directDependenciesOf('App\\Services\\CommentSummariser::preload');

        $this->assertSame('loads-relation', $dependencies['App\\Models\\Post::reviews'] ?? null);
        $this->assertSame('loads-relation', $dependencies['App\\Models\\Review::answers'] ?? null);
    }

    #[Test]
    public function a_relation_walked_in_a_body_links_the_relation_it_walks(): void
    {
        // `$comment->post` in CommentSummariser: a typed parameter carries the receiver, and the
        // index says what `post` returns. Nothing linked this before — the graph knew the relation
        // only as a declaration on the model.
        $dependencies = $this->directDependenciesOf('App\\Services\\CommentSummariser::summarise');

        $this->assertSame('loads-relation', $dependencies['App\\Models\\Comment::post'] ?? null);
    }

    #[Test]
    public function changing_the_model_a_relation_returns_reaches_the_code_that_walks_it(): void
    {
        // The terminus of a traversal. `CommentSummariser::summarise` reads `$comment->post`, so a
        // change to Post has to reach it. Before the relation-to-model edge the walk stopped at the
        // Post class node: the traversal names the MEMBER `Comment::post`, and Brain's association
        // edge is class to class.
        $this->assertSame('relation-to-model', $this->directCallersOf('App\\Models\\Post')['App\\Models\\Comment::post'] ?? null);

        // And the whole way up: the member that reads the relation, not just the relation itself.
        $callers = $this->hopsByNode($this->graph()->callersOf(['App\\Models\\Post'], 4));

        $this->assertArrayHasKey('App\\Services\\CommentSummariser::summarise', $callers);
    }

    #[Test]
    public function a_static_root_and_a_local_carry_a_traversal(): void
    {
        // `$comment = Comment::first(); $comment->post` states its type in the call, not in a
        // parameter or a property.
        $dependencies = $this->directDependenciesOf('App\\Services\\CommentSummariser::latest');

        $this->assertSame('loads-relation', $dependencies['App\\Models\\Comment::post'] ?? null);
    }

    #[Test]
    public function a_call_on_a_model_a_relation_loaded_links_the_method_it_calls(): void
    {
        // `foreach ($post->comments as $comment) { $comment->archive(); }` names Comment nowhere.
        // `save()` is a framework method, so the merge step drops that one.
        $dependencies = $this->directDependenciesOf('App\\Services\\CommentSummariser::archiveAll');

        $this->assertSame('instance-call', $dependencies['App\\Models\\Comment::archive'] ?? null);
        $this->assertArrayNotHasKey('App\\Models\\Comment::save', $dependencies);
    }

    #[Test]
    public function a_scope_on_a_relation_builder_links_the_scope_method(): void
    {
        $dependencies = $this->directDependenciesOf('App\\Services\\CommentSummariser::recentCount');

        $this->assertSame('instance-call', $dependencies['App\\Models\\Comment::scopeRecent'] ?? null);
    }

    #[Test]
    public function a_cast_class_links_to_the_casts_that_name_it_and_to_the_relations_that_load_them(): void
    {
        $this->assertSame('casts', $this->directCallersOf('App\\Casts\\Markdown')['App\\Models\\Comment::casts'] ?? null);
        $this->assertSame('hydrates', $this->directCallersOf('App\\Models\\Comment::casts')['App\\Models\\Post::comments'] ?? null);
    }

    #[Test]
    public function a_method_that_writes_a_model_links_to_the_observer_methods_the_write_runs(): void
    {
        $this->assertSame('model-write', $this->directCallersOf('App\\Observers\\CommentObserver::forceDeleting')['App\\Models\\Comment::archive'] ?? null);
        $this->assertArrayNotHasKey('App\\Models\\Comment::archive', $this->directCallersOf('App\\Observers\\CommentObserver::saving'));
        // Loading the relation saves nothing, and the marker that says `archive()` writes `Comment` is
        // taken out of the graph.
        $this->assertArrayNotHasKey('App\\Models\\Post::comments', $this->directCallersOf('App\\Observers\\CommentObserver'));
        $this->assertArrayNotHasKey('App\\Models\\Comment::archive', $this->directCallersOf('App\\Models\\Comment'));
    }

    #[Test]
    public function a_model_factory_links_to_the_app_code_its_definition_runs(): void
    {
        $this->assertSame('factory', $this->directCallersOf('App\\Jobs\\Exports\\CsvExportJob::forRows')['App\\Models\\Post::factory'] ?? null);
        $this->assertSame('factory', $this->directCallersOf('App\\Models\\Post::factory')['App\\Models\\Comment::factory'] ?? null);
        $this->assertSame('factory', $this->directCallersOf('App\\Models\\Post::booted')['App\\Models\\Post::factory'] ?? null);
        $this->assertSame('factory', $this->directCallersOf('App\\Observers\\CommentObserver::saving')['App\\Models\\Comment::factory'] ?? null);
        // Named on the trait that declares it, so no receiver node joins the report's reach.
        $this->assertSame('factory', $this->directCallersOf('App\\Models\\Concerns\\WithAudits::auditChannel')['App\\Models\\Post::factory'] ?? null);
        // No climb to the model: that would carry a factory's reach on to every caller of `Post`.
        $this->assertArrayNotHasKey('App\\Models\\Post', $this->directCallersOf('App\\Models\\Post::factory'));
    }

    #[Test]
    public function a_factory_state_a_test_must_ask_for_links_nothing(): void
    {
        $this->assertArrayNotHasKey('App\\Models\\Comment::factory', $this->directCallersOf('App\\Services\\CommentSummariser::__construct'));
    }

    #[Test]
    public function a_factory_reaches_only_the_observer_events_a_create_fires(): void
    {
        $this->assertArrayNotHasKey('App\\Models\\Comment::factory', $this->directCallersOf('App\\Observers\\CommentObserver::forceDeleting'));
        $this->assertArrayNotHasKey('App\\Models\\Comment::factory', $this->directCallersOf('App\\Observers\\CommentObserver'));
        // An accessor runs when a test reads the model, not when a factory builds it.
        $this->assertArrayNotHasKey('App\\Models\\Post::factory', $this->directCallersOf('App\\Models\\Post::getExcerptAttribute'));
    }

    #[Test]
    public function a_view_links_the_livewire_components_it_embeds(): void
    {
        $this->assertSame('livewire-embed', $this->directDependenciesOf('view::blade__posts.show')['App\\Livewire\\StatusPanel'] ?? null);

        // A runtime pick links the components that the called method names, and no other class.
        $picked = $this->directDependenciesOf('view::blade__settings.index');
        $this->assertSame('livewire-embed', $picked['App\\Livewire\\StatusPanel'] ?? null);
        $this->assertSame('livewire-embed', $picked['App\\Livewire\\NotificationSettings'] ?? null);
        $this->assertArrayNotHasKey(Post::class, $picked);
    }

    #[Test]
    public function the_graph_carries_the_methods_that_return_a_named_route_url(): void
    {
        $this->assertSame(['posts.edit'], $this->graph()->routeUrlHelpers()['editUrl'] ?? null);
    }

    #[Test]
    public function a_change_to_an_embedded_component_reaches_the_route_that_renders_the_page(): void
    {
        $callers = array_column(new ImpactAnalyzer($this->graph())->impact('App\\Livewire\\StatusPanel::refresh')['callers'], 'node');

        $this->assertContains('route::GET::/posts/{post}/reviews', $callers);
    }

    #[Test]
    public function a_method_package_code_calls_links_from_the_constructor_of_its_class(): void
    {
        $this->assertSame('hook', $this->directCallersOf('App\\Casts\\Markdown::get')['App\\Casts\\Markdown::__construct'] ?? null);
        $this->assertSame('hook', $this->directCallersOf('App\\Models\\Scopes\\PublishedScope::apply')['App\\Models\\Scopes\\PublishedScope::__construct'] ?? null);
        $this->assertSame('constructs', $this->directCallersOf('App\\Models\\Scopes\\PublishedScope::__construct')['App\\Models\\Post::booted'] ?? null);
        $this->assertArrayNotHasKey('App\\Models\\Comment::__construct', $this->directCallersOf('App\\Models\\Comment::archive'));
    }

    #[Test]
    public function a_walked_relation_survives_the_second_hop_walk_being_off(): void
    {
        // The traversal is drawn by the consolidated per-file pass, not by the second-hop walk, so
        // trading that walk away for build time must not cost these edges.
        config()->set('richter.second_hop', false);

        $graph = new CodeGraphBuilder()->build(self::fixtureProjectPath());
        $hops = $this->hopsByNode($graph->dependenciesOf(['App\\Services\\CommentSummariser::summarise'], 1));

        $this->assertSame('loads-relation', $hops['App\\Models\\Comment::post'] ?? null);
    }

    #[Test]
    public function a_call_on_a_using_class_links_to_the_trait_method_that_runs(): void
    {
        $this->assertSame('inherits', $this->directCallersOf('App\\Models\\Concerns\\WithAudits::auditName')['App\\Models\\Review::auditName'] ?? null);
    }

    #[Test]
    public function a_trait_links_back_to_its_using_class(): void
    {
        $this->assertSame([Review::class => 'uses-trait'], $this->directCallersOf(WithAudits::class));
    }

    #[Test]
    public function an_app_interface_links_back_to_its_implementors(): void
    {
        // The edge runs implementor → interface, so a caller walk from the interface
        // surfaces the classes that implement it.
        $this->assertSame('implements', $this->directCallersOf(PostPublisher::class)[YoutubePublisher::class] ?? null);
    }

    #[Test]
    public function impact_of_a_model_walks_up_to_the_route_that_reaches_it(): void
    {
        $result = new ImpactAnalyzer($this->graph())->impact(Post::class);

        $callers = array_column($result['callers'], 'node');

        $this->assertContains(ReviewController::class . '::show', $callers);
        $this->assertContains('route::GET::/posts/{post}/reviews', $callers);
    }

    #[Test]
    public function the_entry_point_tracer_traces_without_retained_asts(): void
    {
        // trace() without the builder's retained-AST map — methodsOf() must fall back to its own
        // parse, not silently lose edges. Pins the job-method edge, which is only reachable when
        // methodsOf() lists handle().
        $edges = new EntryPointTracer()->trace(self::fixtureProjectPath());

        $this->assertContains(
            ['source' => ProcessPostJob::class . '::handle', 'target' => Post::class . '::reviews', 'type' => 'model'],
            $edges,
        );
    }

    #[Test]
    public function a_build_restores_the_host_apps_brain_config(): void
    {
        config()->set('laravel-brain.route_paths', ['host/sentinel/*.php']);

        new CodeGraphBuilder()->build(self::fixtureProjectPath());

        $this->assertSame(['host/sentinel/*.php'], config('laravel-brain.route_paths'));
    }

    #[Test]
    public function the_build_reports_its_phase_timings_through_the_progress_callback(): void
    {
        // Brain's own progress events flow through the same callback — filtering on the
        // richter:phase event name is what isolates the six phase-timing events from those.
        $events = [];

        new CodeGraphBuilder()->build(
            self::fixtureProjectPath(),
            static function (string $event, array $data) use (&$events): void {
                if ($event === 'richter:phase') {
                    $events[] = $data;
                }
            },
        );

        $this->assertSame([
            'brain-analyze',
            'canonicalize-metadata',
            'consolidated-tracers',
            'entry-point-tracer',
            'blade-tracers',
            'second-hop-walk',
            'rewrites-and-members',
        ], array_column($events, 'phase'));

        foreach ($events as $event) {
            $this->assertIsFloat($event['seconds']);
            $this->assertGreaterThanOrEqual(0.0, $event['seconds']);
        }
    }

    /** @return array<string, string> caller node → edge type, sorted by node */
    private function directCallersOf(string $node): array
    {
        return $this->hopsByNode($this->graph()->callersOf([$node], 1));
    }

    /** @return array<string, string> dependency node → edge type, sorted by node */
    private function directDependenciesOf(string $node): array
    {
        return $this->hopsByNode($this->graph()->dependenciesOf([$node], 1));
    }

    /**
     * @param  list<array{depth: int, node: string, via: string}>  $hops
     * @return array<string, string>
     */
    private function hopsByNode(array $hops): array
    {
        $byNode = [];

        foreach ($hops as $hop) {
            $byNode[$hop['node']] = $hop['via'];
        }

        ksort($byNode);

        return $byNode;
    }
}
