<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\RichterConfig;
use SanderMuller\Richter\Tracers\McpServerTracer;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * Answers "does any automated test reference this entry point?" — and since the index records which
 * test file each reference came from, also "which tests?" ({@see testsReferencing()}), the mapping
 * `richter:affected-tests` inverts into a test selection. Reference-based, not coverage-based, by
 * design: a regex scan of tests/ runs in well under a second on every report, real line coverage
 * would need an instrumented full-suite run. A reference is a weaker claim than coverage — the
 * annotation says "referenced", never "covered".
 */
final class TestReferenceIndex
{
    /**
     * Assert-ish calls provably incapable of proving behaviour: a bare HTTP-status check. Kept
     * deliberately tiny — growing it means arguing a new entry can NEVER assert behaviour.
     *
     * @var list<string>
     */
    private const array SHALLOW_ASSERTIONS = ['assertOk', 'assertSuccessful'];

    /**
     * A string that can be a URI, up to its query or to the quote that opened it: `'/class="wide"/'` is a regex,
     * and its text up to the first `"` is no URI. A `^` or a backslash is from a regex too, but in
     * `"href=\"/posts\""` the last backslash belongs to the quote. A variable part can hold quotes.
     */
    private const string LITERAL_URI = '/([\'"])(\/(?:[^\'"\s?^\\\\{]++|\{\$[^{}\s]*+\}|\{)*+)(?:\?|\\\\?\1)/';

    /** @var array<string, list<string>> uri => test files containing it */
    private array $uris = [];

    /** @var array<string, list<string>> route name => test files containing it */
    private array $routeNames = [];

    /** @var array<string, list<string>> artisan command name => test files containing it */
    private array $artisanNames = [];

    /** @var array<string, list<string>> imported FQCN => test files importing it */
    private array $classes = [];

    private readonly FactoryReferences $factories;

    /**
     * @var array<string, bool> test file => whether every assert-ish call the scan finds in its
     *   whole source is provably shallow (or the file has none at all) — graded once, from the
     *   file's first-seen source, in {@see addSource()}
     */
    private array $assertionWeakByFile = [];

    /** @var list<array{regex: string, name: string|null, methods: list<string>}>|null */
    private ?array $routeMap = null;

    private bool $routerUnavailable = false;

    private ?CodeGraph $graph = null;

    private readonly TestSupportUsers $supportUsers;

    private readonly TestHelperCalls $helperCalls;

    private readonly SelectionOnlyTests $selectionOnly;

    private readonly MemberMentions $mentions;

    private readonly BuiltUrls $builtUrls;

    private readonly ViewReferences $views;

    /** @param  string|null  $projectRoot  where an include by `base_path()` is read ({@see InertIncludes}) */
    public function __construct(?string $projectRoot = null)
    {
        $this->supportUsers = new TestSupportUsers(TestSupportOptIns::fromConfig(), $projectRoot);
        $this->helperCalls = new TestHelperCalls();
        $this->selectionOnly = new SelectionOnlyTests();
        $this->views = new ViewReferences();
        $this->factories = new FactoryReferences();
        $this->mentions = new MemberMentions($this->supportUsers, $projectRoot);
        $this->builtUrls = new BuiltUrls($this->mentions, $this->supportUsers, $projectRoot);
    }

    /**
     * @param  string|null  $projectRoot  when given, recorded test-file paths are made relative to
     *   it — the form a test-runner invocation (`php artisan test <file>`) expects
     */
    /**
     * The graph the route-to-handler fallback walks. Optional and set after construction: the index
     * is built from `tests/` alone and stays useful without a graph, and a caller that has one
     * (`detect-changes`, `affected-tests`) hands it over so a class-driven surface stops reading as
     * unreferenced.
     */
    public function useGraph(CodeGraph $graph): void
    {
        $this->graph = $graph;

        // A test that calls `$post->editUrl()` drives the route the helper returns the URL of, the
        // same as a test that names it with `route('posts.edit')`.
        foreach ($this->helperCalls->routeReferences($graph->routeUrlHelpers()) as [$route, $file]) {
            $this->record($this->routeNames, $route, $file);
        }
    }

    /**
     * The index a command or tool needs: every file under the project's `tests/`, recorded relative to
     * the project root as a test runner names it, and bound to the graph before anything reads it.
     * One call, so no caller can build the index and forget to bind it: an unbound index grades a
     * class-driven surface unreferenced.
     *
     * @internal richter's own commands and tools call it; it can change in a minor release
     */
    public static function forProject(CodeGraph $graph): self
    {
        $index = self::fromTests(base_path('tests'), base_path());
        $index->useGraph($graph);

        return $index;
    }

