<?php declare(strict_types=1);

namespace SanderMuller\Richter\Graph;

use Composer\InstalledVersions;
use Illuminate\Support\Facades\File;
use LaraMint\LaravelBrain\Graph\Graph as BrainGraph;
use OutOfBoundsException;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\RichterConfig;
use SanderMuller\Richter\Support\ScopedRebuild;
use SanderMuller\Richter\Support\ScopedRebuildDecision;
use SanderMuller\Richter\Support\Types\ReturnedClasses;
use SanderMuller\Richter\Tracers\BladeComponentTracer;
use SanderMuller\Richter\Tracers\ConfigRegistryTracer;
use SanderMuller\Richter\Tracers\ModelEventTracer;
use SanderMuller\Richter\Tracers\ModelFactoryTracer;
use SanderMuller\Richter\Tracers\ModelWrites;
use SanderMuller\Richter\Tracers\TypedCallTracer;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * Serves the {@see CodeGraph} from a fingerprinted on-disk cache, rebuilding through
 * {@see CodeGraphBuilder} only when an input changed. The fingerprint content-hashes everything the
 * build reads — `app/`, `routes/`, `resources/views`, `config/`, the richter and laravel-brain config, the
 * registered Blade components, the package versions — so a hit can only serve the graph those exact inputs produce; staleness is
 * designed out rather than expired out. A corrupt or mismatched cache file reads as a miss, and a
 * failed write is ignored: the cache is an optimisation and must never break or pollute a report
 * (JSON mode owns stdout). Registered as a singleton so one MCP session also reuses the parsed
 * graph in memory across tool calls.
 */
