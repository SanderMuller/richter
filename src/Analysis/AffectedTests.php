<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Changes\ChangedPathFilter;
use SanderMuller\Richter\Changes\ChangedSymbols;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Changes\ToolingAttributes;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Graph\GraphCache;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\DispatchTarget;
use SanderMuller\Richter\Support\Fqcn;
use SanderMuller\Richter\Support\RichterConfig;
use SanderMuller\Richter\Support\SupportedPlatform;
use SanderMuller\Richter\Tracers\McpServerTracer;

/**
 * Inverts the test-reference mapping into a test selection: which test files exercise the surface a
 * diff can reach? Selection runs on two axes — tests referencing any reached entry point, and tests
 * importing any changed class or any class that REACHES it (a unit test never touches an entry point),
 * when they use a member that changed or reaches the change ({@see ImportAxis}) — plus the tests that
 * call a changed method by a name only it has ({@see ChangedMethodNames}), and the tests a changed file
 * outside every analysis lane reaches ({@see UnreadFileImpact}). It fails safe: whenever the analysis
 * cannot vouch for completeness (an UNRESOLVED file, a coarse low-confidence seed, an unfollowable
 * dispatch, an uncheckable entry point, references that live only in non-runnable support files, a
 * changed file nothing can map, an MCP server that was only half read), the verdict is "not
 * determinable — run the full suite", never a silently smaller set. An UNRESOLVED class that only tests
 * can reach is the one exception ({@see WireOnlyClasses}). Over-selection is the acceptable error;
 * under-selection is the one this tool exists to prevent.
 *
 * A caller can narrow the diff itself ({@see ChangedPathFilter}). The changed and untracked files outside
 * its paths are dropped before the analysis, so the verdict then speaks for the files under them only.
 *
 * Two things narrow or describe the result without touching that verdict. Paths the runner cannot
 * execute ({@see RichterConfig::unrunnableTestPaths()}) are removed from the SELECTION, never from
 * discovery, so a browser-only test stays real coverage everywhere else. And the size fields say how
 * much of the suite the selection is — a fact for the caller to act on, never a reason, because
 * "large" and "untrustworthy" are different claims and `determinable` already carries the second.
 *
 * @phpstan-import-type DetectChangesResult from HtmlFormatter
 * @phpstan-import-type UnreadImpact from UnreadFileImpact
 */
final class AffectedTests
{
    /**
     * Dispatch sites and files named in a reason before the rest collapses into a count. Matches the rendered
     * breadth cap the formatters already use, so a capped list reads the same wherever it appears.
     */
    private const int SITE_CAP = 15;

