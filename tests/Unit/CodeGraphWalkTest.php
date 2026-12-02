<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Analysis\ImpactAnalyzer;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Tests\TestCase;

final class CodeGraphWalkTest extends TestCase
{
    #[Test]
    public function reached_via_types_records_both_directions_and_excludes_the_seed(): void
    {
        $graph = new CodeGraph([
            ['source' => 'A', 'target' => 'B', 'type' => 'call'],      // downstream of A
            ['source' => 'C', 'target' => 'A', 'type' => 'relation'],  // upstream of A
        ], hasUnparseableFiles: false);

        $reach = $graph->reachedViaTypes(['A']);

        $this->assertSame(['call' => true], $reach['B']);
        $this->assertSame(['relation' => true], $reach['C']);
        $this->assertArrayNotHasKey('A', $reach);
    }

    #[Test]
    public function reached_via_types_merges_edge_types_for_a_node_reachable_two_ways(): void
    {
        // X is reachable from A by two parallel edges of different types — both must be recorded,
        // regardless of which the BFS visits first.
        $graph = new CodeGraph([
            ['source' => 'A', 'target' => 'X', 'type' => 'model-relationship'],
            ['source' => 'A', 'target' => 'X', 'type' => 'action-to-service'],
        ], hasUnparseableFiles: false);

        $this->assertSame(['action-to-service' => true, 'model-relationship' => true], $graph->reachedViaTypes(['A'])['X']);
    }

    #[Test]
    public function a_graph_round_trips_through_its_array_form_unchanged(): void
    {
        $graph = new CodeGraph([
            ['source' => 'route::GET::/r', 'target' => 'App\Http\Controllers\C::index', 'type' => 'route-to-controller'],
            ['source' => 'App\Http\Controllers\C::index', 'target' => 'App\Services\S::run', 'type' => 'action-to-service'],
        ], hasUnparseableFiles: false, unresolvedDispatchSites: [['file' => 'app/Services/Importer.php', 'line' => 12, 'dispatcher' => 'App\\Services\\Importer::run']], nodeMetadata: [
            'route::GET::/r' => ['file' => 'routes/web.php', 'line' => 3, 'uri' => '/r', 'gates' => ['labs']],
        ]);

        $revived = CodeGraph::fromArray($graph->toArray());

        $this->assertSame($graph->toArray(), $revived->toArray());
        $this->assertSame($graph->callersOf(['App\Services\S::run']), $revived->callersOf(['App\Services\S::run']));
        $this->assertSame($graph->dependenciesOf(['route::GET::/r']), $revived->dependenciesOf(['route::GET::/r']));
        $this->assertTrue($revived->hasUnresolvedDispatches());
        $this->assertSame(['file' => 'routes/web.php', 'line' => 3], $revived->locationOf('route::GET::/r'));
        $this->assertSame(['labs'], $revived->gatesOf('route::GET::/r'));
    }

    #[Test]
    public function an_array_form_without_metadata_revives_as_an_unannotated_graph(): void
    {
        $revived = CodeGraph::fromArray([
            'edges' => [['source' => 'A', 'target' => 'B', 'type' => 'call']],
            'hasUnparseableFiles' => false,
            'unresolvedDispatchSites' => [],
        ]);

        $this->assertNull($revived->locationOf('A'));
    }

    #[Test]
    public function location_and_security_read_from_the_node_metadata(): void
    {
        $graph = new CodeGraph(
            [['source' => 'route::POST::/checkout', 'target' => 'App\Services\S::run', 'type' => 'route-to-controller']],
            hasUnparseableFiles: false,
            nodeMetadata: [
                'route::POST::/checkout' => [
                    'file' => 'routes/web.php',
                    'line' => 21,
                    'security' => ['exposure' => 'public', 'riskLevel' => 'high', 'issues' => []],
                ],
                'App\Services\S::run' => ['file' => 'app/Services/S.php'],
            ],
        );

        $this->assertSame(['file' => 'routes/web.php', 'line' => 21], $graph->locationOf('route::POST::/checkout'));
        // Sparse: no line means no line key, so JSON consumers never see nulls.
        $this->assertSame(['file' => 'app/Services/S.php'], $graph->locationOf('App\Services\S::run'));
        $this->assertSame(['exposure' => 'public', 'riskLevel' => 'high', 'issues' => []], $graph->securityOf('route::POST::/checkout'));
        $this->assertNull($graph->locationOf('unknown'));
        $this->assertNull($graph->securityOf('App\Services\S::run'));
        $this->assertSame([], $graph->gatesOf('route::POST::/checkout'));
    }

