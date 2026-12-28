<?php declare(strict_types=1);

namespace SanderMuller\Richter\Graph;

use Closure;
use LaraMint\LaravelBrain\Analysis\Incremental\ScopedRebuildNotApplicable;
use LaraMint\LaravelBrain\Analysis\ProjectAnalyzer;
use LaraMint\LaravelBrain\Graph\Edge;
use LaraMint\LaravelBrain\Graph\Graph as BrainGraph;
use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use SanderMuller\Richter\Analysis\ImpactAnalyzer;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Changes\MemberResolver;
use SanderMuller\Richter\Console\InternalTracerBranchCommand;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\DispatchFamilies;
use SanderMuller\Richter\Support\FrameworkHooks;
use SanderMuller\Richter\Support\HydrationSurface;
use SanderMuller\Richter\Support\ModelObservers;
use SanderMuller\Richter\Support\ParameterDispatches;
use SanderMuller\Richter\Support\ParentClasses;
use SanderMuller\Richter\Support\ProviderBindings;
use SanderMuller\Richter\Support\RelationIndex;
use SanderMuller\Richter\Support\RichterConfig;
use SanderMuller\Richter\Support\RouteBindingSurface;
use SanderMuller\Richter\Support\ScopedRebuildDecision;
use SanderMuller\Richter\Tracers\BladeClassReferenceTracer;
use SanderMuller\Richter\Tracers\BladeComponentTracer;
use SanderMuller\Richter\Tracers\BladeViewTracer;
use SanderMuller\Richter\Tracers\ClassHierarchyTracer;
use SanderMuller\Richter\Tracers\ConfigRegistryTracer;
use SanderMuller\Richter\Tracers\ConstantReferenceTracer;
use SanderMuller\Richter\Tracers\DispatchEdgeTracer;
use SanderMuller\Richter\Tracers\EntryPointTracer;
use SanderMuller\Richter\Tracers\FacadeEdgeTracer;
use SanderMuller\Richter\Tracers\FortifyViews;
use SanderMuller\Richter\Tracers\InstanceCallEdgeTracer;
use SanderMuller\Richter\Tracers\LivewireEmbedTracer;
use SanderMuller\Richter\Tracers\McpServerTracer;
use SanderMuller\Richter\Tracers\ModelEventTracer;
use SanderMuller\Richter\Tracers\ModelFactoryTracer;
use SanderMuller\Richter\Tracers\ModelWrites;
use SanderMuller\Richter\Tracers\PolicyChecks;
use SanderMuller\Richter\Tracers\PolicyEdgeTracer;
use SanderMuller\Richter\Tracers\ReferenceEdgeTracer;
use SanderMuller\Richter\Tracers\RelationTraversalTracer;
use SanderMuller\Richter\Tracers\RouteUrlHelpers;
use SanderMuller\Richter\Tracers\StaticCallEdgeTracer;
use SanderMuller\Richter\Tracers\TypedCallTracer;
use SanderMuller\Richter\Tracers\ViewRenderTracer;

/**
 * Builds a {@see CodeGraph} from the live codebase using Laravel Brain's static analysis. Widens
 * Brain's default route/command globs (which only match `{dir}/{file}.php`) to also cover route and
 * command files directly under `routes/` and `app/Console/Commands/`, plus one nesting level. Dev/CI only.
 *
 * @phpstan-import-type MetadataShape from NodeMetadata
 */
final class CodeGraphBuilder
{
    /** @var list<string> */
    private const array ROUTE_PATHS = ['routes/*.php', 'routes/api/*.php', 'routes/*/*.php'];

    /** @var list<string> */
    private const array COMMAND_CLASS_PATHS = ['app/Console/Commands/*.php', 'app/Console/Commands/*/*.php'];

    /**
     * @param  (callable(string, array<string, mixed>): void)|null  $onProgress  silent by default;
     *   Brain otherwise echoes its progress straight to stdout, which pollutes command/MCP output.
     */
    public function build(?string $projectRoot = null, ?callable $onProgress = null): CodeGraph
    {
        return $this->buildDetailed($projectRoot, $onProgress)->graph;
    }

    /**
     * Runs `$analyse` with Brain's route/command globs widened, and restores them afterwards
     * whatever happens.
     *
     * The override must not outlive the build: the process may be a long-lived MCP server whose
     * global config repository the host app shares. Only `analyze()` reads these keys.
     *
     * @template T
     *
     * @param  Closure(): T  $analyse
     * @return T
     */
    private function withWidenedBrainPaths(Closure $analyse): mixed
    {
        $overrides = [
            'laravel-brain.route_paths' => self::ROUTE_PATHS,
            'laravel-brain.channel_paths' => self::ROUTE_PATHS,
            'laravel-brain.commands.console_route_paths' => self::ROUTE_PATHS,
            'laravel-brain.commands.class_paths' => self::COMMAND_CLASS_PATHS,
        ];
        $snapshot = array_map(config(...), array_combine(array_keys($overrides), array_keys($overrides)));

        try {
            foreach ($overrides as $key => $paths) {
                config()->set($key, $paths);
            }

            return $analyse();
        } finally {
            foreach ($snapshot as $key => $original) {
                config()->set($key, $original);
            }
        }
    }