    /**
     * The full selection assembly for the current branch diff — one shared implementation
     * of the fail-safe contract for the CLI and MCP: untracked-file short-circuit,
     * base/diff-resolution failures as undetermined-with-reason, the empty-diff fast
     * path, then {@see select()} over a fresh {@see ImpactAnalyzer::detectChanges()} run.
     * `untrackedFiles` rides along for the CLI's stderr note and is stripped from every
     * stdout/structured document by the callers. Unexpected `Throwable`s escape.
     *
     * @param  DetectChangesResult|null  $analysisUsed  set to the analysis this selection was computed
     *   from, so a caller composing both halves of one report cannot describe two different runs; stays
     *   null when the diff never got that far (an unresolvable ref, an untracked file, nothing changed)
     * @param-out DetectChangesResult|null $analysisUsed
     * @param  SelectionProvenance|null  $provenance  set to why each file is in the selection, or out
     *   of it — what `--explain` answers from. An out-param rather than a document key: every
     *   document field reaches MCP structured content wholesale, so one that rode along would have
     *   to be stripped by each consumer.
     * @param-out SelectionProvenance $provenance
     * @param  TestReferenceIndex|null  $testsUsed  set to the index the analysis graded test references
     *   with, so a caller presenting the analysis grades with the same one. Null when there is no
     *   analysis or no `$fullAnalysis`, and under a named head, where `tests/` is not the analyzed state
     *   ({@see TestReferenceIndex::forHead()}). Internal: richter's own task-slice command and tool
     *   pass it, and it can change in a minor release
     * @param-out TestReferenceIndex|null $testsUsed
     * @param  bool  $explainWithheld  also find what the application files that a withdrawing file names
     *   would select, for `--explain` only: one more graph walk per such file, on a run that is not
     *   determinable anyway ({@see WithheldReaders})
     * @param  list<string>  $diffPaths  project-relative paths to limit the diff to; empty keeps the whole diff.
     *   A changed or untracked file outside them seeds nothing and gives no reason of its own, so
     *   `determinable` then speaks for the files under them ({@see ChangedPathFilter}). The graph still
     *   reads the whole working tree. A path that {@see ChangedPathFilter::of()} rejects makes the
     *   selection undetermined
     *
     * @return array{base: string, determinable: bool, reasons: list<string>, tests: list<string>, testsTotal: int, testsShare: float, testsExcluded: int, frontendTests: list<string>, unreferencedEntryPoints: int, unresolvedDispatchSites: list<array{file: string, line: int, dispatcher: string}>, unreadFiles: list<string>, untrackedFiles: list<string>}
     */
    public static function selectForCurrentDiff(GraphCache $graphs, ?string $requestedBase, bool $fresh = false, ?string $requestedHead = null, bool $fullAnalysis = false, ?array &$analysisUsed = null, ?SelectionProvenance &$provenance = null, ?TestReferenceIndex &$testsUsed = null, bool $explainWithheld = false, array $diffPaths = []): array
    {
        $provenance = new SelectionProvenance();
        $untracked = [];

        try {
            $base = RichterConfig::baseRef($requestedBase);
            // Inside the try: an unresolvable ref is an expected failure, and it has to come out as
            // an undetermined selection (exit 2, run the full suite) rather than escape to the
            // generic backstop, which would exit 1 and break the contract this command is for.
            $head = RichterConfig::headRef($requestedHead);
            // Inside the try for the same reason: a path that names nothing is an expected failure.
            $filter = ChangedPathFilter::of($diffPaths);

            // Only the working tree can be widened by an untracked file. An explicit head names a
            // COMMITTED tree, which a file that was never `git add`-ed cannot be part of, so
            // applying the guard there would force the full suite for exactly the dirty checkout
            // `--head` exists to analyse around.
            $untracked = RichterConfig::analysesWorkingTree($head) ? ChangedSymbols::untrackedRelevantFiles($filter) : [];

            if ($untracked !== []) {
                // An untracked (never `git add`-ed) file is invisible to every diff form — the
                // one gap the analysis can never close, so the selection is undetermined,
                // never silently narrowed.
                return self::undeterminedForCurrentDiff($base, [sprintf(
                    "%d untracked file(s) can't be analysed — `git add` them or run the full suite: %s",
                    count($untracked),
                    implode(', ', $untracked),
                )], $untracked);
            }

            ['changed' => $changed, 'outOfScope' => $outOfScope, 'includeChanged' => $includeChanged, 'includeRemoved' => $includeRemoved, 'includeAdded' => $includeAdded, 'configKeys' => $configKeys, 'inertDependencyFiles' => $inertDependencyFiles] = ChangedSymbols::resolveWithScope($base, $head, $filter);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            // A diff that can't be taken means the selection can't be determined — fail
            // toward the full suite.
            return self::undeterminedForCurrentDiff(is_string($requestedBase) ? $requestedBase : '', [$exception->getMessage()], $untracked);
        }

        // A test file the diff itself touched is affected by definition — no graph reasoning needed,
        // and none available: `tests/` is outside every lane the analysis reads. A DELETED one is
        // filtered out: the diff still names it, and handing a path that no longer exists to a test
        // runner fails the run this selection is meant to shorten.
        $changedTests = array_values(array_filter(
            TestReferenceIndex::runnableOnly($outOfScope),
            // Under `tests/` and still on disk. `$outOfScope` is every changed file no lane read, so
            // a `tools/SmokeTest.php` reaches here too and is no argument for the suite runner; a
            // DELETED test is a path that would fail the run this selection exists to shorten.
            static fn (string $file): bool => str_starts_with($file, 'tests/') && is_file(base_path($file)),
        ));

        // A spec the diff itself changed is affected the way a changed PHP test is, and for the same
        // reason: no lane can find it, because the endpoint-reference axis only ever suggests specs
        // that name a reached route. Collected from the diff's own paths, so a spec outside every
        // configured frontend path is still named.
        $changedFrontendTests = self::changedFrontendSpecs($changed, $outOfScope);

        $unrunnable = RichterConfig::unrunnableTestPaths();
        $suiteRunnable = TestReferenceIndex::runnableFiles(base_path('tests'), base_path());

        // The changed files no lane read and no glob calls harmless. Each either names the tests it
        // reaches or withdraws the selection: ignoring one is a determined answer that is too small.
        $unreadFiles = UnreadFileImpact::candidates(array_values(array_diff($outOfScope, $inertDependencyFiles)), RichterConfig::inertTestPaths());
        $sourceOf = static fn (string $file): ?string => is_file(base_path($file)) ? (string) file_get_contents(base_path($file)) : null;

        // Both are lazy: a docs-only diff must stay as cheap as it was.
        $graphOnce = self::once(static fn (): CodeGraph => $graphs->graph(fresh: $fresh));
        $testsOnce = self::once(static fn (): TestReferenceIndex => TestReferenceIndex::fromTests(base_path('tests'), base_path()));
        $unread = $unreadFiles === [] && $changedTests === [] ? UnreadFileImpact::none() : UnreadFileImpact::assess(
            $unreadFiles,
            $testsOnce,
            $graphOnce,
            $sourceOf,
            base_path(),
            $changedTests,
            $includeChanged,
            $includeRemoved,
            $includeAdded,
            $configKeys,
        );

        // One of each index for the selection and the explanation: both read the same tests.
        $frontendTestsOnce = self::once(self::configuredFrontendTestIndex(...));
        $unread = WithheldReaders::added($unread, $explainWithheld, $graphOnce, $head, $testsOnce, $frontendTestsOnce);

        if ($changed === [] && $unread['readers'] === []) {
            // The exclusion applies here too: a diff that edits ONLY a Dusk test never reaches
            // select(), and handing that path to `php artisan test` is the failure this key exists
            // to stop.
            $candidates = array_values(array_unique([...$changedTests, ...array_keys($unread['selected'])]));
            $partition = self::partitionUnrunnable($candidates, $unrunnable);
            $kept = $partition['kept'];
            sort($kept);

            foreach ([...$changedTests, ...$changedFrontendTests] as $file) {
                $provenance->changedFile($file);
            }

            UnreadFileImpact::recordIn($provenance, $unread);
            $provenance->excludedBy($partition['excluded']);
            // A withheld test the globs exclude is explained as excluded: it is in no selection.
            $provenance->excludedBy(self::partitionUnrunnable(array_keys($unread['withheld'] ?? []), $unrunnable)['excluded']);
            $provenance->considered(0, 0);

            $reasons = [...UnreadFileImpact::reasons($unread), ...SupportedPlatform::reasons()];

            return ['base' => $base, 'determinable' => $reasons === [], 'reasons' => $reasons, 'tests' => $kept]
                + self::sizeSignal($kept, $suiteRunnable, $unrunnable, count($candidates) - count($kept))
                + ['frontendTests' => $changedFrontendTests, 'unreferencedEntryPoints' => 0, 'unresolvedDispatchSites' => [], 'unreadFiles' => $unread['vetoed'], 'untrackedFiles' => $untracked];
        }

        $graph = $graphOnce();
        // One index for the selection and, under `$fullAnalysis` on the working tree, the analysis, so
        // one report gives one answer to "is this surface proven". Under a named head the selection
        // still reads it: those are the tests that will run.
        $selectionTests = $testsOnce();
        $selectionTests->useGraph($graph);

        $testsUsed = $fullAnalysis && RichterConfig::analysesWorkingTree($head) ? $selectionTests : null;
        // Parity lanes off: they only produce findings, which the selection never reads —
        // and the consumer lane would otherwise pay a whole frontend-tree scan on a CI
        // hot path for output this command discards. Entry-point attribution is off for the same
        // reason: it walks once per changed file to decide row ORDER, and this command reads the set.
        // `$fullAnalysis` is for a caller that needs the DOCUMENT as well as the selection —
        // `richter:task-slice` composes both — and would otherwise walk the graph a second time to get
        // it. It turns the two off-by-default lanes and, on the working tree, the test index back on; the selection reads the entry-point
        // SET, which neither lane moves, so it is identical either way and `TaskSliceTest` pins that.
        // `$analysisUsed` hands the caller exactly the analysis this selection was computed from, so
        // the two halves of one report can never describe different runs.
        $analysisUsed = new ImpactAnalyzer($graph)->detectChanges(
            $changed,
            payloadParityEnabled: $fullAnalysis ? null : false,
            tests: $testsUsed,
            attributionEnabled: $fullAnalysis,
            // Working-tree analyses only: a named head describes a commit the booted router does not.
            runtimeEvidenceRoot: RichterConfig::runtimeEvidenceRoot($head),
        );

        // An application file that names a changed config key or seeder runs differently, so it is
        // analysed as changed, for the selection only: the document a caller asked for describes
        // the diff.
        $selectionChanges = UnreadFileImpact::readersAsChanges($unread, $changed, $graph);
        $selectionAnalysis = $unread['readers'] === [] ? $analysisUsed : new ImpactAnalyzer($graph)->detectChanges(
            $selectionChanges,
            payloadParityEnabled: false,
            attributionEnabled: false,
            runtimeEvidenceRoot: RichterConfig::runtimeEvidenceRoot($head),
        );

        // For the selection only: the document the caller gets still reads the class UNRESOLVED.
        $wireOnly = WireOnlyClasses::in($selectionAnalysis['coverage'], $selectionChanges, $sourceOf, base_path(), $selectionTests);

        foreach ($wireOnly['placed'] as $file) {
            $selectionAnalysis['coverage'][$file] = 'analyzed';
        }

        foreach ($wireOnly['selected'] as $test => $reasons) {
            $unread['selected'][$test] = [...$unread['selected'][$test] ?? [], ...$reasons];
        }

        $unread = ToolingAttributes::addTo($unread, $changed, RichterConfig::toolingAttributes(), self::partitionUnrunnable($suiteRunnable, $unrunnable)['kept']);

        ['changed' => $selectionChanges, 'unread' => $unread] = AddedInterfaces::settle($selectionChanges, $unread, $head, base_path(), $selectionTests);

        $selection = self::select(
            $selectionAnalysis,
            $selectionChanges,
            $selectionTests,
            $graph->unresolvedDispatchSites(),
            $graph,
            $frontendTestsOnce(),
            $graph->hasUnparseableFiles(),
            $changedTests,
            $changedFrontendTests,
            $suiteRunnable,
            $unrunnable,
            $provenance,
            $unread,
            $changed,
        );

        return ['base' => $base] + $selection + ['untrackedFiles' => $untracked];
    }