final class GraphCache
{
    /**
     * Bump on any change to the build pipeline that {@see fingerprint()}'s inputs cannot see.
     * 3 → 4 (plan 036): {@see CodeGraph::toArray()} gained the `hasUnparseableFiles` key. Adding a
     * key to the payload is invisible to the fingerprint's other inputs, so without this bump a
     * stale pre-split cache entry (written by the old combined-flag code) would be served to the
     * new code and revive with `hasUnparseableFiles` silently defaulted — under-selection.
     * 4 → 5 (plan cha-wire): the graph gained CHA `override` edges (ancestor→concrete), which change
     * the edge set for identical file inputs the fingerprint already hashes; a stale pre-CHA entry
     * would be served to CHA-aware code and miss the added reach — under-selection.
     * 5 → 6 (plan cref-wire): the graph gained constant/enum-case member nodes + `references-constant`
     * and `declares` edges for them — same reasoning; a stale pre-cref entry would miss them.
     * 6 → 7: the dispatch tracer stopped emitting `action-to-job` edges for a bare instantiation of a
     * class that matches the dispatch predicate only via handle()/__invoke() (a plain value object) —
     * the edge set shrinks for identical file inputs, so a stale pre-fix entry would serve those
     * phantom edges (over-selection) to the fixed code.
     * 7 → 8: the graph gained `static-call` edges (a class reached only through `Foo::bar()` had no
     * node at all) and `inherits` edges (a method inherited without overriding was disconnected from
     * the subclass its callers go through). Both grow the edge set for identical file inputs, so a
     * stale pre-change entry would be served to the new code and miss the added reach — under-selection.
     * 8 → 9: the second-hop walk reads the bodies of statically-called methods, which only ever ADDS
     * edges (and, through them, inherited-method edges) for identical file inputs — so a stale
     * pre-change entry under-selects in exactly the same way.
     * 9 → 10: the `$listen` reader moved upstream, so `event-listener` edges left the graph and
     * Brain's `action-to-listener` took their place. The brain version in the fingerprint already
     * invalidates every entry for THIS change; the bump is for the general case, since a
     * richter-only graph change would not — `InstalledVersions` reports a dev checkout as
     * `dev-main`, unchanged across richter's own edits.
     * 10 → 11: the graph gained `facade-resolves-to` edges, carrying a call through an application
     * facade on to the class the accessor names — an addition to the edge set for identical file
     * inputs, so a stale pre-change entry served to the new code under-selects.
     * 11 → 12: the graph gained `config-registry` edges, linking a `config('x…')` lookup to the app
     * classes `config/x.php` names — the same under-selection if a stale entry were served. That
     * lane also made `config/*.php` a build input, so {@see inputFiles()} now hashes it; before this
     * release nothing the build read lived there.
     * 12 → 13: two changes to the same entry set. `config-registry` now looks a fully literal key up
     * in the config file and draws only what that key's value names, instead of the whole file's
     * class list — this one REMOVES edges, so the staleness direction reverses: a 12 entry served to
     * this code over-reports, a routine scalar read fanning out into every class its config file
     * happens to name. The graph also gained `action-to-view` edges from a `view('name')` call in a
     * class no route reaches, which adds edges and under-selects from a stale entry as usual.
     * 13 → 14: `static-call` stopped using an anonymous class as an edge source. A stale entry still
     * carries edges out of `Class::method` ids invented for those classes — members that need not
     * exist — and does not carry the same calls under the method that actually builds them, so both
     * directions are wrong until the graph is rebuilt.
     * 14 → 15: two additions, both edges a stale entry lacks. A partially qualified controller id —
     * what a `'FooController@bar'` route action under a `->namespace()` group resolves to — is now
     * rewritten onto the class it names, joining a route chain that used to end on a phantom beside
     * the real class. And `action-to-view` is now also drawn from a `protected static string $view`
     * declaration, for the page components that render through a base class rather than a call.
     * 15 → 16: the payload's `hasUnresolvedDispatches` bool became `unresolvedDispatchSites`, a list
     * naming each unfollowable dispatch. A 15 entry has no such key, so it would revive as an empty
     * list — reading as "no unfollowable dispatch" on a graph that has one, which drops the taint and
     * under-selects. The bump is what stops that entry from ever being served.
     * 16 → 17: the dispatch tracer stopped recording two shapes as unfollowable — a string-literal
     * argument to `$this->dispatch()` (a Livewire component event, never a job) and an inline
     * closure (whose body the tracers already read). Both SHRINK `unresolvedDispatchSites` for
     * identical file inputs, so a 16 entry keeps sites the current code would not record — and
     * since that list is what taints a test selection, the very block this release removes would
     * survive the upgrade until some unrelated input happened to change.
     * 17 → 18: the same list moves again. `$this->dispatch(self::SOME_EVENT)` naming a string constant
     * the dispatching class declares is now read the way a bare literal already was, which REMOVES
     * those sites. A 17 entry therefore keeps sites this code does not record, and the block the
     * previous version's fix was meant to lift survives the upgrade — the same failure 16 → 17
     * existed for.
     * 18 → 19: two more moves to the same list. A job constructed in the dispatching method and
     * dispatched through that variable stops being recorded — the edge for it was always there, so the
     * site never hid anything — which SHRINKS the list; and `dispatch(SomeJob::for($x))` now draws an
     * `action-to-job` edge from its receiver, which GROWS the edge set. A 18 entry is stale in both
     * directions: sites blocking a selection that should run, and missing reach into a job named by a
     * static call.
     * 19 → 20: the graph gained `constructs` edges — `new SomeClass(...)` inside a method links the
     * building member to `SomeClass::__construct`. Purely additive for identical file inputs, so a 19
     * entry served to this code lacks that reach and under-selects, the same direction every addition
     * to the edge set has.
     * 20 → 21: a facade whose `getFacadeAccessor()` returns a container key now resolves through the
     * bindings registered in `app/Providers`, so the graph gains `facade-resolves-to` edges it drew
     * nothing for before. Additive for identical file inputs, so a 20 entry under-reports reach
     * through such a facade.
     * 21 → 22: relations gained `loads-relation` edges for traversals and for the tail of a dotted
     * eager-load path, and `relation-to-model` edges from each relation method to the model it
     * returns. Additive again, so a 21 entry under-reports every relation the app reads rather than
     * declares.
     * 22 → 23: a relation traversal now starts from any root the source types — a model-returning
     * static, a `@var` docblock, a local bound to one of those — where only `$this` and a typed
     * property or parameter worked before, so the graph gains `loads-relation` edges for chains it
     * drew nothing for. Additive for identical file inputs, so a 22 entry under-reports them.
     * 23 → 24: `$this->method()` draws an `instance-call` edge, where an instance call drew nothing
     * at all before — Brain covers only its route-anchored lanes, so for every class a route does not
     * reach the call was invisible. Additive again, and the widest of these bumps: a 23 entry
     * under-reports the caller of every method a class calls on itself.
     * 24 → 25: a config registry read whose key cannot be enumerated draws `config-registry-fanout`
     * rather than `config-registry`, so a surface behind it reads as context instead of as a caller.
     * Not additive — an edge changed type — so a 24 entry would classify those surfaces the old way.
     * 25 → 26: a batch built by mapping a collection resolves when the collection is bound to a local
     * above the dispatch, where only a chain written out at the dispatch site did before. That drops
     * unresolved-dispatch sites a 25 entry still carries, and one such site holds every
     * `richter:affected-tests` run at "could not be determined".
     * 26 → 27: Brain 2.7 moved the listener link. It ran from the event's `__construct` under the
     * `action-to-listener` type and now runs from the event CLASS under `event-to-listener`, so the
     * edge set changes shape for identical file inputs rather than growing or shrinking. A 26 entry
     * carries the old source and type, and a walk that matches on either reads the wrong answer in
     * both directions. The brain version in the fingerprint already invalidates every entry for THIS
     * change; the bump is for the general case, as the 9 → 10 note explains.
     * 27 → 28: a spread element in a dispatched array literal (`[...new SomeJob()]`, `[...$job]`) is an
     * unresolved-dispatch site, as it already was in an accumulated array. A 27 entry lacks those sites,
     * so it reads such a dispatch as resolved. In the same release, an accumulated array that appends a
     * `new` of a class that is no dispatch target stops being a site, as the inline literal already was.
     * 28 → 29: a dispatched factory call with an app return type (`SomeJob::for()`, `$this->resolve()`,
     * `SomeEnum::Case->job()`) resolves and fans out `action-to-job` edges to every concrete dispatch
     * target under that type. A collection mapped into a job class with `mapInto()` resolves, and a
     * local bound in a top-level `try` body counts as bound. A 28 entry still carries those sites.
     * 29 → 30: a parameter typed as an app form request, or with a contextual attribute that names an
     * app class (`#[Give(SomeService::class)]`), draws a `references` edge from the method to that
     * class. A 29 entry lacks it, so a change to the request's `rules()` reaches no caller.
     * The same version adds an `instance-call` edge for a call on a new instance
     * (`new Formatter()->format()`), and a `loads-relation` edge for a relation read off an own method
     * that declares a model return type (`$this->post()->author`). A 29 entry lacks both.
     *
     * 30 → 31: a call on a model a relation loaded (`$post->author->notify()`, or the value of
     * `foreach ($post->comments as $comment)`) draws an `instance-call` edge, and so does a scope on a
     * relation's query builder (`$post->comments()->published()` to `Comment::scopePublished`). A 30
     * entry lacks both.
     *
     * 31 → 32: a model's `casts()` draws a `casts` edge to each app cast class it names, and a relation
     * method draws a `hydrates` edge to the code that runs when it loads the model (casts, accessors,
     * boot hooks, observers). A 31 entry lacks both, so a change to a cast class reaches nothing.
     * The same version draws an `inherits` edge from a using class's member to the trait method that
     * runs (`Status::sorted` to `SortsCases::sorted`). A 31 entry lacks it. It also draws a `hook`
     * edge from a class's `__construct` to each method that package code calls on it (a global
     * scope's `apply()`). A 31 entry lacks that too. And it draws a `factory` edge from `X::factory`
     * to the app code that model factory runs. A 31 entry lacks that as well, and the
     * `livewire-embed` edge from a Blade view to the Livewire components it embeds. The payload
     * also carries `routeUrlHelpers`, which a 31 entry lacks.
     *
     * 32 → 33: a closure wrapped in `CallQueuedClosure::create()` is read as the queued closure it
     * is, and a dispatch of a non-public method's own parameter is followed to the callers that fill
     * it (`Bus::batch($jobs)` in a helper). A 32 entry still lists both as unfollowable sites and
     * lacks the `action-to-job` edges the second one draws. The same version draws the `mcp-*` edges
     * of a `laravel/mcp` server: its route to its `mcp::` node, and that node to each tool, resource
     * and prompt. A 32 entry lacks them, so a tool reaches no entry point.
     *
     * 33 → 34: a `command-handler` edge from each console command node to its class's `handle`. A
     * 33 entry lacks it, so a change to `handle()` reaches no command node.
     *
     * 34 → 35: a `binds-route-model` edge from each method with a parameter typed as an app model to
     * that model's route-binding methods. A 34 entry lacks it, so a change to `getRouteKeyName()`
     * reaches no route that binds the model.
     *
     * 35 → 36: `override` edges for trait methods. An ancestor method links to the trait method that
     * replaces it in a using class. A method that replaces one the ancestor has from a trait gets an
     * edge from the ancestor and from that trait's method. A 35 entry lacks them, so a caller typed as
     * the ancestor reaches no trait method.
     *
     * 36 → 37: `override` edges matched by method name in any case, from a trait's abstract declaration
     * to each body that implements it in the using class or its ancestors or descendants, `inherits`
     * edges that follow `insteadof` and `as`, `instance-call` edges to a trait alias, and edges from a
     * called class member that a trait gives only as abstract, to its declarations and to the bodies
     * below. A 36 entry lacks them, so a call a trait makes to its abstract method reaches no body.
     *
     * 37 → 38: a first-class callable on `$this` or on a new instance (`$this->load(...)`) draws an
     * `instance-call` edge, as a call inside a closure already did. A 37 entry lacks it, so a method
     * that only such a callable names reads as reached by no call, and a change to it seeds every
     * node its file defines. The same version adds the `model-event` edges of
     * {@see ModelEventTracer}: a 37 entry lacks them, so a change to code that a provider's model event
     * handler calls selects no test that saves the model. It also follows a dispatch through a call that
     * sets how the job is queued (`$job->delay(5)`) and through a capture by value: a 37 entry lists
     * those as unfollowable. It also adds the `instance-call` edges of {@see TypedCallTracer} and the
     * `model-write` edges of {@see ModelWrites}, and links a relation only to the `retrieved` method of
     * an observer: a 37 entry lacks the calls on typed values, and links a relation to each observer.
     * A dispatched factory call links the jobs that the called method returns ({@see ReturnedClasses}):
     * a 37 entry links every job under its declared type.
     *
     * 38 → 39: the payload carries `parentClasses`, which a 38 entry lacks, so a test that imports only
     * a child of a changed class is not selected. The same version links a model's factory node to the
     * methods that a package trait calls back: a 38 entry lacks those edges, so a test that creates the
     * model through the factory of another model is not selected.
     *
     * 39 → 40: app code that saves a model links to those package callbacks too. A 39 entry lacks the
     * edges, so a test that only runs such code is not selected.
     *
     * 40 → 41: a job sent through the bus or the queue as an object or a facade (`$bus->dispatch($job)`,
     * `Queue::push($job)`) is a dispatch, also when nothing names the job. A 40 entry does not list
     * those sites, so a selection reads as determinable while it misses the tests of the job.
     *
     * 41 → 42: a view links the app members and classes it names with `::`. A 41 entry lacks those
     * edges, so a change to an enum or a helper that only a view uses selects no test. The same
     * version reads an event name given as another class's or an interface's string constant: a 41
     * entry lists that Livewire dispatch as unfollowable. It also links a model, its factory and
     * the calls on its queries and lists to its custom collection and query builder: a 41 entry lacks
     * those edges, so a change to either reaches nothing through them. A static query such as
     * `Post::find()` links the code that loads the model: a 41 entry misses the tests of that query
     * when a cast or a boot hook changes.
     *
     * 42 → 43: a job list that is first tested for emptiness, and a job built and dispatched in one
     * closure, are followed. A 42 entry lists those dispatches as unfollowable, so a selection stays
     * not determinable. A job that an array hands out by reference is no longer named: a 42 entry
     * can name the wrong job there.
     *
     * 43 → 44: a model links to the members that Eloquent runs of its custom query builder and
     * collection, and no longer to their class nodes. A 43 entry selects the tests of the model for
     * each method of the builder, and it lacks the edges to a package method that a parent of the
     * builder replaces. Code that builds an object with `new` also links to `handle()`, `__invoke()`
     * and the inherited package methods of the object, and a static method that builds its own class
     * links to its constructor. A relation links to the class that its `->using()` names, and code that
     * writes a row of such a relation links to the events of that class. A relation to `self::class` and a
     * relation that narrows another one have a model and a pivot class. Code that gives a class with
     * `handle()` or `__invoke()` to a package by name links to its constructor. A 43 entry misses the tests
     * of all that code.
     *
     * 44 → 45: a view links to the class components it renders, to the objects it builds or gets from the
     * container, to the class that `@inject` or `::class` names, and to the method it calls on an enum case. Code
     * that gives an exception class to `throw_if()` or `throw_unless()` links to its constructor. A 44 entry
     * lacks those edges, so a change to that code selects no test that runs it.
     *
     * 45 → 46: a check that names an ability and no policy, such as `$this->authorize('view', $post)`,
     * links to the policy of the model, or to each policy that has the ability. A 45 entry lacks those edges, so a
     * changed policy selects no test that runs the check.
     *
     * 46 → 47: an event name that is joined from parts, such as `$this->dispatch("saved.{$name}")`, is no job. A 46
     * entry lists that dispatch as unfollowable, so a selection stays not determinable.
     *
     * 47 → 48: a `Route::view()` route links to its view. A 47 entry lacks those routes, so a class that such a view
     * uses reads as not placed, and a change to the view misses the tests of the route.
     *
     * 48 → 49: a `Route::view()` or `Route::inertia()` route links to its middleware and has an exposure, the
     * route of a Laravel Fortify page links to the view that the app gives to Fortify, and a view links to the
     * single-file Livewire components it embeds. A 48 entry lacks them, so a changed middleware misses the tests
     * of those routes.
     */
    private const int FORMAT_VERSION = 49;