    #[Test]
    public function a_revived_graph_walks_identically_to_a_fresh_one_regardless_of_edge_order(): void
    {
        // toArray() regroups edges by source while a fresh build receives them build-ordered —
        // interleaved so that regrouping would flip the relative order of the two callers of S.
        $graph = new CodeGraph([
            ['source' => 'route::GET::/a', 'target' => 'App\X::run', 'type' => 'route-to-controller'],
            ['source' => 'route::GET::/b', 'target' => 'App\S::run', 'type' => 'route-to-controller'],
            ['source' => 'route::GET::/a', 'target' => 'App\S::run', 'type' => 'route-to-controller'],
        ], hasUnparseableFiles: false);

        $revived = CodeGraph::fromArray($graph->toArray());

        $this->assertSame($graph->callersOf(['App\S::run']), $revived->callersOf(['App\S::run']));
        $this->assertSame(
            $graph->callerPathsTo(['App\S::run'], ['route::GET::/a', 'route::GET::/b']),
            $revived->callerPathsTo(['App\S::run'], ['route::GET::/a', 'route::GET::/b']),
        );
    }

    #[Test]
    public function a_caller_path_runs_from_the_entry_point_down_to_the_seed_with_edge_types(): void
    {
        // route → controller action → service: walking up from the changed service must explain the
        // chain back down, each hop's via naming the edge to the next hop and the seed carrying ''.
        $graph = new CodeGraph([
            ['source' => 'route::GET::/r', 'target' => 'App\Http\Controllers\C::index', 'type' => 'route-to-controller'],
            ['source' => 'App\Http\Controllers\C::index', 'target' => 'App\Services\S::run', 'type' => 'action-to-service'],
        ], hasUnparseableFiles: false);

        $paths = $graph->callerPathsTo(['App\Services\S::run'], ['route::GET::/r']);

        $this->assertSame([
            ['node' => 'route::GET::/r', 'via' => 'route-to-controller'],
            ['node' => 'App\Http\Controllers\C::index', 'via' => 'action-to-service'],
            ['node' => 'App\Services\S::run', 'via' => ''],
        ], $paths['route::GET::/r']);
    }

    #[Test]
    public function the_shorter_of_two_caller_chains_wins(): void
    {
        // The route reaches the seed both directly and via an intermediate — the reported chain must
        // be the two-hop direct one, not the three-hop detour.
        $graph = new CodeGraph([
            ['source' => 'route::GET::/r', 'target' => 'App\Services\S::run', 'type' => 'direct'],
            ['source' => 'route::GET::/r', 'target' => 'App\Support\M::mid', 'type' => 'call'],
            ['source' => 'App\Support\M::mid', 'target' => 'App\Services\S::run', 'type' => 'call'],
        ], hasUnparseableFiles: false);

        $paths = $graph->callerPathsTo(['App\Services\S::run'], ['route::GET::/r']);

        $this->assertCount(2, $paths['route::GET::/r']);
        $this->assertSame('direct', $paths['route::GET::/r'][0]['via']);
    }

    #[Test]
    public function an_unreached_target_is_absent_from_the_caller_paths(): void
    {
        $graph = new CodeGraph([
            ['source' => 'route::GET::/r', 'target' => 'App\Services\S::run', 'type' => 'direct'],
        ], hasUnparseableFiles: false);

        $paths = $graph->callerPathsTo(['App\Services\S::run'], ['route::GET::/unrelated']);

        $this->assertSame([], $paths);
    }