    /**
     * A resolver that runs its factory at most once. The empty-diff path builds the test index only
     * when an unread file needs it, and several files then share the one scan.
     *
     * @template T
     *
     * @param  Closure(): T  $factory
     * @return Closure(): T
     */
    private static function once(Closure $factory): Closure
    {
        $resolved = null;

        return static function () use ($factory, &$resolved) {
            $resolved ??= [$factory()];

            return $resolved[0];
        };
    }

    /**
     * @param  list<string>  $reasons
     * @param  list<string>  $untracked
     * @return array{base: string, determinable: bool, reasons: list<string>, tests: list<string>, testsTotal: int, testsShare: float, testsExcluded: int, frontendTests: list<string>, unreferencedEntryPoints: int, unresolvedDispatchSites: list<array{file: string, line: int, dispatcher: string}>, unreadFiles: list<string>, untrackedFiles: list<string>}
     */
    private static function undeterminedForCurrentDiff(string $base, array $reasons, array $untracked): array
    {
        // The suite size is a property of the checkout, not of the diff, so it is still answerable
        // when the diff is not — and a caller reading `testsTotal` must not get an undefined key
        // just because the base ref would not resolve.
        $unrunnable = RichterConfig::unrunnableTestPaths();

        return ['base' => $base, 'determinable' => false, 'reasons' => $reasons, 'tests' => []]
            + self::sizeSignal([], TestReferenceIndex::runnableFiles(base_path('tests'), base_path()), $unrunnable, 0)
            + ['frontendTests' => [], 'unreferencedEntryPoints' => 0, 'unresolvedDispatchSites' => [], 'unreadFiles' => [], 'untrackedFiles' => $untracked];
    }