    /**
     * {@see forProject()}, or null under a named head: `tests/` and the booted router describe the
     * working tree, so a test added after that commit would read as a reference. Null reads as "not
     * checked".
     *
     * @internal richter's own commands and tools call it; it can change in a minor release
     */
    public static function forHead(string $head, CodeGraph $graph): ?self
    {
        return RichterConfig::analysesWorkingTree($head) ? self::forProject($graph) : null;
    }

    public static function fromTests(string $testsDir, ?string $projectRoot = null): self
    {
        $index = new self($projectRoot);

        if (! is_dir($testsDir)) {
            return $index;
        }

        foreach (Finder::create()->files()->in($testsDir)->name('*.php') as $file) {
            $path = $file->getPathname();

            if ($projectRoot !== null && str_starts_with($path, $projectRoot . '/')) {
                $path = substr($path, strlen($projectRoot) + 1);
            }

            $index->addSource((string) file_get_contents($file->getPathname()), $path);
        }

        return $index;
    }

    /**
     * @param  string|null  $file  the test file the source came from; a null-file source still
     *   counts for {@see hasReference()} but can never contribute a path to {@see testsReferencing()}
     */
    public function addSource(string $source, ?string $file = null): void
    {
        // Graded once, from whichever source is seen first for this file — a file fed a second
        // time (e.g. re-added by a caller) keeps its original grade rather than being re-scanned.
        if ($file !== null && ! isset($this->assertionWeakByFile[$file])) {
            $this->assertionWeakByFile[$file] = $this->sourceLacksBehaviouralAssertions($source);
        }

        foreach (TestRouteNames::in($source) as $name) {
            $this->record($this->routeNames, $name, $file);
        }

        if (preg_match_all(self::LITERAL_URI, $source, $matches) > 0) {
            foreach ($matches[2] as $uri) {
                $this->record($this->uris, $uri, $file);
            }
        }

        $this->helperCalls->add($source, $file);

        if (preg_match_all('/(?:artisan|Artisan::call|Artisan::queue)\(\s*[\'"]([^\'"\s]+)[\'"]/', $source, $matches) > 0) {
            foreach ($matches[1] as $command) {
                $this->record($this->artisanNames, $command, $file);
            }
        }

        $this->recordClassReferences($source, $file);

        if ($file !== null) {
            $this->supportUsers->add($source, $file);
            $this->factories->add($source, $file);
            $this->selectionOnly->add($source, $file);
            $this->mentions->add($source, $file);
            $this->builtUrls->add($source, $file);
            $this->views->add($source, $file);
        }
    }

    /**
     * Every way a test can name an `App\` class: single imports (aliased or not, keyed on the
     * FQCN), grouped imports expanded per member, and qualified in-body references
     * (`\App\Services\X::class`, `new \App\Services\X(...)`) — a test need not import a class to
     * break when it changes. Strings and comments can over-match; for reference detection and
     * test selection, over is the safe direction.
     */
    private function recordClassReferences(string $source, ?string $file): void
    {
        if (preg_match_all('/^use\s+(' . AppNamespace::quotedRoot() . '[^;\s{]+)(?:\s+as\s+\w+)?\s*;/mi', $source, $matches) > 0) {
            foreach ($matches[1] as $class) {
                $this->record($this->classes, $class, $file);
            }
        }

        if (preg_match_all('/(?<![\w$\\\\])\\\\?(' . AppNamespace::quotedRoot() . '(?:[A-Za-z_]\w*\\\\)*[A-Za-z_]\w*)/', $source, $matches) > 0) {
            foreach ($matches[1] as $class) {
                $this->record($this->classes, $class, $file);
            }
        }

        if (preg_match_all('/^use\s+(' . AppNamespace::quotedRoot() . '[^;{]*)\{([^}]+)}\s*;/m', $source, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $group) {
                foreach (explode(',', $group[2]) as $member) {
                    $parts = preg_split('/\s+as\s+/i', trim($member));
                    $member = $parts === false ? '' : trim($parts[0] ?? '');

                    if ($member !== '') {
                        $this->record($this->classes, $group[1] . $member, $file);
                    }
                }
            }
        }

        if (preg_match_all('/(?:Livewire::test|(?<![\w$])livewire)\(\s*[\'"]([a-z0-9\-.]+)[\'"]/', $source, $matches) > 0) {
            foreach ($matches[1] as $name) {
                $this->record($this->classes, $this->livewireClassFor($name), $file);
            }
        }
    }