    private ?CodeGraph $memoized = null;

    private ?string $memoizedFingerprint = null;

    /**
     * In-process (absolute path => [stat signature, content-hash]) cache so a repeated fingerprint —
     * the MCP singleton re-checking a mostly-unchanged tree between tool calls — skips re-reading
     * files it already hashed. The fingerprint VALUE stays byte-identical to hashing every file: a
     * stored hash is reused only when the full stat signature (inode, size, mtime, ctime) is
     * unchanged and the file is not racily-recent. A content write bumps POSIX ctime even when mtime
     * is preserved (`cp -p`/`touch -r`/archive-restore can't fake it), so on Linux/macOS staleness
     * stays designed out. On Windows ctime is creation-time, so there the mtime+size check carries it
     * and an mtime-preserving content swap is the one residual gap — `--fresh`/`--no-cache` escapes it.
     *
     * @var array<string, array{sig: string, hash: string}>
     */
    private array $fileHashCache = [];

    public function __construct(private readonly CodeGraphBuilder $builder) {}

    /**
     * The current graph — from memory, then disk, then a build (which also warms the cache).
     * `$onProgress`, when given, is forwarded to the builder on every build path; a cache HIT never
     * invokes it — nothing was built, so there is nothing to time.
     *
     * Two different ways to refuse a hit, and they are not the same request:
     *
     * - `$fresh` bypasses the cache entirely: no read, no write, no memo, and no merge base — the
     *   escape hatch for the one failure mode a content fingerprint cannot rule out, an input it
     *   does not cover.
     * - `$rebuild` refuses only the *hit*. The merge base is still read, so the build takes whatever
     *   path a real warm run would, and the entry is still written. This is what profiling wants: a
     *   build to time, in the shape the project actually gets. Timing `$fresh` instead would report a
     *   full analysis for a project whose every run is scoped.
     *
     * `$fresh` wins when both are set.
     *
     * @param  (callable(string, array<string, mixed>): void)|null  $onProgress
     */
    public function graph(?string $projectRoot = null, bool $fresh = false, ?callable $onProgress = null, bool $rebuild = false): CodeGraph
    {
        $projectRoot ??= base_path();

        if ($fresh || ! RichterConfig::cacheEnabled()) {
            return $this->builder->build($projectRoot, $onProgress);
        }

        $record = $this->inputRecord($projectRoot);
        $fingerprint = $this->hashRecord($record);

        if (! $rebuild && $this->memoized instanceof CodeGraph && $this->memoizedFingerprint === $fingerprint) {
            return $this->memoized;
        }

        $graph = $rebuild ? null : $this->read($fingerprint);

        if (! $graph instanceof CodeGraph) {
            $graph = $this->buildAndStore($projectRoot, $record, $fingerprint, $onProgress);
        }

        $this->memoized = $graph;
        $this->memoizedFingerprint = $fingerprint;

        return $graph;
    }