    #[Test]
    public function a_target_that_is_itself_a_seed_yields_a_single_hop_path(): void
    {
        $graph = new CodeGraph([
            ['source' => 'A', 'target' => 'B', 'type' => 'call'],
        ], hasUnparseableFiles: false);

        $paths = $graph->callerPathsTo(['A'], ['A']);

        $this->assertSame([['node' => 'A', 'via' => '']], $paths['A']);
    }

    #[Test]
    public function caller_paths_terminate_on_a_cyclic_graph(): void
    {
        // A <-> B cycle plus an entry above it — reconstruction must terminate at the seed, not loop.
        $graph = new CodeGraph([
            ['source' => 'route::GET::/r', 'target' => 'App\Services\A::run', 'type' => 'route-to-controller'],
            ['source' => 'App\Services\A::run', 'target' => 'App\Services\B::run', 'type' => 'call'],
            ['source' => 'App\Services\B::run', 'target' => 'App\Services\A::run', 'type' => 'call'],
        ], hasUnparseableFiles: false);

        $paths = $graph->callerPathsTo(['App\Services\B::run'], ['route::GET::/r']);

        $this->assertSame([
            ['node' => 'route::GET::/r', 'via' => 'route-to-controller'],
            ['node' => 'App\Services\A::run', 'via' => 'call'],
            ['node' => 'App\Services\B::run', 'via' => ''],
        ], $paths['route::GET::/r']);
    }

    #[Test]
    public function nodes_containing_matches_only_at_identifier_boundaries(): void
    {
        $graph = new CodeGraph([
            ['source' => 'model::App\Models\Post', 'target' => 'App\Models\PostContainer', 'type' => 'model-relationship'],
            ['source' => 'App\Models\SuperPost', 'target' => 'App\Models\PostContainer', 'type' => 'model-relationship'],
        ], hasUnparseableFiles: false);

        // "Post" must match only the exact identifier, not as a prefix or suffix of a sibling name.
        $this->assertSame(['model::App\Models\Post'], $graph->nodesContaining('Post'));

        // A fully-qualified needle behaves the same way.
        $this->assertSame(['model::App\Models\Post'], $graph->nodesContaining('App\Models\Post'));
    }

    #[Test]
    public function nodes_containing_is_case_insensitive(): void
    {
        $graph = new CodeGraph([
            ['source' => 'model::App\Models\Post', 'target' => 'App\Models\PostContainer', 'type' => 'model-relationship'],
        ], hasUnparseableFiles: false);

        $this->assertSame(['model::App\Models\Post'], $graph->nodesContaining('post'));
    }

    #[Test]
    public function nodes_containing_matches_member_needles_on_either_side_of_the_double_colon(): void
    {
        $graph = new CodeGraph([
            ['source' => 'App\Models\Post::query', 'target' => 'App\Services\S::run', 'type' => 'action-to-service'],
        ], hasUnparseableFiles: false);

        // The full member needle matches, and so does the bare method name — the "::" left of it
        // is itself a boundary character.
        $this->assertSame(['App\Models\Post::query'], $graph->nodesContaining('Post::query'));
        $this->assertSame(['App\Models\Post::query'], $graph->nodesContaining('query'));
    }

    #[Test]
    public function nearest_nodes_ranks_a_wrong_root_namespace_first(): void
    {
        // The reported dead end: a lookup under the wrong root namespace matched nothing and said only
        // that. Every token but the first is shared, so the real node must rank above a same-namespace
        // neighbour that shares fewer.
        $graph = new CodeGraph([
            ['source' => 'Acme\\Services\\Inspector::run', 'target' => 'Acme\\Models\\Token', 'type' => 'action-to-model'],
            ['source' => 'Acme\\Services\\Auditor::run', 'target' => 'Acme\\Models\\Token', 'type' => 'action-to-model'],
        ], hasUnparseableFiles: false);

        $nearest = $graph->nearestNodes('App\\Services\\Inspector');

        $this->assertSame('Acme\\Services\\Inspector::run', $nearest[0]);
        $this->assertContains('Acme\\Services\\Auditor::run', $nearest);
    }