    /**
     * Brain's analysis and the path that produced it: scoped when a merge base and a scope were both
     * supplied and Brain accepted them, `scoped-rejected` when it did not, `full` otherwise.
     *
     * @param  (callable(string, array<string, mixed>): void)|null  $onProgress
     * @return array{0: object{fullGraph: BrainGraph}, 1: 'full'|'scoped'|'scoped-rejected'}
     */
    private function analyse(string $projectRoot, ?callable $onProgress, ?BrainGraph $previousBrainGraph, ?ScopedRebuildDecision $scope): array
    {
        $progress = $onProgress ?? static fn (string $event, array $data): null => null;
        $scopedFiles = $scope?->files;

        if ($scopedFiles === null || ! $previousBrainGraph instanceof BrainGraph) {
            return [new ProjectAnalyzer()->analyze($projectRoot, $progress), 'full'];
        }

        try {
            return [new ProjectAnalyzer()->scopedTo($scopedFiles, $previousBrainGraph)->analyze($projectRoot, $progress), 'scoped'];
        } catch (ScopedRebuildNotApplicable) {
            // Brain refused the scope: the changed files' owned call edges are not the set the
            // previous graph holds — a call added, removed or moved, all one answer — or the scope
            // names a path that is no file in this project. One full analysis — today's cost, never a wrong graph. A FRESH
            // analyzer, not the rejected one: `scopedTo` state is consumed on the first `analyze()`,
            // and constructing a new instance makes that independent of Brain's internals.
            return [new ProjectAnalyzer()->analyze($projectRoot, $progress), 'scoped-rejected'];
        }
    }

    /**
     * {@see build()} plus the Brain graph it merged from and which analysis path produced it.
     *
     * A separate entry point rather than a widened return type: `build()` is the public surface every
     * report goes through and needs only the merged graph, while the cache needs Brain's own graph to
     * keep as a later scoped rebuild's merge base.
     *
     * `$previousBrainGraph` and a scoped `$scope` are supplied together or not at all — a scope without
     * a base has nothing to merge into, and a base without a scope is unused. The caller
     * ({@see GraphCache}) owns the soundness decision via {@see ScopedRebuild}; this method owns only
     * the fallback when Brain rejects the scope it was handed.
     *
     * @internal richter's cache plumbing, not a consumer API — the parameters follow what
     *   {@see GraphCache} needs and change with it.
     *
     * @param  (callable(string, array<string, mixed>): void)|null  $onProgress
     * @param  ScopedRebuildDecision|null  $scope  the files to re-trace, or the reason not to
     */
    public function buildDetailed(
        ?string $projectRoot = null,
        ?callable $onProgress = null,
        ?BrainGraph $previousBrainGraph = null,
        ?ScopedRebuildDecision $scope = null,
    ): BuiltGraph {
        $projectRoot ??= base_path();

        // Start richter's tracer branch (Branch B) concurrently when eligible, so it overlaps Brain's
        // analyze() below. Null → the branch runs in-process (serial / profiling / fallback).
        $pending = TracerBranchRunner::start($projectRoot, $onProgress);

        // Timing is opt-in: hrtime() and event dispatch only run when a caller supplied a callback,
        // so the no-listener path (the common case — cache warms silently) stays allocation-free.
        $phaseStart = $onProgress !== null ? (float) hrtime(true) : 0.0;

        [$analysis, $path] = $this->withWidenedBrainPaths(
            fn (): array => $this->analyse($projectRoot, $onProgress, $previousBrainGraph, $scope),
        );

        $phaseStart = $this->emitPhase($onProgress, 'brain-analyze', $phaseStart, $this->analysePhaseExtra($path, $scope));

        // One FQCN-keyed id per symbol, read from Brain's own node data — the anti-corruption boundary
        // that lets the post-hoc tracers below address symbols by plain FQCN and join the route chain.
        // The same pass keeps each node's annotation (file/line, route uri, security surface), merged
        // field-wise when two Brain nodes normalise onto one canonical id.
        $canonical = [];
        $metadata = [];

        foreach ($analysis->fullGraph->nodes() as $node) {
            $id = NodeNormalizer::canonicalId($node->id, $node->data);
            $canonical[$node->id] = $id;
            $nodeMetadata = NodeMetadata::fromBrainNodeData($node->data, $projectRoot);

            if ($nodeMetadata !== null) {
                $metadata[$id] = isset($metadata[$id]) ? NodeMetadata::merge($metadata[$id], $nodeMetadata) : $nodeMetadata;
            }
        }

        /** @var list<array{source: string, target: string, type: string}> $edges */
        $edges = [];
        $routeMiddlewareEdges = [];

        /** @var Edge $edge */
        foreach ($analysis->fullGraph->edges() as $edge) {
            // Pennant gates live in the RAW middleware id (`middleware::X:flag`) — the canonical
            // mapping below rewrites it onto the bare FQCN (the node's own `fqcn` carries no
            // params), so the flags must be read before that happens.
            if (str_starts_with($edge->source, 'route::') && str_starts_with($edge->target, 'middleware::')) {
                $routeMiddlewareEdges[] = ['source' => $edge->source, 'target' => $edge->target, 'type' => $edge->type];
            }

            $edges[] = [
                'source' => $canonical[$edge->source] ?? $edge->source,
                'target' => $canonical[$edge->target] ?? $edge->target,
                'type' => $edge->type,
            ];
        }

        $this->emitPhase($onProgress, 'canonicalize-metadata', $phaseStart);

        // Branch B: richter's own source-tracer edges. The concurrent worker's result when it ran
        // and succeeded, else in-process (serial / profiling / fallback). Returned in the same order
        // build() appends them serially, so the merged graph is byte-identical either way (plan 050).
        $tracerBranch = ($pending instanceof PendingTracerBranch ? TracerBranchRunner::finish($pending) : null)
            ?? $this->buildTracerBranch($projectRoot, $onProgress);

        foreach ($tracerBranch['edges'] as $tracerEdge) {
            $edges[] = $tracerEdge;
        }

        // Before anything reads the merged set: an `instance-call` whose method no app class in the
        // chain declares names a framework method, not a member of this application.
        $edges = InstanceCallResolution::keepResolvable($edges, $tracerBranch['inheritance'], $tracerBranch['declares']);

        // Read from the router, as the checks of the routes below are.
        $viewRoutes = ViewRoutes::in($projectRoot, $edges, $metadata);
        $metadata = $viewRoutes->metadata;
        $edges = [...FortifyViews::withoutMarkers($edges), ...$viewRoutes->edges];
        array_push($routeMiddlewareEdges, ...$viewRoutes->middlewareEdges);

        // Taken out first: the passes below would otherwise read the models that the markers name as
        // nodes of the graph. Before the lone names too, because a marker would count as another edge.
        $modelWrites = ModelWrites::markersIn($edges);
        $abilityChecks = [...PolicyChecks::markersIn($edges), ...PolicyChecks::routeMarkers($projectRoot)];
        $edges = FrameworkHooks::withoutLoneNames(PolicyChecks::withoutMarkers(ModelWrites::withoutMarkers($edges)));
        array_push($edges, ...PolicyChecks::edges($abilityChecks, [...$edges, ...array_merge(...array_values($tracerBranch['declares']))], $tracerBranch['inheritance']));

        $phaseStart = $onProgress !== null ? (float) hrtime(true) : 0.0;

        // One hop past what richter's own edges placed. Must run BEFORE the rewrites and the member
        // passes below: its edges have to reach declaresEdges() and, above all, inheritedEdgesFor(),
        // which is what turns a newly-read body into a connection to an inherited method's work.
        // A tracer of its own: `traceMembers()` addresses methods by FQCN and never reads the
        // configured roots, so the branch's instance has nothing to hand over.
        $secondHop = new SecondHopWalk(new EntryPointTracer()->traceMembers(...), RichterConfig::secondHopScope())
            ->edgesFor($edges, $projectRoot);

        foreach ($secondHop['edges'] as $secondHopEdge) {
            $edges[] = $secondHopEdge;
        }

        $phaseStart = $this->emitPhase($onProgress, 'second-hop-walk', $phaseStart, [
            'edges' => count($secondHop['edges']),
            'unread' => $secondHop['unread'],
        ]);

        $controllerBasenames = $this->controllerBasenames($projectRoot);
        $middlewareAliases = MiddlewareAliases::forProject($projectRoot);
        $metadata = NodeMetadata::withRouteGates($routeMiddlewareEdges, $metadata, $middlewareAliases);
        $edges = self::resolveShortControllerIds($edges, $controllerBasenames);
        $edges = self::resolveMiddlewareAliases($edges, $middlewareAliases);
        // The rewrites rename node ids in the edges; the metadata keys must follow or the
        // annotation would dangle on ids the graph no longer contains.
        $metadata = NodeMetadata::remapKeys($metadata, self::shortControllerIdResolver($controllerBasenames));
        $metadata = NodeMetadata::remapKeys($metadata, self::middlewareAliasResolver($middlewareAliases));

        foreach ($this->memberDeclarationEdges($edges, $projectRoot, $tracerBranch['declares']) as $memberEdge) {
            $edges[] = $memberEdge;
        }

        foreach (self::declaresEdges($edges) as $declaresEdge) {
            $edges[] = $declaresEdge;
        }

        array_push($edges, ...CommandHandlerEdges::from($analysis->fullGraph->nodes(), $canonical));

        $edges = FrameworkHooks::inheritedConstructors($tracerBranch['inheritance'], $edges);
        array_push($edges, ...FrameworkHooks::builtEdges($edges));

        // Last, over the whole merged set: a method a class inherits without overriding runs in the
        // parent, but every call resolves against the receiver's static type and lands on the
        // subclass node. Drawn only for member nodes something already references.
        foreach (ClassHierarchyTracer::inheritedEdgesFor($tracerBranch['inheritance'], $edges) as $inheritedEdge) {
            $edges[] = $inheritedEdge;
        }

        // Brain draws the observer edge, so this reads the merged set, not the tracer branch.
        $observers = new ModelObservers($edges, $tracerBranch['inheritance']);
        array_push($edges, ...HydrationSurface::observerEdges($observers, $edges), ...ModelWrites::observerEdges($modelWrites, $observers));

        array_push($edges, ...FrameworkHooks::edges($tracerBranch['inheritance']));

        $edges = AppFiles::dedupeEdges($edges, byType: true);

        $graph = new CodeGraph(
            $edges,
            $tracerBranch['unparseableFiles'] > 0,
            $tracerBranch['unresolvedDispatchSites'],
            NodeMetadata::withFallbackFiles($edges, $metadata, $projectRoot),
            $tracerBranch['routeUrlHelpers'],
            ParentClasses::in($tracerBranch['inheritance']),
        );

        $this->emitPhase($onProgress, 'rewrites-and-members', $phaseStart);

        return new BuiltGraph($graph, $analysis->fullGraph, $path, $path === 'scoped' ? $this->scopedCount($scope) : 0);
    }