    /**
     * `admin.dashboard-stats` → `App\Livewire\Admin\DashboardStats` — Livewire's default naming
     * convention, applied in reverse, mirroring the documented "assumes standard Laravel conventions"
     * stance. A custom-namespaced or manually-registered component won't match; over-recording a
     * non-existent class is harmless (nothing imports it), under-recording a real one is the
     * direction this closes.
     */
    private function livewireClassFor(string $name): string
    {
        $segments = array_map(Str::studly(...), explode('.', $name));

        return AppNamespace::qualify('Livewire\\') . implode('\\', $segments);
    }

    /**
     * Whether any test references the entry-point node — null when it cannot be checked: schedule
     * nodes, a malformed node, or an infrastructure failure (router/console kernel unavailable)
     * that would otherwise misread as an actionable "no test references this".
     */
    public function hasReference(string $entryPointNode): ?bool
    {
        return $this->resolve($entryPointNode)['referenced'] ?? null;
    }

    /**
     * The test files referencing the entry-point node, with {@see hasReference()}'s exact tri-state:
     * null means "couldn't check" — a consumer selecting tests must then fall back to the full
     * suite, never to a silently smaller set. A source added without a file counts for the boolean
     * but cannot contribute a path, so the list may be empty while hasReference() is true.
     *
     * @return list<string>|null
     */
    public function testsReferencing(string $entryPointNode): ?array
    {
        return $this->resolve($entryPointNode)['tests'] ?? null;
    }

    /**
     * {@see testsReferencing()} plus the tests that run the entry point without naming it
     * ({@see SelectionOnlyTests}), and those that build its URL ({@see BuiltUrls}). For test selection
     * only: the report grades the entry point by its real references.
     *
     * @return list<string>|null
     */
    public function testsSelecting(string $entryPointNode): ?array
    {
        $tests = $this->testsReferencing($entryPointNode);
        $unnamed = $tests === null ? [] : [...$this->selectionOnly->documenting($entryPointNode), ...$this->builtUrls->requesting($entryPointNode)];

        return $unnamed === [] ? $tests : $this->unique($this->supportUsers->withUnnamed($tests ?? [], $unnamed));
    }

    /**
     * The test files that register a route of their own in the middleware group, so they run every
     * middleware of it. For test selection only.
     *
     * @return list<string>
     */
    public function testsRegisteringRoutesIn(string $group): array
    {
        return $this->selectionOnly->registeringRoutesIn($group);
    }

    /**
     * The runnable tests that render a view by its name ({@see ViewReferences}), themselves or through a
     * support file. For test selection only.
     *
     * @internal richter's own analyzers call it; it can change in a minor release
     *
     * @return list<string>
     */
    public function testsRendering(string $viewNode): array
    {
        $files = $this->views->naming($viewNode);
        $direct = self::runnableOnly($files);
        $support = array_values(array_diff($files, $direct));

        return $this->unique([...$direct, ...array_merge(...array_map(fn (string $file): array => $this->runnableUsersOf([$file]) ?? [], $support))]);
    }

    /**
     * Whether every test file referencing this entry point is certain to contain nothing but
     * provably-shallow assert-ish calls (or none at all) — the grading is per file, not per
     * method, and ALL referencing files must grade weak for this to be true. Uncertainty always
     * collapses to false (plain "referenced"), never to this sub-tag: a behavioural or
     * unrecognised assertion anywhere in a referencing file, or a reference with no file to grade
     * (a source added with a null file), suppresses it. A false "proves nothing" would make a
     * reviewer distrust a test that actually asserts behaviour, so under-firing is the safe
     * direction here.
     */
    public function referencedWithoutBehaviouralAssertion(string $entryPointNode): bool
    {
        $tests = $this->testsReferencing($entryPointNode);

        if ($tests === null || $tests === []) {
            return false;
        }

        return array_all($tests, fn (string $file): bool => $this->assertionWeakByFile[$file] ?? false);
    }