    /**
     * The frontend spec files the diff itself changed, taken from the diff's own paths — every
     * changed file, whether a lane analysed it or not, since a project without `frontend.roots`
     * configured drops its specs into the out-of-scope list instead. A DELETED spec is filtered
     * out for the reason a deleted PHP test is: handing a path that no longer exists to a runner
     * fails the run this selection exists to shorten.
     *
     * @param  list<ChangedFileSymbols>  $changed
     * @param  list<string>  $outOfScope
     * @return list<string>
     */
    private static function changedFrontendSpecs(array $changed, array $outOfScope): array
    {
        $paths = [
            ...array_map(static fn (ChangedFileSymbols $file): string => $file->file, $changed),
            ...$outOfScope,
        ];

        $specs = array_values(array_unique(array_filter(
            $paths,
            static fn (string $file): bool => FrontendTestIndex::isSpecFile($file) && is_file(base_path($file)),
        )));

        sort($specs);

        return $specs;
    }

    /**
     * The files left after the paths the runner cannot execute are removed. Globs are matched with
     * `fnmatch()`'s default flags, where `*` crosses `/` — so `tests/Browser/*` covers the whole
     * tree under it, which is the shape a project actually writes.
     *
     * @param  list<string>  $files
     * @param  list<string>  $globs
     * @return list<string>
     */
    private static function withoutUnrunnable(array $files, array $globs): array
    {
        return self::partitionUnrunnable($files, $globs)['kept'];
    }

    /**
     * {@see withoutUnrunnable()}, keeping which glob removed each dropped file — what `--explain`
     * needs to answer the first question a caller asks after configuring one.
     *
     * @param  list<string>  $files
     * @param  list<string>  $globs
     * @return array{kept: list<string>, excluded: array<string, string>}
     */
    private static function partitionUnrunnable(array $files, array $globs): array
    {
        if ($globs === []) {
            return ['kept' => $files, 'excluded' => []];
        }

        $kept = [];
        $excluded = [];

        foreach ($files as $file) {
            $matched = array_find($globs, static fn (string $glob): bool => fnmatch($glob, $file));
            if ($matched === null) {
                $kept[] = $file;

                continue;
            }

            $excluded[$file] = $matched;
        }

        return ['kept' => $kept, 'excluded' => $excluded];
    }

    /**
     * The three advisory size fields. `testsTotal` describes the SUITE, `testsExcluded` describes
     * THIS run — different sets, so adding them together means nothing. Both sides of the share come
     * from the same side of the exclusion filter: a numerator taken before the filter and a
     * denominator taken after it would overstate every selection.
     *
     * Advisory by construction — nothing here touches `reasons`, so nothing here can withdraw a
     * selection. "This selection is large" and "this selection cannot be trusted" are different
     * claims, and `determinable` already carries the second.
     *
     * @param  list<string>  $selected  the selection, already filtered
     * @param  list<string>  $suiteRunnable  every runnable file in the suite, unfiltered
     * @param  list<string>  $globs
     * @return array{testsTotal: int, testsShare: float, testsExcluded: int}
     */
    private static function sizeSignal(array $selected, array $suiteRunnable, array $globs, int $excluded): array
    {
        $total = count(self::withoutUnrunnable($suiteRunnable, $globs));

        return [
            'testsTotal' => $total,
            'testsShare' => $total === 0 ? 0.0 : round(count($selected) / $total, 2),
            'testsExcluded' => $excluded,
        ];
    }

    /**
     * Only when the bridge (or an explicit test path) is configured — an unconfigured
     * project must not pay a directory scan per run.
     */
    private static function configuredFrontendTestIndex(): ?FrontendTestIndex
    {
        if (RichterConfig::frontendRoots() === [] && RichterConfig::frontendTestPaths() === []) {
            return null;
        }

        return FrontendTestIndex::fromConfiguredPaths(base_path());
    }