    /**
     * Branch B — richter's own source-tracer edges (the dispatch/policy/reference/interface edges
     * from the consolidated AST pass, the queue/console/helper entry points, and the blade views)
     * that Brain's route-anchored analysis misses. Data-independent from Brain's analyze(), so
     * build() runs it concurrently; the {@see InternalTracerBranchCommand}
     * worker runs exactly this method in a child process (plan 050). Edges are returned in the same
     * order build() appends them serially, keeping the merged graph byte-identical either way.
     *
     * @param  (callable(string, array<string, mixed>): void)|null  $onProgress
     * @return array{edges: list<array{source: string, target: string, type: string}>, unparseableFiles: int, unresolvedDispatchSites: list<array{file: string, line: int, dispatcher: string}>, inheritance: array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>, abstract?: array<string, list<string>>}>, declares: array<string, list<array{source: string, target: string, type: string}>>, routeUrlHelpers: array<string, list<string>>}
     */
    public function buildTracerBranch(string $projectRoot, ?callable $onProgress = null): array
    {
        $phaseStart = $onProgress !== null ? (float) hrtime(true) : 0.0;

        // One instance serves both passes below: the consolidated pass reads its roots to decide
        // which ASTs to retain, and trace() consumes them — same instance, so they can never diverge.
        $entryPointTracer = new EntryPointTracer(RichterConfig::entryPointRoots());

        // One walk of app/Providers, read by both passes: the consolidated one needs its container
        // keys to resolve a string facade accessor, trace() appends its binding edges. Scanned here
        // rather than inside trace(), which runs after the facade resolution that consumes the map.
        $providerBindings = ProviderBindings::forProject($projectRoot);

        // One consolidated AST pass feeds the dispatch/policy/reference/interface tracers — each used
        // to re-parse the whole app tree itself, which cost ~30-60s per tracer per build.
        $consolidated = $this->consolidatedTracerEdges($projectRoot, $entryPointTracer, $providerBindings);
        $edges = $consolidated['edges'];

        $phaseStart = $this->emitPhase($onProgress, 'consolidated-tracers', $phaseStart);

        // Brain's graph is route-anchored; add queue/console/helper entry points (+ `$listen`
        // event→listener and interface→impl links) Brain misses. Tracer edges are FQCN-keyed, so they
        // join the normalised nodes above directly.
        foreach ($entryPointTracer->trace($projectRoot, $consolidated['entryPointAsts'], $providerBindings) as $entryPointEdge) {
            $edges[] = $entryPointEdge;
        }

        $phaseStart = $this->emitPhase($onProgress, 'entry-point-tracer', $phaseStart);

        // Descend into the views a view renders (`<x-...>`, `@include`/`@extends`), and link the class
        // components a view renders, the app classes it uses and the policies it gates on — surfaces
        // Brain's route-anchored graph misses.
        foreach (new BladeViewTracer()->trace($projectRoot) as $viewEdge) {
            $edges[] = $viewEdge;
        }

        foreach (new BladeComponentTracer()->trace($projectRoot) as $componentEdge) {
            $edges[] = $componentEdge;
        }

        foreach (new BladeClassReferenceTracer()->trace($projectRoot) as $classEdge) {
            $edges[] = $classEdge;
        }

        foreach (new PolicyEdgeTracer()->bladeEdges($projectRoot) as $bladePolicyEdge) {
            $edges[] = $bladePolicyEdge;
        }

        $this->emitPhase($onProgress, 'blade-tracers', $phaseStart);

        return [
            'edges' => $edges,
            'unparseableFiles' => $consolidated['unparseableFiles'],
            'unresolvedDispatchSites' => $consolidated['unresolvedDispatchSites'],
            'inheritance' => $consolidated['inheritance'],
            'declares' => $consolidated['declares'],
            'routeUrlHelpers' => $consolidated['routeUrlHelpers'],
        ];
    }