    /**
     * The runnable tests that use a support file from the list: a trait, a base class or a file of
     * helper functions under `tests/` that a reference was found in. Null when a user cannot be mapped ({@see TestSupportUsers}).
     *
     * @param  list<string>  $files
     * @param  bool  $includesChanged  whether the files' includes changed, so the callers of
     *   what they include are reached too
     * @param  list<string>  $added  the new files of the diff: when every given file is one, only
     *   the files they include that no other test loads count as changed
     * @return list<string>|null
     */
    public function runnableUsersOf(array $files, bool $includesChanged = false, array $added = []): ?array
    {
        return $this->supportUsers->runnableUsersOf($files, $includesChanged, $added);
    }

    /**
     * The runnable tests among the files, plus the tests that use each support file among them.
     * Null when one support file's users cannot be listed, or it has none to show: each is asked
     * alone, so one with users cannot hide one without.
     *
     * @param  list<string>  $files
     * @return list<string>|null
     */
    public function runnableReachedBy(array $files): ?array
    {
        $files = array_values(array_unique($files));
        $runnable = self::runnableOnly($files);
        $reached = $runnable;

        foreach (array_diff($files, $runnable) as $support) {
            $users = $this->runnableUsersOf([$support]);

            if ($users === null || $users === []) {
                return null;
            }

            $reached = [...$reached, ...$users];
        }

        return array_values(array_unique($reached));
    }

    /**
     * Why {@see runnableUsersOf()} gives no tests for the support files. Ask only when it gives none.
     *
     * @param  list<string>  $files
     */
    public function whySupportUnmapped(array $files): string
    {
        return $this->supportUsers->whyUnmapped($files);
    }

    /** Whether a file under `tests/` is a listed script that runs in no test, see {@see TestSupportOptIns::isUnstartedScript()}. */
    public function isUnstartedScript(string $file): bool
    {
        return $this->supportUsers->optIns()->isUnstartedScript($file);
    }

    /** Whether a file under `tests/` declares a class or trait, so that its users can be followed. */
    public function declaresSupportClass(string $file): bool
    {
        return $this->supportUsers->declaresClass($file);
    }

    /**
     * The test files that name a model factory class, by import or by qualified name. A test can
     * build a model through `PostFactory::new()` and never import the model.
     *
     * @return list<string>
     */
    public function testsImportingFactory(string $fqcn): array
    {
        return $this->factories->testsNaming($fqcn);
    }

    /**
     * The test files that name a factory class which builds this model, such as a test that calls
     * `PostFactory::new()` and never names `Post`.
     *
     * @internal richter's own analyzers call it; it can change in a minor release
     *
     * @return list<string>
     */
    public function testsNamingFactoryOf(string $model): array
    {
        return $this->factories->testsNamingFactoryOf($model);
    }

    /**
     * The test files that call a method of this name on something other than the test itself, such
     * as `$post->publish()`. For test selection only: {@see ChangedMethodNames} decides which names
     * can mean one method.
     *
     * @internal richter's own analyzers call it; it can change in a minor release
     *
     * @return list<string>
     */
    public function testsCalling(string $method): array
    {
        return $this->helperCalls->testsCalling($method);
    }

    /**
     * The tests of the list that use one of these member names, themselves or through a support file
     * ({@see MemberMentions}). For test selection only.
     *
     * @internal richter's own analyzers call it; it can change in a minor release
     *
     * @param  list<string>  $tests
     * @param  non-empty-list<string>  $names
     * @return list<string>
     */
    public function testsMentioning(array $tests, array $names): array
    {
        return $this->mentions->among($tests, $names);
    }

    /**
     * The test files importing an `App\` class — always determinable (imports are a pure text
     * scan), so no tri-state. This is `affected-tests`' second selection axis: a unit test that
     * exercises a changed class directly never references an entry point.
     *
     * @return list<string>
     */
    public function testsImporting(string $fqcn): array
    {
        return $this->classes[ltrim($fqcn, '\\')] ?? [];
    }

    /**
     * One resolver behind both queries so the boolean and the file list can never drift; null means
     * the node cannot be checked at all.
     *
     * @return array{referenced: bool, tests: list<string>}|null
     */
    private function resolve(string $entryPointNode): ?array
    {
        if (str_starts_with($entryPointNode, 'route::')) {
            return $this->resolveRoute($entryPointNode);
        }

        if (str_starts_with($entryPointNode, 'command::')) {
            return $this->console()->resolveCommand($entryPointNode);
        }

        if (str_starts_with($entryPointNode, 'schedule::')) {
            return $this->console()->resolveSchedule($entryPointNode);
        }

        // An entry point that IS a class: a self-listed one (a changed listener/job with no app-side
        // caller), or an MCP server, which the package's test helper drives through its class
        // (`OrderServer::actingAs($user)->tool(FindOrderTool::class)`). A test that names the class
        // references it. A test that posts to a server's endpoint matches its `route::` node instead.
        $class = McpServerTracer::serverOf($entryPointNode) ?? $entryPointNode;

        if (AppNamespace::isAppClass($class)) {
            return $this->console()->resolveClass($class);
        }

        return null;
    }