    #[Test]
    public function nearest_nodes_ranks_a_near_miss_on_the_last_token_above_a_distant_one(): void
    {
        $graph = new CodeGraph([
            ['source' => 'App\\Services\\Inspector', 'target' => 'App\\Services\\Auditor', 'type' => 'references'],
        ], hasUnparseableFiles: false);

        // Both share the `services` token; `Inspector` is one edit from `Inspecter`, `Auditor` is far.
        $this->assertSame('App\\Services\\Inspector', $graph->nearestNodes('App\\Services\\Inspecter')[0]);
    }

    #[Test]
    public function nearest_nodes_offers_nothing_when_no_identifier_is_shared(): void
    {
        $graph = new CodeGraph([
            ['source' => 'App\\Models\\Post', 'target' => 'App\\Models\\Comment', 'type' => 'model-relationship'],
        ], hasUnparseableFiles: false);

        // A guess with nothing in common would be worse than none — the caller reports the scanned
        // count instead.
        $this->assertSame([], $graph->nearestNodes('Zzz\\Nonexistent'));
        $this->assertSame([], $graph->nearestNodes('::'));
        $this->assertSame(2, $graph->nodeCount());
    }

    #[Test]
    public function nearest_nodes_caps_its_list(): void
    {
        $edges = [];

        for ($i = 0; $i < 12; ++$i) {
            $edges[] = ['source' => "App\\Services\\Inspector{$i}", 'target' => 'App\\Models\\Token', 'type' => 'action-to-model'];
        }

        $graph = new CodeGraph($edges, hasUnparseableFiles: false);

        $this->assertCount(5, $graph->nearestNodes('App\\Services\\Inspector'));
        $this->assertCount(2, $graph->nearestNodes('App\\Services\\Inspector', limit: 2));
    }

    #[Test]
    public function nodes_containing_returns_nothing_for_an_empty_needle(): void
    {
        $graph = new CodeGraph([
            ['source' => 'App\Models\Post::query', 'target' => 'App\Services\S::run', 'type' => 'action-to-service'],
        ], hasUnparseableFiles: false);

        $this->assertSame([], $graph->nodesContaining(''));
    }

    #[Test]
    public function nodes_containing_returns_nothing_for_a_needle_with_no_identifier_characters(): void
    {
        // "::" never sits at an identifier boundary in real node ids — it's always immediately
        // preceded by the class/verb identifier it separates from the method/path — so it matches
        // nothing even though the substring is present in every member node. Pinning that as the
        // current, tokenizer-free behavior; a needle that yields no tokens must keep falling back
        // to the full regex scan.
        $graph = new CodeGraph([
            ['source' => 'App\Models\Post::query', 'target' => 'App\Services\S::run', 'type' => 'action-to-service'],
            ['source' => 'route::GET::/r', 'target' => 'App\Http\Controllers\C::index', 'type' => 'route-to-controller'],
        ], hasUnparseableFiles: false);

        $this->assertSame([], $graph->nodesContaining('::'));
    }

    #[Test]
    public function caller_edges_carry_the_source_node_the_walk_traversed_from(): void
    {
        // `source`/`target` follow GRAPH direction, not walk direction: the caller is always the
        // source, whichever way the walk stepped. Asserted whole so the orientation is pinned —
        // plan 037 draws arrow heads from it.
        $graph = new CodeGraph([
            ['source' => 'route::GET::/r', 'target' => 'App\Http\Controllers\C::index', 'type' => 'route-to-controller'],
            ['source' => 'App\Http\Controllers\C::index', 'target' => 'App\Services\S::run', 'type' => 'action-to-service'],
        ], hasUnparseableFiles: false);

        $this->assertSame([
            ['source' => 'App\Http\Controllers\C::index', 'target' => 'App\Services\S::run', 'via' => 'action-to-service', 'depth' => 1],
            ['source' => 'route::GET::/r', 'target' => 'App\Http\Controllers\C::index', 'via' => 'route-to-controller', 'depth' => 2],
        ], $graph->callerEdgesOf(['App\Services\S::run']));
    }