    /**
     * @param  array{coverage: array<string, 'analyzed'|'unresolved'>, seeds?: list<string>, entryPoints: list<string>, selectionOnlyEntryPoints?: list<string>, selectionMiddlewareGroups?: list<string>, relationOnlyEntryPoints?: list<string>, selectionCallers?: list<array{depth: int, node: string, via: string}>, lowConfidence: bool, callers?: list<array{depth: int, node: string, via: string, file?: string, line?: int}>, dependencies?: list<array{depth: int, node: string, via: string, file?: string, line?: int}>, ...}  $result  an {@see ImpactAnalyzer::detectChanges()} result
     * @param  list<ChangedFileSymbols>  $changed
     * @param  CodeGraph|null  $graph  handed to the test index, which needs it for two entry-point
     *   shapes it cannot answer from `tests/` alone: a `schedule::` node, whose id is an opaque hash
     *   and only resolves through the command it runs, and a route driven by a CLASS rather than by
     *   its name or URI (a Livewire component, a Filament page). Without it both read unreferenced,
     *   which under-selects — the one direction this command must never fail in.
     * @param  FrontendTestIndex|null  $frontendTests  when given, frontend specs referencing a
     *   reached route are suggested under `frontendTests` — advisory for the JS runner, never an
     *   input to determinability (a route no spec references is not a blocker)
     * @param  list<array{file: string, line: int, dispatcher: string}>  $unresolvedDispatchSites  the
     *   dispatch statements whose target could not be followed ({@see CodeGraph::unresolvedDispatchSites()}).
     *   Taken as the sites rather than a flag so the reason can name them: "a dispatch somewhere could
     *   not be followed" leaves a reader with nothing to act on, which is what kept this verdict
     *   permanent for a project that has one.
     * @param  list<string>  $changedTests  runnable test files the diff itself touched. They are
     *   affected without any graph reasoning, and no lane here can find them — `tests/` is outside
     *   every tree the analysis reads. Folded into the selection so an undetermined verdict still
     *   names something correct instead of nothing.
     * @param  list<string>  $changedFrontendTests  frontend spec files the diff itself changed. They
     *   are seeded the way `$changedTests` is, and for the same reason: the frontend axis only
     *   suggests specs referencing a reached route, so a spec for a pure function has no endpoint to
     *   match and would otherwise be invisible while a PHP test in the same position is listed.
     * @param  list<string>  $suiteRunnableFiles  every runnable test file in the suite
     *   ({@see TestReferenceIndex::runnableFiles()}) — the denominator behind `testsShare`. Empty
     *   means the size is unknown, and the share reports 0.0 rather than guessing.
     * @param  list<string>  $unrunnablePaths  globs whose tests the runner cannot execute
     *   ({@see RichterConfig::unrunnableTestPaths()}). Applied HERE, to the selection and to the
     *   suite total, never to the index: an excluded test is still real coverage for the
     *   `[test-referenced]` annotation and for the risk ladder, and excluding it at discovery would
     *   turn a browser-covered route into a reported gap.
     * @param  SelectionProvenance|null  $provenance  filled in as the axes run, never recomputed
     *   afterwards — a second pass deriving "which axis would have matched this" is a second
     *   implementation of the selection rule, and two implementations of one rule drift
     * @param-out SelectionProvenance $provenance
     * @param  UnreadImpact  $unread  what the changed files no lane read mean for the selection
     *   ({@see UnreadFileImpact}): the tests they reach, and the files that withdraw the verdict
     * @param  list<ChangedFileSymbols>|null  $diffChanges  the diff's own changes, when `$changed`
     *   also holds files analysed only because they read a changed file. A route file of the diff
     *   withdraws the selection ({@see UntracedFiles}), and a route file that only reads a changed
     *   config key does not. Null means `$changed` is the diff
     * @return array{determinable: bool, reasons: list<string>, tests: list<string>, testsTotal: int, testsShare: float, testsExcluded: int, frontendTests: list<string>, unreferencedEntryPoints: int, unresolvedDispatchSites: list<array{file: string, line: int, dispatcher: string}>, unreadFiles: list<string>}
     */
    public static function select(array $result, array $changed, TestReferenceIndex $tests, array $unresolvedDispatchSites, ?CodeGraph $graph = null, ?FrontendTestIndex $frontendTests = null, bool $hasUnparseableFiles = false, array $changedTests = [], array $changedFrontendTests = [], array $suiteRunnableFiles = [], array $unrunnablePaths = [], ?SelectionProvenance &$provenance = null, array $unread = ['selected' => [], 'vetoed' => [], 'readers' => []], ?array $diffChanges = null): array
    {
        $provenance ??= new SelectionProvenance();
        $reasons = [...UnreadFileImpact::reasons($unread), ...UntracedFiles::reasons($diffChanges ?? $changed), ...SupportedPlatform::reasons(), ...self::unplacedReasons($result, $changed, $graph)];

        // A file the parser could not read (S1) contributes zero edges, so it could hide a caller of
        // ANY change — could-be-anything taint, unscopeable. It blocks determination globally.
        if ($hasUnparseableFiles) {
            $reasons[] = 'one or more app files could not be parsed — the graph is incomplete';
        }

        // An unfollowable dispatch (S2) hides a `dispatcher → target::handle` edge. It can only make
        // an invisible dispatcher a missing caller of the change when a possible dispatch TARGET is
        // in the change's upward-caller closure (or is the changed class). A change with no dispatch
        // target upstream cannot be reached through the hidden edge, so an unresolved dispatch
        // elsewhere is irrelevant to it — the scoping never under-selects (see changeReachesDispatchable).
        $blockingSites = $unresolvedDispatchSites !== [] && self::changeReachesDispatchable($result, $changed)
            ? $unresolvedDispatchSites
            : [];

        if ($blockingSites !== []) {
            $reasons[] = 'the graph contains job dispatches that could not be followed: ' . self::renderSites($blockingSites);
        }

        $uses = new UntracedUses($graph, base_path());

        // Both shapes the `$graph` param documents read unreferenced without it — under-selection.
        if ($graph instanceof CodeGraph) {
            $tests->useGraph($graph);
            $reasons = [...$reasons, ...UnreadMcpServers::reasons($graph, $result, $changed, self::classOfNode(...)), ...FrameworkBuiltClasses::reasons($result, $changed, $tests, $graph, $uses), ...RemovedAbilities::reasons($changed, $graph)];
        }

        $selected = [...$changedTests, ...array_keys($unread['selected'])];
        $frontendSelected = $changedFrontendTests;
        $unreferenced = 0;

        foreach ([...$changedTests, ...$changedFrontendTests] as $file) {
            $provenance->changedFile($file);
        }

        UnreadFileImpact::recordIn($provenance, $unread);

        // Selection also walks the entry points only its own walk reaches: fan-out surfaces, and
        // routes past the report's depth through free hops. A fan-out surface is context in the
        // report, since it cannot tell one class from another — but each is a route that really may
        // run the change, and a selection that skips them
        // under-selects, which is the one direction this command must never fail in.
        $entryPointsConsidered = [
            ...array_diff($result['entryPoints'], $result['relationOnlyEntryPoints'] ?? []),
            ...$result['selectionOnlyEntryPoints'] ?? [],
        ];

        foreach ($entryPointsConsidered as $entryPoint) {
            $referencingSpecs = $frontendTests?->testsReferencing($entryPoint) ?? [];
            $provenance->referencingEntryPoint($referencingSpecs, $entryPoint);
            $frontendSelected = [...$frontendSelected, ...$referencingSpecs];
            $referencing = $tests->testsSelecting($entryPoint);

            if ($referencing === null) {
                $reasons[] = "entry point \"{$entryPoint}\" could not be checked against the test suite";

                continue;
            }

            if ($referencing === []) {
                ++$unreferenced;

                continue;
            }

            // A reference inside a support trait or base class counts only when no test names the
            // entry point itself. A base class can name a URI for its own setup, and every test
            // extends it, so with a direct test its users add noise, not coverage.
            $runnable = TestReferenceIndex::runnableOnly($referencing);

            if ($runnable === []) {
                $runnable = $tests->runnableUsersOf($referencing) ?? [];
            }

            if ($runnable === []) {
                // The support file's users cannot be mapped (a Pest `uses()->in()`), or nothing uses
                // it — a smaller set would silently drop them.
                $reasons[] = "tests referencing \"{$entryPoint}\" live only in non-test support files — cannot map them to runnable tests: " . $tests->whySupportUnmapped($referencing);

                continue;
            }

            $provenance->referencingEntryPoint($runnable, $entryPoint);
            $selected = [...$selected, ...$runnable];
        }

        foreach ($result['selectionMiddlewareGroups'] ?? [] as $group) {
            $registering = TestReferenceIndex::runnableOnly($tests->testsRegisteringRoutesIn($group));
            $provenance->referencingEntryPoint($registering, "middleware::{$group}");
            $selected = [...$selected, ...$registering];
        }

        // A test can render a view with no route: `Livewire::test('profile.edit-form')`, or `view('posts.show')`.
        $selected = [...$selected, ...ViewReferences::testsRendering([...$result['seeds'] ?? [], ...array_column($result['selectionCallers'] ?? [], 'node')], $tests, $provenance)];

        // The import axis is broad but DIRECTIONAL — every changed class, every class that reaches
        // the change, and a rename's vanished old FQCN — because a unit test of an intermediate
        // caller never references an entry point. {@see classesToMatch()} says why the downstream
        // direction is not here. A test that builds the class through its factory, or uses a support
        // file that names it, counts too. Where the change is to known members, a class counts for
        // the tests that use one of them ({@see ImportAxis}). Models that run the change through a
        // custom query builder, a collection or a pivot class count too
        // ({@see ReachedMembers::modelsRunning()}), and so does a class that extends one of these.
        $classesConsidered = self::classesToMatch($result, ToolingAttributes::withoutAttributeOnlyFiles($changed), array_map(Fqcn::fromPath(...), array_keys($unread['readers'])));
        // Which members reach the change is only known when the graph shows every way to it. With a
        // reason against that, every import counts: a user may still run this selection.
        $reachedMembers = new ReachedMembers([...$result['seeds'] ?? [], ...array_column($result['selectionCallers'] ?? [], 'node')], $reasons === [] ? $graph : null, $changed, $uses);
        $models = $reachedMembers->modelsRunning($classesConsidered, $graph);
        $classesConsidered += $models + $reachedMembers->childrenOf($models + $classesConsidered, $graph?->parentClasses() ?? []);
        $selected = [...$selected, ...ImportAxis::testsOf($classesConsidered, $tests, $provenance, $reachedMembers)];

        // A test can hold an instance of a changed class without importing it: a factory builds a
        // subclass, a relation loads the model. A test that calls a changed method by a name only that
        // method has runs the change ({@see ChangedMethodNames}).
        $methodsConsidered = ChangedMethodNames::distinct($changed, $graph);
        $selected = [...$selected, ...ChangedMethodNames::testsCalling($methodsConsidered, $tests, $provenance)];

        $provenance->considered(count($entryPointsConsidered), count($classesConsidered), count($methodsConsidered));

        // All axes and the seeded set are unioned first, so a file reached two ways is counted once
        // — then the exclusion runs over the whole selection at once, which is where the count of
        // what it removed comes from.
        $selected = array_values(array_unique($selected));
        $partition = self::partitionUnrunnable($selected, $unrunnablePaths);
        $provenance->excludedBy($partition['excluded']);
        $provenance->excludedBy(self::partitionUnrunnable(array_keys($unread['withheld'] ?? []), $unrunnablePaths)['excluded']);

        $excluded = count($partition['excluded']);
        $selected = $partition['kept'];
        sort($selected);
        $frontendSelected = array_values(array_unique($frontendSelected));
        sort($frontendSelected);

        return [
            'determinable' => $reasons === [],
            'reasons' => $reasons,
            // The selection is still reported when not determinable — useful context — but a
            // consumer must treat it as incomplete and run the full suite.
            'tests' => $selected,
        ] + self::sizeSignal($selected, $suiteRunnableFiles, $unrunnablePaths, $excluded) + [
            'frontendTests' => $frontendSelected,
            'unreferencedEntryPoints' => $unreferenced,
            // The sites that blocked THIS selection, uncapped while the reason above stays capped:
            // the reason is prose for a reader, where 36 lines help nobody, and this is the
            // machine's copy, which must not lose the ones past the cap.
            //
            // Blockers, not an inventory. Sites the change cannot be reached through leave the
            // selection determinable and belong in no reason, so listing them here would report
            // work nobody has to do. `richter://graph/stats` carries the project-wide list.
            'unresolvedDispatchSites' => $blockingSites,
            // The same split for the reason about unread files: it names the first few, this all.
            'unreadFiles' => $unread['vetoed'],
        ];
    }