    /**
     * What the `brain-analyze` phase event reports about the analysis it just timed.
     *
     * The reason rides along only on the `full` path, and only when a scope decision was made at all:
     * a scoped run needs no excuse, and a plain {@see build()} passes no decision, so it never asked.
     *
     * @param  'full'|'scoped'|'scoped-rejected'  $path
     * @return array<string, int|string>
     */
    private function analysePhaseExtra(string $path, ?ScopedRebuildDecision $scope): array
    {
        $extra = [
            'path' => $path,
            'scopedFiles' => $path === 'scoped' ? $this->scopedCount($scope) : 0,
        ];

        if ($path !== 'full' || ! $scope instanceof ScopedRebuildDecision || $scope->reason === null) {
            return $extra;
        }

        return [...$extra, 'reason' => $scope->reason, 'reasonDetail' => $scope->detail ?? ''];
    }

    private function scopedCount(?ScopedRebuildDecision $scope): int
    {
        return $scope instanceof ScopedRebuildDecision ? count($scope->files ?? []) : 0;
    }

    /**
     * Emits one `richter:phase` timing event and returns the next phase's start timestamp — or,
     * when nobody is listening, does nothing and hands the same (unused) timestamp straight back.
     * Centralised so build()'s six call sites share one branch instead of each carrying their own.
     *
     * @param  (callable(string, array<string, mixed>): void)|null  $onProgress
     * @param  array<string, int|string>  $extra  phase-specific detail, for a phase whose seconds
     *   alone don't explain it — a counter, or which of several paths the phase took
     */
    private function emitPhase(?callable $onProgress, string $phase, float $phaseStart, array $extra = []): float
    {
        if ($onProgress === null) {
            return $phaseStart;
        }

        $onProgress('richter:phase', ['phase' => $phase, 'seconds' => (hrtime(true) - $phaseStart) / 1e9, ...$extra]);

        return (float) hrtime(true);
    }