    #[Test]
    public function dependency_edges_walk_the_downstream_direction(): void
    {
        $graph = new CodeGraph([
            ['source' => 'route::GET::/r', 'target' => 'App\Http\Controllers\C::index', 'type' => 'route-to-controller'],
            ['source' => 'App\Http\Controllers\C::index', 'target' => 'App\Services\S::run', 'type' => 'action-to-service'],
        ], hasUnparseableFiles: false);

        $this->assertSame([
            ['source' => 'route::GET::/r', 'target' => 'App\Http\Controllers\C::index', 'via' => 'route-to-controller', 'depth' => 1],
            ['source' => 'App\Http\Controllers\C::index', 'target' => 'App\Services\S::run', 'via' => 'action-to-service', 'depth' => 2],
        ], $graph->dependencyEdgesOf(['route::GET::/r']));
    }

    #[Test]
    public function edge_walks_emit_each_reached_node_exactly_once(): void
    {
        // A diamond: both A and B call C, and Root calls both. The first-visit guard keeps exactly
        // one edge per REACHED node, so the result is a spanning tree — the clean radial shape the
        // HTML report draws, not the induced subgraph.
        //
        // The reached node is whichever end the walk stepped TO, which differs by direction because
        // source/target follow graph direction: walking callers it is `source` (Root, A, B are the
        // callers reached), walking dependencies it is `target`. Root is reached once even though
        // two edges lead to it, which is exactly what makes this a tree — the second B→Root edge is
        // dropped, so the induced subgraph's cross-link is deliberately not drawn.
        $graph = new CodeGraph([
            ['source' => 'A', 'target' => 'C', 'type' => 'call'],
            ['source' => 'B', 'target' => 'C', 'type' => 'call'],
            ['source' => 'Root', 'target' => 'A', 'type' => 'call'],
            ['source' => 'Root', 'target' => 'B', 'type' => 'call'],
        ], hasUnparseableFiles: false);

        // Each list below is asserted whole: no repeated entry IS the tree property.
        $this->assertSame(['A', 'B', 'Root'], array_column($graph->callerEdgesOf(['C']), 'source'));
        $this->assertSame(['A', 'B', 'C'], array_column($graph->dependencyEdgesOf(['Root']), 'target'));
    }

    #[Test]
    public function caller_edges_terminate_on_a_cycle(): void
    {
        $graph = new CodeGraph([
            ['source' => 'A', 'target' => 'B', 'type' => 'call'],
            ['source' => 'B', 'target' => 'C', 'type' => 'call'],
            ['source' => 'C', 'target' => 'A', 'type' => 'call'],
        ], hasUnparseableFiles: false);

        $edges = $graph->callerEdgesOf(['B']);

        // The walk closes the loop back onto the seed and stops there: B is already seen at depth 0,
        // so the C→B edge is never emitted. B still appears as a TARGET (its caller A points at it)
        // — a seed is never a reached node, but in caller direction it is very much an edge target.
        $this->assertSame(['A', 'C'], array_column($edges, 'source'));
    }

    #[Test]
    public function edge_walks_respect_max_depth(): void
    {
        $graph = new CodeGraph([
            ['source' => 'N1', 'target' => 'N2', 'type' => 'call'],
            ['source' => 'N2', 'target' => 'N3', 'type' => 'call'],
            ['source' => 'N3', 'target' => 'N4', 'type' => 'call'],
            ['source' => 'N4', 'target' => 'N5', 'type' => 'call'],
        ], hasUnparseableFiles: false);

        $edges = $graph->dependencyEdgesOf(['N1'], maxDepth: 2);

        $this->assertSame([
            ['source' => 'N1', 'target' => 'N2', 'via' => 'call', 'depth' => 1],
            ['source' => 'N2', 'target' => 'N3', 'via' => 'call', 'depth' => 2],
        ], $edges);
    }

    #[Test]
    public function edge_walks_return_nothing_for_no_seeds(): void
    {
        $graph = new CodeGraph([
            ['source' => 'A', 'target' => 'B', 'type' => 'call'],
        ], hasUnparseableFiles: false);

        $this->assertSame([], $graph->callerEdgesOf([]));
        $this->assertSame([], $graph->dependencyEdgesOf([]));
    }