    /**
     * The app classes whose importers can count ({@see ImportAxis} asks which member they use), each
     * mapped to why it qualified — `changed` for a class the diff touched, `caller` for one that reaches
     * the change. The origin is what lets `--explain` name the relation instead of only the class.
     *
     * The axis is UPWARD ONLY, and that is a decision rather than an omission. A test importing a
     * class the change CALLS exercises that class: the callee did not change, and the test never
     * touches the code that did. A test importing a class that calls the change is the opposite —
     * it runs the changed code, and it may reference no entry point at all, which is the whole
     * reason this axis exists beside the entry-point one.
     *
     * The downstream half used to be included here. It selected the change's dependency closure to
     * depth six, which measured 97-99% of the whole suite on four real diffs of different shapes.
     * Nothing replaced it: every case it could have protected belongs to the caller half, the
     * changed-class half, or the entry-point axis.
     *
     * The caller half reads the walk without `model-relationship` and `model-to-policy` edges. A model
     * that only relates to the changed model does not call it, and through the related models of one
     * hub model a single change selected most of a real suite.
     *
     * @param  array{entryPoints: list<string>, selectionCallers?: list<array{depth: int, node: string, via: string}>, ...}  $result
     * @param  list<ChangedFileSymbols>  $changed
     * @param  list<string>  $readers  classes that name a changed file no analysis reads (a config
     *   file, a seeder, a path). One that the diff did not change itself is labelled `reader`, so
     *   `--explain` does not call it part of the diff
     * @return array<string, 'changed'|'caller'|'reader'>
     */
    private static function classesToMatch(array $result, array $changed, array $readers = []): array
    {
        $classes = [];

        foreach ($changed as $file) {
            if ($file->fqcn !== '') {
                // A reader the diff also changed keeps its members, and stays `changed`.
                $classes[$file->fqcn] = $file->members === [] && in_array($file->fqcn, $readers, strict: true) ? 'reader' : 'changed';
            }

            foreach ($file->directSeeds as $seed) {
                if (AppNamespace::isAppClass($seed)) {
                    $classes[$seed] = 'changed';
                }
            }
        }

        // A reader the graph holds no node for is not among the changes, and its tests still name it.
        foreach ($readers as $reader) {
            if (AppNamespace::isAppClass($reader)) {
                $classes[$reader] ??= 'reader';
            }
        }

        foreach ($result['selectionCallers'] ?? [] as $hop) {
            $class = explode('::', $hop['node'], 2)[0];

            // A changed class that is also its own caller keeps the stronger origin: the diff
            // touched it, which is the more direct thing to tell a reader.
            if (AppNamespace::isAppClass($class) && ! isset($classes[$class])) {
                $classes[$class] = 'caller';
            }
        }

        return $classes;
    }