    /** @return array{referenced: bool, tests: list<string>}|null */
    private function resolveRoute(string $node): ?array
    {
        // `route::GET::/posts/{post}` → method + URI template.
        $parts = explode('::', $node, 3);

        if (count($parts) !== 3) {
            return null;
        }

        [, $method, $uri] = $parts;
        $referenced = false;
        $tests = [];

        foreach ($this->routeMap() as $route) {
            if (! in_array($method, $route['methods'], strict: true)) {
                continue;
            }

            if (preg_match($route['regex'], $uri) !== 1) {
                continue;
            }

            if ($route['name'] !== null && isset($this->routeNames[$route['name']])) {
                $referenced = true;
                $tests = [...$tests, ...$this->routeNames[$route['name']]];
            }
        }

        // A test may hit the URI directly (`$this->get('/posts/123')`) — match the node's template
        // against every literal URI the tests contain.
        $template = '#^' . preg_replace('/\\\{[^}]+\\\}/', '[^/]+', preg_quote($uri, '#')) . '$#';

        foreach ($this->uris as $literal => $files) {
            if (preg_match($template, (string) $literal) === 1) {
                $referenced = true;
                $tests = [...$tests, ...$files];
            }
        }

        if ($referenced) {
            return ['referenced' => true, 'tests' => $this->unique($tests)];
        }

        // Neither the name nor the URI appears in any test — but a Livewire component or a Filament
        // page is not driven by either. `livewire(SomePage::class)` names the CLASS, so follow the
        // route to whatever handles it and let a test importing that class count.
        $viaHandler = $this->graph instanceof CodeGraph
            ? new RouteHandlerReferences($this->graph)->testsDriving($node, $this->classes)
            : [];

        if ($viaHandler !== []) {
            // The boolean is graded on the RUNNABLE subset — a fixture importing the handler must not
            // read as coverage — while the list keeps every file, so a caller selecting tests can see
            // that the only references live in support files rather than none at all.
            return ['referenced' => self::runnableOnly($viaHandler) !== [], 'tests' => $viaHandler];
        }

        // With the router unavailable, name-based matching never ran — a miss here means "couldn't
        // check", not "unreferenced".
        return $this->routerUnavailable ? null : ['referenced' => false, 'tests' => []];
    }

    /**
     * The console lane — `command::` and `schedule::` nodes — built from the two maps it needs. Its
     * own class because this one sits at the static-analysis complexity ceiling, the same reason
     * {@see RouteHandlerReferences} lives beside it rather than inside it.
     */
    private function console(): ConsoleReferences
    {
        return new ConsoleReferences($this->artisanNames, $this->classes, $this->graph);
    }

    /**
     * Only a conventionally-named test file counts as a reference. Shared with
     * {@see AffectedTests}, which filters the same way and for the same reason: a helper, trait or
     * fixture under tests/ imports app classes too, and it proves nothing about behaviour.
     * {@see ImportAxis} counts such a file for the tests that use it.
     *
     * @param  list<string>  $files
     * @return list<string>
     */
    public static function runnableOnly(array $files): array
    {
        return array_values(array_filter($files, static fn (string $file): bool => str_ends_with($file, 'Test.php')));
    }

    /**
     * Every runnable test file in the suite, project-relative — the denominator behind
     * `affected-tests`' selection share. A name-only scan: no file is read, unlike
     * {@see fromTests()}, so a caller that needs the size but not the references does not pay for
     * the index. Separators are normalised to `/` so a path compares against a git-diff path on
     * every platform.
     *
     * Runnable is {@see runnableOnly()}'s rule, applied by Finder's name filter rather than after
     * the fact, so numerator and denominator can never drift apart.
     *
     * @return list<string>
     */
    public static function runnableFiles(string $testsDir, ?string $projectRoot = null): array
    {
        if (! is_dir($testsDir)) {
            return [];
        }

        $files = [];

        foreach (Finder::create()->files()->in($testsDir)->name('*Test.php') as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            $root = $projectRoot === null ? null : str_replace('\\', '/', $projectRoot);

            $files[] = $root !== null && str_starts_with($path, $root . '/')
                ? substr($path, strlen($root) + 1)
                : $path;
        }

        sort($files);

        return $files;
    }