    #[Test]
    public function a_node_reachable_both_ways_appears_in_both_edge_lists(): void
    {
        // X calls S (upstream depth 1) and S reaches X again through M (downstream depth 2). The
        // two walks keep independent seen-sets, so X is legitimately present in both lists at
        // different depths — the consumer collapses it by taking the MINIMUM depth.
        $graph = new CodeGraph([
            ['source' => 'X', 'target' => 'S', 'type' => 'call'],
            ['source' => 'S', 'target' => 'M', 'type' => 'call'],
            ['source' => 'M', 'target' => 'X', 'type' => 'call'],
        ], hasUnparseableFiles: false);

        $this->assertContains(
            ['source' => 'X', 'target' => 'S', 'via' => 'call', 'depth' => 1],
            $graph->callerEdgesOf(['S']),
        );
        $this->assertContains(
            ['source' => 'M', 'target' => 'X', 'via' => 'call', 'depth' => 2],
            $graph->dependencyEdgesOf(['S']),
        );
    }

    #[Test]
    public function nodes_defined_in_a_file_are_returned_sorted_and_edge_backed(): void
    {
        $graph = new CodeGraph([
            ['source' => 'schedule::7b1c', 'target' => 'command::reports:sync', 'type' => 'schedule-to-command'],
            ['source' => 'route::GET::/posts', 'target' => 'App\\Http\\Controllers\\PostController', 'type' => 'route-to-controller'],
        ], hasUnparseableFiles: false, nodeMetadata: [
            'schedule::7b1c' => ['file' => 'app/Console/Kernel.php'],
            'schedule::0a0a' => ['file' => 'app/Console/Kernel.php'],
            'route::GET::/posts' => ['file' => 'routes/web.php'],
        ]);

        // 'schedule::0a0a' would sort first but appears in no edge, so the graph cannot traverse
        // it and it is not offered as a seed.
        $this->assertSame(['schedule::7b1c'], $graph->nodesDefinedIn('app/Console/Kernel.php'));
        $this->assertSame(['route::GET::/posts'], $graph->nodesDefinedIn('routes/web.php'));
    }

    #[Test]
    public function a_reader_file_also_offers_the_routes_and_commands_in_no_edge(): void
    {
        $graph = new CodeGraph([
            ['source' => 'route::GET::/posts', 'target' => 'App\\Http\\Controllers\\PostController', 'type' => 'route-to-controller'],
        ], hasUnparseableFiles: false, nodeMetadata: [
            'route::GET::/posts' => ['file' => 'routes/web.php'],
            'route::GET::/health' => ['file' => 'routes/web.php'],
            'command::cache:warm' => ['file' => 'routes/console.php'],
            'schedule::0a0a' => ['file' => 'routes/console.php'],
        ]);

        // A closure route or command is in no edge, and a test still requests its URI or calls it.
        // No test names a schedule, so one in no edge stays out.
        $this->assertSame(['route::GET::/health', 'route::GET::/posts'], $graph->nodesAndEdgelessEntryPointsIn('routes/web.php'));
        $this->assertSame(['command::cache:warm'], $graph->nodesAndEdgelessEntryPointsIn('routes/console.php'));
        $this->assertSame(['route::GET::/posts'], $graph->nodesDefinedIn('routes/web.php'));
    }

    #[Test]
    public function nodes_defined_in_an_unknown_file_are_empty(): void
    {
        // Exact match only: a path is an identity here, never a prefix or a substring.
        $graph = new CodeGraph([
            ['source' => 'route::GET::/posts', 'target' => 'App\\Http\\Controllers\\PostController', 'type' => 'route-to-controller'],
        ], hasUnparseableFiles: false, nodeMetadata: [
            'route::GET::/posts' => ['file' => 'routes/web.php'],
        ]);

        $this->assertSame([], $graph->nodesDefinedIn('web.php'));
        $this->assertSame([], $graph->nodesDefinedIn('routes/'));
        $this->assertSame([], $graph->nodesDefinedIn('routes/api.php'));
    }