    /**
     * One parse + name-resolution + node collection per app file, shared by every AST-walking
     * tracer ({@see TracerNodeCollector}). The tracers' own `edgesForSource()` fronts
     * (parse-per-call) stay for tests and single-file use.
     *
     * Also retains the resolved ASTs of the entry-point-root files plus EventServiceProvider.php —
     * the bounded subset {@see EntryPointTracer::trace()} would otherwise re-parse itself — keyed by
     * absolute path. Only that subset is kept: retaining every AST would trade the parse win for a
     * memory blow-up on large apps.
     *
     * Two independent counts, per plan 036: `unparseableFiles` (S1 — a file the parser could not
     * read at all; unknown content could hide any edge, so this stays a GLOBAL determinability
     * blocker) and `unresolvedDispatchSites` (S2 — a bus dispatch whose target could not be resolved
     * statically; the target is still bounded to "a dispatchable", so this is change-scopeable).
     * Conflating the two (as pre-036 code did) would make an unrelated unparseable file's taint
     * masquerade as a scopeable dispatch signal — see plan 036 "Why v1 was unsound".
     *
     * @return array{edges: list<array{source: string, target: string, type: string}>, unparseableFiles: int, unresolvedDispatchSites: list<array{file: string, line: int, dispatcher: string}>, entryPointAsts: array<string, list<Node\Stmt>>, inheritance: array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>, abstract?: array<string, list<string>>}>, declares: array<string, list<array{source: string, target: string, type: string}>>, routeUrlHelpers: array<string, list<string>>}
     */
    private function consolidatedTracerEdges(string $projectRoot, EntryPointTracer $entryPointTracer, ProviderBindings $providerBindings): array
    {
        $dispatchTracer = new DispatchEdgeTracer(RichterConfig::dispatchHelpers());
        $policyTracer = new PolicyEdgeTracer();
        $referenceTracer = new ReferenceEdgeTracer();
        $staticCallTracer = new StaticCallEdgeTracer();
        $instanceCallTracer = new InstanceCallEdgeTracer();
        // Handlers registered on a model from another class (a provider's `boot()`). Collected across
        // the loop: a handler registered through a variable receiver applies to subclasses in other files.
        $modelEventTracer = new ModelEventTracer();
        // CHA (plan cha-wire): accumulates class-likes across the whole loop below and flushes its
        // ancestor→override edges once after it — the inverse subclass/implementor map spans files.
        $hierarchyTracer = new ClassHierarchyTracer();
        // Constant/enum-case member references (plan cref-wire): same accumulate-then-flush shape —
        // reads resolve to the constant's declaring class, which needs the full hierarchy.
        $constantTracer = new ConstantReferenceTracer();
        // Facade → concrete resolution: likewise cross-file, and it reads the static-call edges the
        // loop below emits, so it can only run once all of them exist. The container keys let it
        // resolve a `return 'reports';` accessor as well as a `::class` one.
        $facadeTracer = new FacadeEdgeTracer($providerBindings->keys);
        // Which model each relation method returns. Cross-file like the tracers above — a model, the
        // trait it uses and the code that traverses it are different files — so it accumulates here
        // and answers once the loop below has collected every class-like.
        $relationIndex = new RelationIndex();
        // What runs when a model loads, for the same cross-file reason.
        $hydrationSurface = new HydrationSurface();
        // The methods the router calls to bind a model to a route action, for the same reason.
        $routeBindingSurface = new RouteBindingSurface();
        // Bodies that walk a relation (`$this->post->author`). Cross-file for the same reason: the
        // hops resolve against the index above, which only answers once the loop has finished.
        $traversalTracer = new RelationTraversalTracer();
        // Calls on a value whose class is stated elsewhere: a parameter, a property, another call.
        // The types span files, so it answers after the loop.
        $typedCallTracer = new TypedCallTracer();
        // config/*.php scanned once up front: the registries are the same for every app file, and a
        // per-file rescan of the config directory would be the tracer's whole cost.
        $configTracer = new ConfigRegistryTracer($projectRoot);
        // Renders a class writes out by name — the lane that places a Livewire/Filament view, whose
        // component Brain's route-anchored walk never reaches.
        $viewTracer = new ViewRenderTracer($projectRoot);
        // The Livewire components a view embeds. The methods that name a component by `::class` are
        // collected across files, for a view that picks its component at runtime.
        $livewireTracer = new LivewireEmbedTracer();
        $mcpTracer = new McpServerTracer();
        // Methods that return a named route's URL, which a test calls instead of naming the route.
        // Every file counts: a name is kept only when no other app method declares it.
        $urlHelpers = new RouteUrlHelpers();

        // The paths whose ASTs trace() consumes: files under the tracer's own roots.
        $retainPrefixes = array_map(
            static fn (string $root): string => "{$projectRoot}/app/{$root}/",
            $entryPointTracer->roots(),
        );

        $edges = [];
        $entryPointAsts = [];
        $declaresByFqcn = [];
        $unparseableFiles = 0;
        $unresolvedDispatchSites = [];
        $dispatchFamilies = [];
        $parameterDispatches = new ParameterDispatches();

        foreach (AppFiles::phpClasses($projectRoot . '/app', $projectRoot) as $class) {
            $source = (string) file_get_contents($class['path']);
            // The bucket collector rides along with name resolution rather than walking the tree
            // again after it — same nodes, one descent.
            $collector = new TracerNodeCollector();
            $ast = AppFiles::parseResolved($source, $collector);

            if ($ast === null) {
                // A file the graph cannot read has no edges of its own and could reach anything —
                // "could-be-anything" taint (S1). Unlike S2 below, its unknown target is NOT bounded
                // to a dispatchable, so this can never be scoped to a change — it stays global.
                ++$unparseableFiles;

                continue;
            }

            if (array_any($retainPrefixes, static fn (string $prefix): bool => str_starts_with($class['path'], $prefix))) {
                $entryPointAsts[$class['path']] = $ast;
            }

            // The declares edges this file's classes contribute, derived from the AST already in
            // hand. {@see memberDeclarationEdges()} would otherwise re-read and re-parse every one
            // of these files a second time, after this loop has just parsed them all.
            $declaresByFqcn[$class['fqcn']] = $this->declaredMemberEdgesFrom($collector->classLikes, $class['fqcn']);
            $hierarchyTracer->collect($collector->classLikes);
            $constantTracer->collect($collector->classLikes);
            $facadeTracer->collect($collector->classLikes);
            $relationIndex->collect($collector->classLikes);
            $hydrationSurface->collect($collector->classLikes);
            $routeBindingSurface->collect($collector->classLikes);
            $traversalTracer->collect($collector->classLikes, $collector->uses);
            $typedCallTracer->collect($collector->classLikes, $collector->uses);

            // Dispatchers → jobs incl. configured custom helpers + the unresolved-dispatch signal
            // (a variable dispatch must make a job read "unknown", not "none"). The target is
            // bounded to "a dispatchable" (S2), so unlike S1 above this IS change-scopeable.
            $dispatch = $dispatchTracer->mayMatch($source)
                ? $dispatchTracer->edgesForMethods($collector->classMethods, $class['fqcn'], $collector->classLikes)
                : ['edges' => [], 'unresolvedSites' => [], 'families' => [], 'parameterDispatches' => []];

            // The tracer knows the dispatching member and the line; only this loop knows the file, so
            // it stamps the project-relative path the reports print everywhere else.
            $relativePath = substr($class['path'], strlen($projectRoot) + 1);

            foreach ($dispatch['unresolvedSites'] as $site) {
                $unresolvedDispatchSites[] = ['file' => $relativePath, ...$site];
            }

            foreach ($dispatch['families'] as $family) {
                $dispatchFamilies[] = ['file' => $relativePath, ...$family];
            }

            $parameterDispatches->collect($collector->classLikes, $class['path'], $relativePath, $dispatch['parameterDispatches']);

            array_push($edges, ...$dispatch['edges']);
            // Four tracers ask their own question of the raw source before walking it. Each gate is a
            // strict superset of what its matcher can fire on (see the `mayMatch` docblocks), so this
            // skips work rather than results — most app files reference no policy, register no model
            // event, read no config and render no view, and the walks over them were the tracers'
            // whole cost on those files.
            if (PolicyEdgeTracer::mayMatch($source)) {
                array_push($edges, ...$policyTracer->edgesForMethods($collector->classMethods, $class['fqcn']));
            }

            array_push($edges, ...$referenceTracer->edgesForNodes($collector->classMethods, $collector->traitUses, $class['fqcn']));
            array_push($edges, ...$entryPointTracer->interfaceEdgesForClassLikes($collector->classLikes, $class['fqcn']));
            array_push($edges, ...$staticCallTracer->edgesForClassLikes($collector->classLikes));
            array_push($edges, ...$instanceCallTracer->edgesForClassLikes($collector->classLikes));
            if (ModelEventTracer::mayMatch($source)) {
                $modelEventTracer->collect($collector->classLikes);
            }

            if (ConfigRegistryTracer::mayMatch($source)) {
                array_push($edges, ...$configTracer->edgesForClassLikes($collector->classLikes));
            }

            if (ViewRenderTracer::mayMatch($source)) {
                array_push($edges, ...$viewTracer->edgesForClassLikes($collector->classLikes));
            }

            if (str_contains($source, '::class')) {
                $livewireTracer->collect($collector->classMethods);
            }

            $mcpTracer->collect($collector->classLikes);

            $urlHelpers->collect($collector->classMethods);
        }

        // CHA override edges (ancestor::m → concrete::m). Emitted once here, after every file's
        // class-likes have been collected, because the subclass/implementor map is cross-file.
        array_push($edges, ...$hierarchyTracer->overrideEdges());

        // A dispatched factory call runs a job that the called method returns. The methods and the
        // jobs span files, so they are read here, where every class is collected.
        $families = DispatchFamilies::expand($dispatchFamilies, $hierarchyTracer, $typedCallTracer->returnedClasses($relationIndex, $hierarchyTracer));
        array_push($edges, ...$families['edges']);
        array_push($unresolvedDispatchSites, ...$families['unresolvedSites']);

        // A dispatched parameter is filled by the callers of its method, which span files too, so it
        // is read here for the same reason.
        $passedOn = $parameterDispatches->resolve();
        array_push($edges, ...$passedOn['edges']);
        array_push($unresolvedDispatchSites, ...$passedOn['unresolvedSites']);

        // Constant/enum-case member nodes + reader edges — likewise flushed after the loop, because
        // declaring-class resolution spans files.
        array_push($edges, ...$constantTracer->edges());

        // Facade members onto the concretes their accessors name. Reads the static-call edges above,
        // so it goes last: a call through a facade is drawn to the facade, and this is the hop that
        // carries it to the code that runs.
        array_push($edges, ...$facadeTracer->resolutionEdges($edges));

        // The segments of a dotted eager-load path after the first, which need the relation index
        // complete. Appended rather than emitted in the loop, so the first-segment edges above keep
        // the position they have always had.
        array_push($edges, ...$referenceTracer->tailEdges($relationIndex));

        // Relations walked in a body, resolved hop by hop against the same index.
        array_push($edges, ...$traversalTracer->edges($relationIndex));

        // Calls on typed values, and a marker for each call that writes a model or checks an ability.
        $typedCallEdges = ModelWrites::withSubclasses($typedCallTracer->edges($relationIndex, $hydrationSurface), $hierarchyTracer->inheritanceMap());
        array_push($edges, ...$typedCallEdges);
        array_push($edges, ...$typedCallTracer->abilityMarkers($relationIndex));

        // Each relation method to the model it returns, so a change to that model reaches the code
        // that traverses or eager-loads the relation instead of stopping at the model class node.
        $relationEdges = $relationIndex->modelEdges();
        array_push($edges, ...$relationEdges);

        // A model's cast classes, and each relation method to the code that runs when it loads the
        // model: test selection walks these instead of `relation-to-model`.
        array_push($edges, ...$hydrationSurface->edges($relationEdges));

        // Each method that takes a model to the methods the router calls to bind it.
        array_push($edges, ...$routeBindingSurface->edges());

        // The app code a model factory runs, which test code reaches through `X::factory()`.
        $factoryEdges = new ModelFactoryTracer($projectRoot)->edges($hydrationSurface, array_keys($hierarchyTracer->inheritanceMap()));
        array_push($edges, ...$factoryEdges);

        // The handlers a class registers on a model, from the model and from its factory. A handler
        // registered through a variable receiver applies to the subclasses of its parameter type,
        // which span files.
        $modelEventEdges = $modelEventTracer->edges($hierarchyTracer->inheritanceMap());
        array_push($edges, ...$modelEventEdges, ...ModelEventTracer::factoryEdges($modelEventEdges, $factoryEdges));

        // What a method that writes a model runs. The observers follow in build(), from Brain's edges.
        array_push($edges, ...ModelWrites::edges($typedCallEdges, $modelEventEdges, $hydrationSurface));

        // A view to the Livewire components it embeds. Needs every app class collected, to tell a
        // component from another class a method names.
        array_push($edges, ...$livewireTracer->edges($projectRoot, $hierarchyTracer->inheritanceMap()));

        // An MCP server is registered in a route file and lists its tools on the class, so the two
        // are joined here, where every class is collected.
        array_push($edges, ...$mcpTracer->edges($projectRoot, $hierarchyTracer->inheritanceMap()));

        // Sorted before it leaves the branch: a report that names sites must not reorder between
        // runs, and the cached payload has to be byte-stable or the fingerprint starts flapping.
        // Deduplicated: a statement can be recorded by the tracer and again by the fan-out, or twice by
        // the fan-out. It is one place to look.
        $unresolvedDispatchSites = array_values(array_unique($unresolvedDispatchSites, SORT_REGULAR));
        usort(
            $unresolvedDispatchSites,
            static fn (array $a, array $b): int => [$a['file'], $a['line'], $a['dispatcher']] <=> [$b['file'], $b['line'], $b['dispatcher']],
        );

        return [
            'edges' => AppFiles::dedupeEdges($edges, byType: true),
            'unparseableFiles' => $unparseableFiles,
            'unresolvedDispatchSites' => $unresolvedDispatchSites,
            'entryPointAsts' => $entryPointAsts,
            // Carried out rather than consumed here: the inherited-method pass is edge-set-driven and
            // the full set only exists in build(), after Brain's branch merges in — a controller that
            // INHERITS its action reaches its member node through Brain, not through this branch.
            'inheritance' => $hierarchyTracer->inheritanceMap(),
            'declares' => $declaresByFqcn,
            'routeUrlHelpers' => $urlHelpers->helpers(),
        ];
    }