    /** @param  array<string, list<string>>  $bucket */
    private function record(array &$bucket, string $key, ?string $file): void
    {
        $files = $bucket[$key] ?? [];

        if ($file !== null && ! in_array($file, $files, strict: true)) {
            $files[] = $file;
        }

        $bucket[$key] = $files;
    }

    /**
     * @param  list<string>  $tests
     * @return list<string>
     */
    private function unique(array $tests): array
    {
        $tests = array_values(array_unique($tests));
        sort($tests);

        return $tests;
    }

    /**
     * Whether a whole test file's source is certain to contain no behavioural assertion: every
     * assert-ish call in it (`->assertX(...)`, `::assertX(...)`, or a bare Pest `expect(...)`) is
     * in {@see SHALLOW_ASSERTIONS}, or there are none at all. Three names are conditionally
     * shallow, only in their literal smoke form — `assertTrue(true)`/`assertFalse(false)` and
     * `assertStatus(200)`: any other argument could be asserting real behaviour
     * (`assertStatus(403)` IS the authorization claim, which is also why
     * `assertForbidden`/`assertUnauthorized`/`assertNotFound` are not in the shallow set at all).
     * Anything not provably shallow (a bare `expect(`, `assertJson*`, `assertDatabaseHas`, a
     * custom `assert*`/`expect*`-named helper, ...) disqualifies the whole file; a helper the
     * scan cannot recognise as assert-ish (`seePostPublished(...)`) is invisible — the docs
     * hedge the tag as "no behavioural assertion the scan recognises" for exactly that reason.
     */
    private function sourceLacksBehaviouralAssertions(string $source): bool
    {
        // The lookbehinds exclude `->expect(` (a method, not Pest's function) without also
        // swallowing an arrow-fn body's `=>expect(`.
        if (preg_match('/(?<![\w$])(?<!->)expect\s*\(/', $source) === 1) {
            return false;
        }

        preg_match_all('/(?:->|::)\s*((?:assert|expect)[A-Z_]\w*)\s*\(/', $source, $matches);

        if ($matches[1] === []) {
            return true;
        }

        $boolCalls = 0;
        $statusCalls = 0;

        foreach ($matches[1] as $name) {
            if ($name === 'assertTrue' || $name === 'assertFalse') {
                ++$boolCalls;

                continue;
            }

            if ($name === 'assertStatus') {
                ++$statusCalls;

                continue;
            }

            if (! in_array($name, self::SHALLOW_ASSERTIONS, strict: true)) {
                return false;
            }
        }

        // Count trick per conditional name: both patterns anchor on the same `->`/`::` call site,
        // so literal-form matches can never exceed the name count — equality means every such
        // call is provably in its smoke form.
        $literalBoolCalls = preg_match_all('/(?:->|::)\s*(?:assertTrue|assertFalse)\s*\(\s*(?:true|false)\s*\)/', $source);
        $literalOkStatuses = preg_match_all('/(?:->|::)\s*assertStatus\s*\(\s*200\s*\)/', $source);

        return $literalBoolCalls === $boolCalls && $literalOkStatuses === $statusCalls;
    }

    /**
     * The app's route templates, each as a regex over the node's URI form — the node renders `{param}`
     * placeholders literally, so `/posts/{post}` matches itself, and both sides normalise to a
     * leading slash.
     *
     * @return list<array{regex: string, name: string|null, methods: list<string>}>
     */
    private function routeMap(): array
    {
        if ($this->routeMap !== null) {
            return $this->routeMap;
        }

        $map = [];

        try {
            /** @var RoutingRoute $route */
            foreach (Route::getRoutes()->getRoutes() as $route) {
                $uri = '/' . ltrim($route->uri(), '/');
                $map[] = [
                    'regex' => '#^' . preg_quote($uri, '#') . '$#',
                    'name' => $route->getName(),
                    'methods' => array_values(array_filter($route->methods(), is_string(...))),
                ];
            }
        } catch (Throwable) {
            // No booted router — URI matching still works, but a miss must degrade to "couldn't
            // check" (see testsReferencingRoute), never to an actionable "unreferenced".
            $this->routerUnavailable = true;
        }

        return $this->routeMap = $map;
    }
}