    /**
     * The reasons for the changed files and members that have no place in the graph. Each names what
     * it is about, because a bare "a member could not be pinned" withdraws a whole test selection and
     * leaves the reader nothing to look at.
     *
     * A deleted file gets one reason of its own, that names the file once. Its class is unplaced as a
     * whole, so listing every member it had would bury the members a reader can act on.
     *
     * A changed service provider gets no reason here, deleted or not: {@see UntracedFiles} names it.
     *
     * @param  array{coverage: array<string, 'analyzed'|'unresolved'>, lowConfidence: bool, ...}  $result
     * @param  list<ChangedFileSymbols>  $changed
     * @return list<string>
     */
    private static function unplacedReasons(array $result, array $changed, ?CodeGraph $graph): array
    {
        $providers = array_column(array_filter($changed, static fn (ChangedFileSymbols $file): bool => $file->isServiceProvider), 'file');
        $unresolved = array_diff(array_keys($result['coverage'], 'unresolved', strict: true), $providers);
        // A self-contained component did not lower the confidence, so it is not named.
        $unpinned = $result['lowConfidence']
            ? array_filter(SelfContainedComponent::withoutComponents($changed, $graph), static fn (ChangedFileSymbols $file): bool => $file->uncertainMembers() !== [] && ! $file->isServiceProvider)
            : [];

        $deleted = array_column(array_filter($changed, static fn (ChangedFileSymbols $file): bool => $file->isDeletedFile), 'file');
        $deleted = array_values(array_intersect($deleted, [...$unresolved, ...array_column($unpinned, 'file')]));

        $unresolved = array_values(array_diff($unresolved, $deleted));
        $members = self::renderUnpinnable(array_filter($unpinned, static fn (ChangedFileSymbols $file): bool => ! in_array($file->file, $deleted, strict: true)));
        $reasons = [];

        if ($deleted !== []) {
            $reasons[] = 'the diff deletes file(s) whose class code or a package can still use, so the tests that ran it cannot be found: ' . self::renderCapped($deleted);
        }

        if ($unresolved !== []) {
            $reasons[] = 'changed file(s) could not be placed in the graph (UNRESOLVED): ' . self::renderCapped($unresolved);
        }

        // `lowConfidence` is set from these very members, so an empty list without a deleted file, a
        // provider or a settled declaration does not happen in practice. The fallback keeps the veto when it does.
        if ($members !== '' || ($result['lowConfidence'] && [...$deleted, ...$providers, ...AddedInterfaces::settledIn($changed)] === [])) {
            $reasons[] = 'a changed member could not be pinned to a graph node (low confidence): '
                . ($members === '' ? 'the member could not be named' : $members);
        }

        return $reasons;
    }