    #[Test]
    public function a_free_hop_does_not_count_toward_the_depth_limit(): void
    {
        $graph = new CodeGraph([
            ['source' => 'App\\Models\\Comment', 'target' => 'App\\Models\\Comment::body', 'type' => 'declares'],
            ['source' => 'App\\Services\\A::run', 'target' => 'App\\Models\\Comment', 'type' => 'references'],
            ['source' => 'App\\Services\\B::run', 'target' => 'App\\Services\\A::run', 'type' => 'static-call'],
        ], hasUnparseableFiles: false);

        $this->assertNotContains('App\\Services\\B::run', array_column($graph->callersOf(['App\\Models\\Comment::body'], 2), 'node'));
        $this->assertContains('App\\Services\\B::run', array_column($graph->callersOf(['App\\Models\\Comment::body'], 2, [], ['declares']), 'node'));
    }

    #[Test]
    public function a_node_a_free_hop_reaches_again_at_a_lower_depth_walks_on_from_that_depth(): void
    {
        // `Mid` is first reached at depth 2 the long way, then at depth 1 through the free hop. Its
        // caller `Top` is within a limit of 2 only from the lower depth.
        $graph = new CodeGraph([
            ['source' => 'App\\A::run', 'target' => 'App\\Seed::run', 'type' => 'static-call'],
            ['source' => 'App\\Mid::run', 'target' => 'App\\A::run', 'type' => 'static-call'],
            ['source' => 'App\\Seed', 'target' => 'App\\Seed::run', 'type' => 'declares'],
            ['source' => 'App\\Mid::run', 'target' => 'App\\Seed', 'type' => 'references'],
            ['source' => 'App\\Top::run', 'target' => 'App\\Mid::run', 'type' => 'static-call'],
        ], hasUnparseableFiles: false);

        $this->assertContains('App\\Top::run', array_column($graph->callersOf(['App\\Seed::run'], 2, [], ['declares']), 'node'));
    }

    #[Test]
    public function a_member_whose_callers_are_all_structural_reaches_no_call(): void
    {
        $graph = new CodeGraph([
            ['source' => 'App\\Concerns\\Shared::label', 'target' => 'App\\Widget::label', 'type' => 'override'],
            ['source' => 'App\\Widget', 'target' => 'App\\Widget::label', 'type' => 'declares'],
            ['source' => 'App\\Base', 'target' => 'App\\Concerns\\Shared', 'type' => 'uses-trait'],
        ], hasUnparseableFiles: false);

        $this->assertFalse($graph->reachesACall(['App\\Widget::label']));
        $this->assertFalse($graph->reachesACall([]));
    }

    #[Test]
    public function a_member_a_caller_reaches_through_an_override_reaches_a_call(): void
    {
        $graph = new CodeGraph([
            ['source' => 'App\\Http\\Controllers\\WidgetController::show', 'target' => 'App\\Base::label', 'type' => 'instance-call'],
            ['source' => 'App\\Base::label', 'target' => 'App\\Widget::label', 'type' => 'override'],
        ], hasUnparseableFiles: false);

        $this->assertTrue($graph->reachesACall(['App\\Widget::label']));
    }

    #[Test]
    public function a_member_reached_only_through_an_excluded_edge_reaches_no_call(): void
    {
        $graph = new CodeGraph([
            ['source' => 'App\\Models\\Post::comments', 'target' => 'App\\Models\\Comment', 'type' => 'relation-to-model'],
            ['source' => 'App\\Models\\Comment', 'target' => 'App\\Models\\Comment::summary', 'type' => 'declares'],
        ], hasUnparseableFiles: false);

        $this->assertTrue($graph->reachesACall(['App\\Models\\Comment::summary']));
        $this->assertFalse($graph->reachesACall(['App\\Models\\Comment::summary'], ImpactAnalyzer::SELECTION_EXCLUDED_EDGE_TYPES, ImpactAnalyzer::SELECTION_FREE_EDGE_TYPES));
    }
}