    /**
     * Build the graph deliberately and persist it, reporting what landed on disk.
     *
     * Deliberately NOT a wrapper over {@see graph()}, for two reasons the report depends on.
     *
     * It computes the input record ONCE and threads it through the lookup, the build, the write and
     * the read-back. `graph()` computes its own and returns neither it nor the fingerprint, so a
     * caller asking afterwards would re-run the sweep — the most expensive part of the call, paid
     * twice, over a tree that may have moved between the two observations.
     *
     * And it bypasses the in-memory memo. `graph()` returns the memoized graph without touching disk
     * (a correct optimisation for a report), so a warm running in a process that already holds one
     * would never notice that the entry it is supposed to guarantee had been deleted underneath it.
     *
     * On a failed read-back it writes what it is already holding and reads again. Only a second
     * failure is a failure: a warm's job is that a usable entry exists when it returns, not that it
     * personally built one.
     *
     * @internal the warm command's plumbing, shaped by it rather than by consumers
     */
    public function warm(?string $projectRoot = null): WarmResult
    {
        $projectRoot ??= base_path();
        $started = hrtime(true);

        $record = $this->inputRecord($projectRoot);
        $fingerprint = $this->hashRecord($record);

        $entry = $this->entry();
        $outcome = $this->readDetailed($fingerprint, $entry);
        $graph = $outcome->graph;
        $built = false;

        if (! $graph instanceof CodeGraph) {
            $graph = $this->buildAndStore($projectRoot, $record, $fingerprint, null);
            $built = true;
        }

        // The read-back is what makes `written` mean "revivable" rather than "a file exists". It
        // costs a second decode of an entry that can run to megabytes; against a build measured in
        // seconds that is noise, and it is the only thing standing between a warm and reporting
        // success over an entry no run can revive.
        $verified = $this->readDetailed($fingerprint, $this->entry())->hit();
        $repaired = false;

        if (! $verified && ! $built) {
            // A hit whose entry has since gone: write what is in hand rather than report a failure
            // this call is holding the fix for. Reported as a REPAIR, not a build — no builder ran,
            // and a deploy log that said "built" here would be describing work that did not happen.
            //
            // The Brain graph rides along from the entry that was read a moment ago. Writing null
            // there would leave a readable entry whose NEXT miss is refused as `brain-graph-rejected`
            // and pays a full rebuild — a repair that quietly costs the incremental path.
            $this->write($fingerprint, $graph, $this->mergeBase($entry)->brainGraph, $record);
            $repaired = true;
            $verified = $this->readDetailed($fingerprint, $this->entry())->hit();
        }

        $file = $this->cacheFile();
        $bytes = is_file($file) ? filesize($file) : false;
        $seconds = (hrtime(true) - $started) / 1e9;

        return $verified
            ? WarmResult::stored($fingerprint, $graph->nodeCount(), $file, $bytes === false ? null : $bytes, $built, $repaired, $seconds)
            : WarmResult::unwritten($fingerprint, $graph->nodeCount(), $file, $built, $repaired, $seconds);
    }