    /**
     * The members a low-confidence run could not pin, one entry per file: `file (property title,
     * class declaration)`. The kind is the part that decides what to do about it: a property or a
     * class-level modifier has no member node by design, so there is nothing to restructure.
     *
     * A class-level modifier change carries an EMPTY member name, because the declaration itself
     * changed.
     *
     * @param  array<ChangedFileSymbols>  $files
     */
    private static function renderUnpinnable(array $files): string
    {
        return implode('; ', array_map(static fn (ChangedFileSymbols $file): string => sprintf('%s (%s)', $file->file, implode(', ', array_map(
            static fn (MemberChange $member): string => $member->name === '' ? 'class declaration' : "{$member->kind} {$member->name}",
            $file->uncertainMembers(),
        ))), $files));
    }

    /**
     * Whether a possible dispatch target ({@see DispatchTarget}) is the changed class itself or sits
     * in the change's upward-caller closure. This is the ONLY condition under which an unfollowable
     * dispatch (S2) can under-select the change's tests: the hidden `dispatcher → target::handle`
     * edge inserts a missing caller only when such a target reaches the change. The uncertainty
     * direction is safe — DispatchTarget fails toward "yes", so this over-fires rather than under.
     *
     * Why this is not FINER, since a finer version is the obvious thing to ask for — scope the reason to
     * what the diff can reach, so a dispatch in an unrelated subtree stops vetoing selection.
     *
     * It already is, as far as it soundly can be. The hidden edge is `dispatcher → unknownJob::handle`, and
     * it matters exactly when that job is upstream of the change — which is the question this asks.
     * Narrowing it to "the job THIS site could dispatch" needs the target, and not naming the target is
     * what made the dispatch unfollowable in the first place; for a chain of closures there is no class to
     * name at all. In a large application with jobs throughout, the honest answer to the sound question is
     * simply yes.
     *
     * So the way past a site is not a looser rule here but a stricter reader there: a shape that can be
     * followed stops being a site at all. {@see AccumulatedArrayJobs} is the most recent of those, and
     * removing a site outright is always better than excusing one.
     *
     * @param  array{callers?: list<array{node: string, depth: int, via: string, file?: string, line?: int}>, ...}  $result
     * @param  list<ChangedFileSymbols>  $changed
     */
    private static function changeReachesDispatchable(array $result, array $changed): bool
    {
        foreach ($changed as $file) {
            if ($file->fqcn !== '' && DispatchTarget::matches($file->fqcn)) {
                return true;
            }
        }

        $callers = $result['callers'] ?? [];

        foreach ($callers as $hop) {
            $class = self::classOfNode($hop['node']);

            if ($class !== null && DispatchTarget::matches($class)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The sites as one comma-separated `file:line (Dispatcher::method)` run, capped like every other
     * rendered breadth list in the reports ({@see ImpactFormatter}'s `LIST_CAP`) — a project that
     * dispatches dynamically throughout would otherwise bury the other reasons beside this one.
     *
     * @param  list<array{file: string, line: int, dispatcher: string}>  $sites
     */
    private static function renderSites(array $sites): string
    {
        return self::renderCapped(array_map(
            static fn (array $site): string => "{$site['file']}:{$site['line']} ({$site['dispatcher']})",
            $sites,
        ));
    }

    /** @param  list<string>  $entries */
    private static function renderCapped(array $entries): string
    {
        $shown = array_slice($entries, 0, self::SITE_CAP);
        $rendered = implode(', ', $shown);
        $rest = count($entries) - count($shown);

        return $rest > 0 ? "{$rendered}, … and {$rest} more" : $rendered;
    }

    /**
     * The class FQCN a graph node id refers to, or null for a node whose structural prefix is never
     * a bus-dispatch target (a route/view/command/schedule/middleware/model/MCP-server surface, or an
     * ambiguous short controller/action id). A plain `Class::method` id yields its class segment.
     */
    private static function classOfNode(string $node): ?string
    {
        foreach (['route::', 'view::', 'command::', 'schedule::', 'middleware::', 'model::', 'controller::', 'action::', McpServerTracer::NODE_PREFIX, McpServerTracer::UNREAD_PREFIX] as $prefix) {
            if (str_starts_with($node, $prefix)) {
                return null;
            }
        }

        return explode('::', $node, 2)[0];
    }
}