    /**
     * Alias-registered route middleware (`'auth' => Authenticate::class` in the Kernel) reaches the
     * graph as a `middleware::auth` node that no FQCN seed can join — a changed middleware then
     * self-lists instead of reaching the routes it guards. Rewriting the alias node onto the FQCN
     * joins the chain. Group aliases (`web`, `api`) are deliberately NOT expanded: mapping a global
     * group onto every stack class would flood each of its middleware with every route as an entry
     * point — the self-listing already communicates "runs on every request".
     *
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @param  array<string, string>  $aliasToFqcn
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function resolveMiddlewareAliases(array $edges, array $aliasToFqcn): array
    {
        $resolve = self::middlewareAliasResolver($aliasToFqcn);

        return array_map(static fn (array $edge): array => [
            'source' => $resolve($edge['source']),
            'target' => $resolve($edge['target']),
            'type' => $edge['type'],
        ], $edges);
    }

    /**
     * @param  array<string, string>  $aliasToFqcn
     * @return Closure(string):string
     */
    private static function middlewareAliasResolver(array $aliasToFqcn): Closure
    {
        return static function (string $node) use ($aliasToFqcn): string {
            // `middleware::throttle:api` carries parameters — the alias is the part before the colon.
            if (preg_match('/^middleware::([\w.\-]+)(?::.*)?$/', $node, $matches) !== 1) {
                return $node;
            }

            return $aliasToFqcn[$matches[1]] ?? $node;
        };
    }