    /**
     * Would a run hit the stored entry, and if not, which input differs?
     *
     * Builds nothing and writes nothing. It does REVIVE the stored graph, because the verdict is the
     * real read path rather than an approximation of it — a hit here is a hit exactly when a run
     * would hit, by construction. A cheaper readability probe would be a second copy of
     * {@see readDetailed()}'s validations, and two copies of a validation is how one of them drifts.
     *
     * The verdict and the reason come from ONE decode ({@see CacheEntry}), so a concurrent write
     * cannot make this describe a verdict from one entry beside a reason from another.
     *
     * {@see ScopedRebuild::decide()} supplies the reason and never the verdict. The two answer
     * different questions and can disagree: `decide()` compares input records and never looks at the
     * entry's stored fingerprint, so an entry with current inputs and a stale fingerprint reports
     * `no-change` while a real run misses. The read wins, and the disagreement is reported rather
     * than assumed away.
     *
     * @internal the warm command's plumbing, shaped by it rather than by consumers
     */
    public function inspect(?string $projectRoot = null): CacheStatus
    {
        $projectRoot ??= base_path();

        $record = $this->inputRecord($projectRoot);
        $fingerprint = $this->hashRecord($record);
        $entry = $this->entry();
        $outcome = $this->readDetailed($fingerprint, $entry);

        $file = $this->cacheFile();
        $bytes = is_file($file) ? filesize($file) : false;
        $stored = $entry->data['fingerprint'] ?? null;

        $storedFingerprint = is_string($stored) ? $stored : null;
        $size = $bytes === false ? null : $bytes;

        if ($outcome->hit()) {
            return CacheStatus::matched($fingerprint, $storedFingerprint, $file, $size);
        }

        $status = static fn (?string $reason, ?string $detail): CacheStatus => CacheStatus::missed(
            $fingerprint,
            $storedFingerprint,
            $file,
            $size,
            $reason,
            $detail,
            $outcome->corrupt(),
        );

        // A broken entry is not a stale one, and a reader told "stale" waits for a rebuild that
        // cannot help. The read's own reason is the only one that distinguishes them.
        if ($outcome->corrupt() || $outcome->refusal === 'no-cache-entry') {
            return $status($outcome->refusal, $outcome->detail);
        }

        $base = $this->mergeBase($entry);

        if ($base->refusal !== null) {
            return $status($base->refusal, $base->detail);
        }

        $decision = ScopedRebuild::decide($base->inputs, $record, $projectRoot, $base->provenanceFiles());

        // decide() saw no difference while the read refused: the stored inputs match and the stored
        // fingerprint does not. Rare, and a real run misses, so say so instead of reporting a match.
        if ($decision->reason === 'no-change') {
            return $status('fingerprint-mismatch', 'the stored inputs match this tree while the stored fingerprint does not, so a run rebuilds');
        }

        return $decision->reason === null
            ? $status('app-files-changed', 'files under app/ differ from the cached graph: ' . implode(', ', array_map(basename(...), $decision->files ?? [])))
            : $status($decision->reason, $decision->detail);
    }

    /**
     * Build on whatever base the stored entry offers, and store the result.
     *
     * Shared by {@see graph()}'s miss branch and {@see warm()}, which must take the same path: a
     * warm that built differently from a real run would warm the cache with a graph no run produces.
     *
     * A miss is precisely when a merge base is useful — and the only time one is available, since a
     * hit builds nothing. The stored entry is read by file rather than by fingerprint equality, and
     * {@see ScopedRebuild} decides whether it may be built onto.
     *
     * @param  array{nonFile: array{format: int, php: string, richter: string, brain: string, config: string}, files: array<string, string>}  $record
     * @param  (callable(string, array<string, mixed>): void)|null  $onProgress
     */
    private function buildAndStore(string $projectRoot, array $record, string $fingerprint, ?callable $onProgress): CodeGraph
    {
        $base = $this->mergeBase();
        $built = $this->builder->buildDetailed(
            $projectRoot,
            $onProgress,
            $base->brainGraph,
            // A base that refused already carries its own reason; only an available one leaves
            // ScopedRebuild anything to decide.
            $base->refusal !== null
                ? ScopedRebuildDecision::refused($base->refusal, $base->detail)
                : ScopedRebuild::decide($base->inputs, $record, $projectRoot, $base->provenanceFiles()),
        );

        $this->write($fingerprint, $built->graph, $built->brainGraph, $record);

        return $built->graph;
    }

    /**
     * Content hash over every input the graph build reads. Conservative by construction: any changed,
     * added, or removed file under the traced roots changes the fingerprint, as does any relevant
     * config value or package version — a false miss costs one rebuild, a false hit would be the
     * falsely-reassuring stale report this package exists to prevent.
     */
    public function fingerprint(string $projectRoot): string
    {
        return $this->hashRecord($this->inputRecord($projectRoot));
    }

    /**
     * The inputs the fingerprint is computed over, kept apart instead of folded away.
     *
     * An opaque hash answers "same or not" and nothing else, which is exactly why an incremental
     * rebuild could never obtain a merge base: a hit means nothing needs building, a miss means there
     * is no previous graph to build onto. Storing the record alongside the hash lets a later run ask
     * the sharper question — *which* inputs differ — without weakening the equality check that governs
     * an ordinary cache hit ({@see ScopedRebuild}).
     *
     * `files` is ordered exactly as {@see inputFiles()} yields it, because {@see hashRecord()} folds it
     * in that order and the hash must not depend on how a caller happened to iterate.
     *
     * @return array{nonFile: array{format: int, php: string, richter: string, brain: string, config: string}, files: array<string, string>}
     */
    public function inputRecord(string $projectRoot): array
    {
        $nonFile = [
            'format' => self::FORMAT_VERSION,
            'php' => PHP_VERSION,
            'richter' => $this->packageVersion('sandermuller/richter'),
            'brain' => $this->packageVersion('laramint/laravel-brain'),
            'config' => json_encode([
                // The effective root namespace, not the raw config value: it also derives from
                // composer.json, which the input-file hashes below don't cover. Every node id in the
                // graph carries it, so a change here invalidates the whole graph.
                'root_namespace' => AppNamespace::root(),
                'entry_point_roots' => RichterConfig::entryPointRoots(),
                // Changes which bodies get read, so it changes the edge set — a hit on an entry built
                // at another scope would serve a graph the current config would not produce. The
                // scope string, not a boolean: all three tiers must fingerprint differently.
                'second_hop' => RichterConfig::secondHopScope(),
                'dispatch_helpers' => RichterConfig::dispatchHelpers(),
                // A package or an environment can register these, with no change in an input file.
                'blade_components' => BladeComponentTracer::registrations($projectRoot),
                'laravel-brain' => $this->brainConfigInput(),
                // The typed calls follow the `@return` docblocks of the installed version ({@see FrameworkReturns}).
                'laravel' => $this->packageVersion('laravel/framework'),
            ], JSON_THROW_ON_ERROR),
        ];

        // Fresh stat metadata: in a long-lived process (the MCP singleton) PHP's per-request stat
        // cache would otherwise report a file changed since the previous call as unchanged.
        clearstatcache();
        // The real wall clock, not Date::now() — a host app can freeze the Date facade
        // (Carbon::setTestNow), which would disable the racy-clean guard below against real writes.
        $now = time();

        $files = [];

        foreach ($this->inputFiles($projectRoot) as $path) {
            $files[$path] = $this->fileHash("{$projectRoot}/{$path}", $now);
        }

        return ['nonFile' => $nonFile, 'files' => $files];
    }

    /**
     * The fingerprint value for a record — the exact byte sequence the pre-split `fingerprint()` fed
     * the hash, kept in one place so the split cannot drift from it. A changed sequence would
     * invalidate every cache entry in the wild without a `FORMAT_VERSION` decision behind it.
     *
     * @param  array{nonFile: array{format: int, php: string, richter: string, brain: string, config: string}, files: array<string, string>}  $record
     */
    private function hashRecord(array $record): string
    {
        $context = hash_init('xxh128');

        hash_update($context, 'format:' . $record['nonFile']['format']);
        hash_update($context, '|php:' . $record['nonFile']['php']);
        hash_update($context, '|richter:' . $record['nonFile']['richter']);
        hash_update($context, '|brain:' . $record['nonFile']['brain']);
        hash_update($context, '|config:' . $record['nonFile']['config']);

        foreach ($record['files'] as $path => $hash) {
            hash_update($context, "|{$path}:{$hash}");
        }

        return hash_final($context);
    }