    /**
     * For every class the graph references at class level (`new Job(...)`, `$user->can(Policy::X)`),
     * parse the class and declare its methods as member nodes. Callers land on the class node while a
     * changed method seeds its member node — without these edges the two never join, so a change to
     * e.g. a policy method falsely reads as unplaceable. Scoped to classes with actual reach: a class
     * no edge references stays out, so genuine coverage gaps still read UNRESOLVED, not "no impact".
     * Complements {@see declaresEdges}, which covers member nodes that appear in edges without their
     * class ever being referenced class-level — the overlap between the two is deduped downstream.
     *
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @param  array<string, list<array{source: string, target: string, type: string}>>  $parsed  the
     *   declares edges the tracer branch already derived, keyed by FQCN — a lookup here rather than a
     *   second parse of every app class file
     * @return list<array{source: string, target: string, type: string}>
     */
    private function memberDeclarationEdges(array $edges, string $projectRoot, array $parsed): array
    {
        $declares = [];

        foreach ($edges as $edge) {
            foreach ([$edge['source'], $edge['target']] as $node) {
                if (! AppNamespace::isAppClass($node)) {
                    continue;
                }

                if (isset($declares[$node])) {
                    continue;
                }

                if (isset($parsed[$node])) {
                    $declares[$node] = $parsed[$node];

                    continue;
                }

                // Not a file the tracer branch walked — an app-namespaced id whose file lives outside
                // `app/`, or one it could not parse. Reading it here keeps the fallback honest rather
                // than silently dropping a class's members.
                $file = $projectRoot . '/app/' . AppNamespace::relativePath($node) . '.php';
                $declares[$node] = is_file($file)
                    ? self::declaredMemberEdges((string) file_get_contents($file), $node)
                    : [];
            }
        }

        $memberEdges = array_values($declares);

        return $memberEdges === [] ? [] : array_merge(...$memberEdges);
    }

    /**
     * {@see declaredMemberEdges()} against class-likes already parsed, instead of source that would
     * have to be parsed again. Same contract deliberately, including the quirk it inherits from
     * {@see MemberResolver::resolve()}: every class-like in the file contributes, all attributed to
     * the file's own FQCN, so a second class in one file lends its methods to the first.
     *
     * @param  list<ClassLike>  $classLikes
     * @return list<array{source: string, target: string, type: string}>
     */
    private function declaredMemberEdgesFrom(array $classLikes, string $fqcn): array
    {
        $edges = [];

        foreach ($classLikes as $classLike) {
            foreach ($classLike->getMethods() as $method) {
                $edges[] = ['source' => $fqcn, 'target' => $fqcn . '::' . $method->name->toString(), 'type' => 'declares'];
            }
        }

        return $edges;
    }