    /**
     * The file's content hash — reused from {@see $fileHashCache} when its stat signature is
     * unchanged and it is not racily-recent, otherwise (re)hashed. A file racing away reads as ''
     * (a deterministic miss, as before). This never changes the fingerprint versus hashing every
     * time; it only skips the content read when stat proves the bytes are unchanged. `$now` is the
     * one-per-fingerprint wall-clock second, passed in so the racy check costs nothing per file.
     */
    private function fileHash(string $absolutePath, int $now): string
    {
        $stat = @stat($absolutePath);

        if ($stat === false) {
            unset($this->fileHashCache[$absolutePath]);

            return '';
        }

        $signature = "{$stat['ino']}:{$stat['size']}:{$stat['mtime']}:{$stat['ctime']}";
        // Racily-recent: a change in this same second could keep an identical signature, so never
        // trust the cache for it — re-hash and don't store (git's racy-clean discipline).
        $racy = $stat['mtime'] >= $now || $stat['ctime'] >= $now;

        if (! $racy && ($this->fileHashCache[$absolutePath]['sig'] ?? null) === $signature) {
            return $this->fileHashCache[$absolutePath]['hash'];
        }

        $computed = hash_file('xxh128', $absolutePath);
        $hash = $computed === false ? '' : $computed;

        if ($racy) {
            unset($this->fileHashCache[$absolutePath]);
        } else {
            $this->fileHashCache[$absolutePath] = ['sig' => $signature, 'hash' => $hash];
        }

        return $hash;
    }

    /**
     * The laravel-brain config that actually feeds the analysis. {@see CodeGraphBuilder::build()}
     * force-overrides the four path keys for the duration of every build (restoring them after), so
     * their host values never influence the produced graph — hashing them would only turn a change
     * the build ignores into a spurious rebuild.
     */
    private function brainConfigInput(): mixed
    {
        $config = config('laravel-brain');

        if (! is_array($config)) {
            return $config;
        }

        unset($config['route_paths'], $config['channel_paths']);

        if (is_array($config['commands'] ?? null)) {
            unset($config['commands']['console_route_paths'], $config['commands']['class_paths']);
        }

        // Builder-forced keys may be all there was — normalise the empty leftovers away so
        // "config the builder set" hashes the same as "no brain config at all".
        if (($config['commands'] ?? null) === []) {
            unset($config['commands']);
        }

        return $config === [] ? null : $config;
    }