    /**
     * Rewrite the under-qualified controller ids Brain emits for a string-form route action onto the
     * FQCN scheme the seeds use, so such a controller joins its route chain instead of reading
     * UNRESOLVED. Two shapes arrive, and both come from `'FooController@bar'` rather than
     * `[FooController::class, 'bar']`:
     *
     * - a short id (`action::SocialAuthController::login`), where Brain resolved no namespace at all;
     * - a partially qualified one (`Post\ReviewController`), where a `->namespace('Post')` group was
     *   applied without the root the provider adds. It is FQCN-shaped, so it survives
     *   {@see NodeNormalizer::canonicalId()} as a node of its own — a phantom beside the real class,
     *   reached from the route while every code edge hangs off the class the route never reaches.
     *   Nothing reads as broken: both nodes exist, and the chain between them is simply cut.
     *
     * A candidate must be unambiguous either way, and for the partial shape it must extend the id on
     * a namespace boundary. An id that already names a controller is left alone outright: a deeper
     * class can nest another's whole path, so the boundary test alone would move a route off the
     * class it had correctly reached. What it cannot rule out is a non-controller class that is a
     * namespace-suffix of exactly one controller — the map holds controllers only, so there is
     * nothing here to recognise it by.
     *
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @param  array<string, list<string>>  $basenameToFqcns
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function resolveShortControllerIds(array $edges, array $basenameToFqcns): array
    {
        $resolve = self::shortControllerIdResolver($basenameToFqcns);

        return array_map(static fn (array $edge): array => [
            'source' => $resolve($edge['source']),
            'target' => $resolve($edge['target']),
            'type' => $edge['type'],
        ], $edges);
    }

    /**
     * @param  array<string, list<string>>  $basenameToFqcns
     * @return Closure(string):string
     */
    private static function shortControllerIdResolver(array $basenameToFqcns): Closure
    {
        return static function (string $node) use ($basenameToFqcns): string {
            if (preg_match('/^(?:(?:controller|action)::([A-Za-z_]\w*)|([A-Za-z_]\w*(?:\\\\[A-Za-z_]\w*)+))(?:::(\w+))?$/', $node, $matches) !== 1) {
                return $node;
            }

            $partial = $matches[2] ?? '';
            $basename = $partial === '' ? ($matches[1] ?? '') : substr($partial, (int) strrpos($partial, '\\') + 1);
            $candidates = $basenameToFqcns[$basename] ?? [];

            // The partial shape narrows on the namespace it did carry, so a duplicated basename still
            // resolves when only one of its candidates ends that way — which is the common case, since
            // the missing part is a shared root and the part that survived is what tells them apart.
            if ($partial !== '') {
                // An id already naming a controller is resolved, and a deeper class can still nest its
                // whole path (`…\Api\App\Http\Controllers\PostController`): without this, the suffix
                // filter would move a route off the class it correctly reached.
                if (in_array($partial, $candidates, true)) {
                    return $node;
                }

                $candidates = array_values(array_filter(
                    $candidates,
                    static fn (string $candidate): bool => str_ends_with($candidate, '\\' . $partial),
                ));
            }

            if (count($candidates) !== 1) {
                return $node;
            }

            $method = $matches[3] ?? null;

            // A short id can also denote a routed class Brain failed to resolve *outside* the map
            // (a vendor controller sharing the basename) — requiring the method to actually exist on
            // the candidate stops grafting a foreign route chain onto the wrong class.
            if ($method !== null && ! method_exists($candidates[0], $method)) {
                return $node;
            }

            return $candidates[0] . ($method !== null ? "::{$method}" : '');
        };
    }

    /** @return array<string, list<string>> controller class basename → candidate FQCNs */
    private function controllerBasenames(string $projectRoot): array
    {
        $map = [];

        foreach (AppFiles::phpClasses($projectRoot . '/app/Http/Controllers', $projectRoot) as $class) {
            $basename = substr($class['fqcn'], (int) strrpos($class['fqcn'], '\\') + 1);
            $map[$basename][] = $class['fqcn'];
        }

        return $map;
    }

    /**
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function declaredMemberEdges(string $source, string $fqcn): array
    {
        $resolved = MemberResolver::resolve($source);
        $edges = [];

        foreach ($resolved['members'] as $member) {
            if ($member['kind'] === MemberChange::KIND_METHOD) {
                $edges[] = ['source' => $fqcn, 'target' => "{$fqcn}::{$member['name']}", 'type' => 'declares'];
            }
        }

        return $edges;
    }

    /**
     * Link every member node to its declaring class (`App\X → App\X::method`). Callers mostly
     * reference the class node (`new Job(...)`, `$user->can(Policy::ABILITY, …)`) while a changed
     * method seeds its member node — without this edge, `callersOf` a changed member walks past its
     * own class's callers and the change falsely reads as unreached. Excluded from risk counting in
     * {@see ImpactAnalyzer} (declaration is association, not invocation).
     *
     * A model's factory node (`X::factory`) gets none. The model does not declare it, and a climb to
     * `X` would carry a factory's reach on to every caller of the model.
     *
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function declaresEdges(array $edges): array
    {
        $declares = [];
        $seen = ModelFactoryTracer::factoryNodes($edges);

        foreach ($edges as $edge) {
            foreach ([$edge['source'], $edge['target']] as $node) {
                // A node id recurs across many edges, and its declaring class is a pure function of
                // the id — resolve each distinct id once instead of once per occurrence.
                if (isset($seen[$node])) {
                    continue;
                }

                $seen[$node] = true;
                $declaringClass = AppNamespace::declaringClassOf($node);

                if ($declaringClass !== null) {
                    $declares[$node] = ['source' => $declaringClass, 'target' => $node, 'type' => 'declares'];
                }
            }
        }

        return array_values($declares);
    }
}