    /**
     * The cache file, read and decoded ONCE.
     *
     * Both readers below work from the result rather than opening the file for themselves, so a
     * caller wanting a verdict from one and a reason from the other cannot straddle a concurrent
     * write and describe two different entries as one ({@see CacheEntry}).
     */
    private function entry(): CacheEntry
    {
        $file = $this->cacheFile();

        if (! is_file($file)) {
            return CacheEntry::refused('no-cache-entry', 'nothing cached yet, so there is no graph to build onto');
        }

        try {
            $data = json_decode((string) file_get_contents($file), associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable $throwable) {
            return CacheEntry::refused('cache-unreadable', "{$file}: " . $throwable->getMessage());
        }

        if (! is_array($data)) {
            return CacheEntry::refused('cache-unreadable', "{$file} does not decode to an object");
        }

        /** @var array<string, mixed> $data */
        return CacheEntry::of($data);
    }

    private function read(string $fingerprint): ?CodeGraph
    {
        return $this->readDetailed($fingerprint, $this->entry())->graph;
    }

    /**
     * The same read, saying which of the seven ways it failed ({@see ReadOutcome}).
     *
     * The payload is {@see CodeGraphCodec}'s to judge, key by key. The fingerprint is no defence
     * there, since it lives in the same entry and can match while a later key is corrupt.
     */
    private function readDetailed(string $fingerprint, CacheEntry $entry): ReadOutcome
    {
        $file = $this->cacheFile();

        if ($entry->data === null) {
            return ReadOutcome::refused((string) $entry->refusal, (string) $entry->detail);
        }

        if (($entry->data['fingerprint'] ?? null) !== $fingerprint) {
            return ReadOutcome::refused('fingerprint-mismatch', "the entry in {$file} was built from different inputs");
        }

        return CodeGraphCodec::decode($entry->data, $file);
    }

    /**
     * The Brain graph and input record a previous entry was built from, for use as a scoped
     * rebuild's merge base — read by cache FILE, deliberately not by fingerprint equality.
     *
     * That is the whole point: a fingerprint match means nothing needs building, and a miss is
     * exactly when a merge base is wanted. Equality can therefore not be the gate here. Soundness
     * comes from {@see ScopedRebuild} comparing the returned record field by field instead, which is
     * a strictly sharper question than the hash's "same or not".
     *
     * Every refusal carries its own reason ({@see MergeBase}) — a stored graph the codec rejects
     * repeats on every run forever, while an absent entry fixes itself on the next one, and the two
     * were indistinguishable while both simply meant "no base".
     *
     * @internal one half of an incremental build's plumbing, paired with
     *   {@see CodeGraphBuilder::buildDetailed()} and shaped by it rather than by consumers.
     */
    public function mergeBase(?CacheEntry $entry = null): MergeBase
    {
        $file = $this->cacheFile();
        $entry ??= $this->entry();

        if ($entry->data === null) {
            return MergeBase::refused((string) $entry->refusal, (string) $entry->detail);
        }

        $data = $entry->data;

        // An entry written before this feature carries neither key. That is "no merge base", not an
        // error — the run simply builds in full, exactly as every run did before.
        if (! isset($data['brainGraph']) && ! isset($data['inputs'])) {
            // Says what is true of every entry reaching here rather than why: an entry written before
            // this feature existed carries neither key, and so does one whose keys are present but
            // null, and the remedy is the same either way.
            return MergeBase::refused('no-merge-base-stored', 'the cached entry carries no merge base; the next write adds one');
        }

        $brainGraph = BrainGraphCodec::fromArray($data['brainGraph'] ?? null);
        $inputs = $this->validInputRecord($data['inputs'] ?? null);

        if (! $brainGraph instanceof BrainGraph) {
            return MergeBase::refused('brain-graph-rejected', "the stored Brain graph in {$file} is not a graph this version can revive");
        }

        if ($inputs === null) {
            return MergeBase::refused('inputs-rejected', "the stored input record in {$file} is not one this version can revive");
        }

        return MergeBase::of($brainGraph, $inputs);
    }

    /**
     * A revived input record, or null when the stored value is not one.
     *
     * @return array{nonFile: array<string, mixed>, files: array<string, string>}|null
     */
    private function validInputRecord(mixed $inputs): ?array
    {
        if (! is_array($inputs) || ! is_array($inputs['nonFile'] ?? null) || ! is_array($inputs['files'] ?? null)) {
            return null;
        }

        foreach ($inputs['files'] as $path => $hash) {
            if (! is_string($path) || ! is_string($hash)) {
                return null;
            }
        }

        /** @var array{nonFile: array<string, mixed>, files: array<string, string>} $inputs */
        return $inputs;
    }

    /**
     * @param  array{nonFile: array<string, mixed>, files: array<string, string>}  $record
     */
    private function write(string $fingerprint, CodeGraph $graph, ?BrainGraph $brainGraph, array $record): void
    {
        try {
            $directory = RichterConfig::cacheDirectory();

            if (! is_dir($directory)) {
                mkdir($directory, recursive: true);
            }

            // Write-then-rename so a concurrent reader never sees a torn file.
            $tmp = $this->cacheFile() . '.' . getmypid() . '.tmp';
            // Brain's graph and the record it was built from ride in the SAME file as richter's own
            // graph, not a sibling: two files can disagree after a partial write, and a merge base
            // that disagrees with the graph beside it is the one input that must never be wrong.
            $payload = json_encode([
                'fingerprint' => $fingerprint,
                'inputs' => $record,
                'brainGraph' => $brainGraph instanceof BrainGraph ? BrainGraphCodec::toArray($brainGraph) : null,
            ] + $graph->toArray(), JSON_THROW_ON_ERROR);

            // The COMPLETE payload, or nothing. `file_put_contents()` returns the byte count it
            // managed, not a success flag — a full disk or a killed process returns a short count,
            // and a `!== false` check renames that truncated JSON over the previous entry. The old
            // entry decodes; the truncated one does not, so the trade is a rebuild for a permanent
            // `cache-unreadable` that repeats every run until someone deletes the file by hand.
            $written = file_put_contents($tmp, $payload);

            // `@rename`, not a bare one: a failed rename raises a warning, and a host that promotes
            // warnings to exceptions (a test harness, a strict error handler) would jump straight to
            // the catch below and skip the cleanup — leaking exactly the temp file this branch
            // exists to remove. The failure is expected and handled; only the warning is unwanted.
            if ($written === strlen($payload) && @rename($tmp, $this->cacheFile())) {
                return;
            }

            // Nothing usable was produced, so leave nothing behind: a `.tmp` from a failed write is
            // never read, never cleaned up by anything else, and accumulates one per failure.
            File::delete($tmp);
        } catch (Throwable) {
            // Failing to warm the cache only costs the next run a rebuild.
        }
    }

    private function cacheFile(): string
    {
        return RichterConfig::cacheDirectory() . '/graph.json';
    }

    /**
     * Every file the build pipeline reads, project-relative and in one deterministic order:
     * Brain and the tracers scan `app/` and `routes/` PHP plus the Blade views, `database/factories`
     * feeds what a model factory runs ({@see ModelFactoryTracer}), `config/*.php` feeds
     * the config-registry lane ({@see ConfigRegistryTracer} reads the `::class` constants a config
     * file names, so adding a class to one changes the edge set with no `app/` file touched), and
     * `bootstrap/app.php` feeds middleware-alias resolution (Brain's registry and
     * {@see MiddlewareAliases}) — never the whole `bootstrap/` dir, whose `cache/` churns. `config/`
     * is taken at depth 0: Laravel keeps no subdirectories there, and the one thing that does appear
     * is a vendor-published tree nothing here reads.
     *
     * @return list<string>
     */
    private function inputFiles(string $projectRoot): array
    {
        $directories = array_values(array_filter(
            ["{$projectRoot}/app", "{$projectRoot}/routes", "{$projectRoot}/resources/views", "{$projectRoot}/database/factories"],
            is_dir(...),
        ));

        $paths = is_file("{$projectRoot}/bootstrap/app.php") ? ['bootstrap/app.php'] : [];

        if (is_dir("{$projectRoot}/config")) {
            foreach (Finder::create()->files()->in("{$projectRoot}/config")->depth(0)->name('*.php') as $file) {
                $paths[] = substr($file->getPathname(), strlen($projectRoot) + 1);
            }
        }

        if ($directories === [] && $paths === []) {
            return [];
        }

        foreach ($directories === [] ? [] : Finder::create()->files()->in($directories)->name(['*.php', '*.blade.php']) as $file) {
            $paths[] = substr($file->getPathname(), strlen($projectRoot) + 1);
        }

        sort($paths);

        return $paths;
    }

    /** The installed version, or a stable placeholder when Composer can't resolve the package (e.g. richter developed as the root package). */
    private function packageVersion(string $package): string
    {
        try {
            return InstalledVersions::getVersion($package) ?? 'unknown';
        } catch (OutOfBoundsException) {
            return 'unknown';
        }
    }
}
