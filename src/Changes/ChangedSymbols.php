<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use Closure;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use SanderMuller\Richter\Analysis\ConfigKeyChanges;
use SanderMuller\Richter\Analysis\DevOnlyDependencyChange;
use SanderMuller\Richter\Analysis\Hazards\GuardCalls;
use SanderMuller\Richter\Analysis\Hazards\GuardMiddleware;
use SanderMuller\Richter\Analysis\Hazards\HazardLanes;
use SanderMuller\Richter\Analysis\Hazards\ModelTables;
use SanderMuller\Richter\Analysis\IncludedFiles;
use SanderMuller\Richter\Analysis\RequestFieldParser;
use SanderMuller\Richter\Analysis\ResourceKeyParser;
use SanderMuller\Richter\Support\Fqcn;
use SanderMuller\Richter\Support\GitProjectPaths;
use SanderMuller\Richter\Support\RichterConfig;
use SanderMuller\Richter\Tracers\EagerLoadStringChecker;
use SanderMuller\Richter\Tracers\FeatureGateChecker;
use SanderMuller\Richter\Tracers\InertiaPageChecker;

/** Resolves which class members a branch changed (and how) vs a base ref, so impact seeds on the member not the file. {@see resolve()} holds git plumbing; {@see classifyFile()} is pure over source + hunk. */
final class ChangedSymbols
{
    /**
     * The changed members alone. Every caller that only seeds impact uses this; a caller that also
     * has to tell the user what it did *not* look at wants {@see resolveWithScope()}.
     *
     * @param  string  $head  see {@see resolveWithScope()}
     * @return list<ChangedFileSymbols>
     *
     * @throws RuntimeException when the git diff fails (missing base ref / not a checkout).
     */
    public static function resolve(string $base, string $head = 'HEAD'): array
    {
        return self::resolveWithScope($base, $head)['changed'];
    }

    /**
     * The changed members, plus the changed files no lane here analyses.
     *
     * A file the diff touched that is neither PHP under `app/`, nor under a configured frontend
     * root, nor a Blade view falls through every branch below and contributes nothing. That is
     * correct — none of them can reach a backend entry point — but silently dropping them lets a
     * diff of a stylesheet, a CI workflow and a lockfile print `No changed PHP files under app/`,
     * which a reader takes for "no impact" rather than "not looked at". The caller reports the
     * count; this method is the only place that knows which files those were.
     *
     * @param  string  $head  `HEAD` diffs the working tree against the merge-base with `$base`, so
     *   uncommitted and staged edits are included and line up with {@see headSource()}'s working-tree
     *   read (no hunk/source desync); any other ref replays its committed tree via `$base...$head`,
     *   reading both sides from git so a historical diff (e.g. a benchmark fix commit) is unaffected.
     * @param  ChangedPathFilter  $diffPaths  a changed file it does not keep is dropped before any lane reads
     *   it, so no returned key names it
     * @return array{changed: list<ChangedFileSymbols>, outOfScope: list<string>, includeChanged: list<string>, includeRemoved: array<string, list<string>>, includeAdded: list<string>, configKeys: array<string, list<string>|null>, inertDependencyFiles: list<string>}
     *   `configKeys`: each changed config file no lane reads => its changed keys, or null when
     *   they are not known ({@see ConfigKeyChanges})
     *
     * @throws RuntimeException when the git diff fails (missing base ref / not a checkout).
     */
    public static function resolveWithScope(string $base, string $head = 'HEAD', ChangedPathFilter $diffPaths = new ChangedPathFilter()): array
    {
        // Resolved first: HEAD mode needs it to build the diff range below, and a broken base ref
        // fails here before a second, redundant git invocation would fail again in the diff itself.
        $mergeBaseResult = Process::path(base_path())->run(['git', 'merge-base', '--end-of-options', $base, $head]);

        if (! $mergeBaseResult->successful()) {
            throw new RuntimeException("git diff against '{$base}' failed: " . trim($mergeBaseResult->errorOutput()));
        }

        $mergeBase = trim($mergeBaseResult->output());

        // Dropped before the work, not after: a run that throws part-way through must not leave the
        // previous diff's evidence standing for the next one. A long-lived process (the MCP server)
        // resolves many diffs, and reporting one diff's sibling reads against another's evidence
        // would be a finding about code this run never looked at.
        SiblingReadIndex::forget();

        // HEAD mode compares the working tree against the merge-base (a single ref diffs the working
        // tree against it); any other ref keeps the three-dot committed-tree form untouched.
        $diffRange = $head === 'HEAD' ? [$mergeBase] : ["{$base}...{$head}"];

        // `--relative` scopes the diff to the process cwd (base_path()) and emits paths relative to
        // it, so the `app/`/`resources/` gates below match whether base_path() is the repo root or a
        // subdirectory of a larger repo. At the repo root it is a no-op (paths are already
        // root-relative and nothing is out of scope), so the common case is byte-for-byte unchanged.
        // The prefixes are set because a user's `diff.mnemonicPrefix` replaces `a/` and `b/` with `i/` and
        // `w/`, and the parser strips `a/` and `b/` only.
        $diff = Process::path(base_path())->run(['git', '-c', 'core.quotepath=off', 'diff', '-U0', '--relative', '--src-prefix=a/', '--dst-prefix=b/', '--end-of-options', ...$diffRange]);

        if (! $diff->successful()) {
            throw new RuntimeException("git diff against '{$base}' failed: " . trim($diff->errorOutput()));
        }

        // Resolved once here (not per file): the diff paths are base_path()-relative via `--relative`,
        // but `git show {ref}:PATH` resolves PATH against the repo root, so baseSource()/headSource()
        // re-root through this prefix. Empty at the repo root, so the common case is unchanged. Null
        // (rev-parse failed in a checkout the diff already proved valid — near-unreachable) coalesces
        // to '': a wrong `git show` path then returns null, which the unreadable-base guard below and
        // the existing unreadable-head guard both turn into a coarse seed — fail-closed, never
        // falsely additive.
        $prefix = GitProjectPaths::prefix() ?? '';

        $changed = [];
        $outOfScope = [];
        // The files no lane reads => their base path, for the includes they change.
        $outOfScopeBasePaths = [];
        $outOfScopeNew = [];

        // One checker shared across every classified file: its instance cache bounds the model
        // scan to once per invocation, while a fresh run always rebuilds the set — a relation
        // added since the previous run (same long-lived process) is seen, never a false alarm.
        // Same rule as the checkers below: a fresh run rebuilds. The project's middleware alias map is
        // read from disk, and a long-lived process that resolved one checkout must not answer for the
        // next with the first one's map. The model-to-table map is scanned from disk on the same terms.
        GuardMiddleware::flush();
        ModelTables::flush();

        $eagerLoadChecker = new EagerLoadStringChecker();
        $featureGateChecker = new FeatureGateChecker(RichterConfig::featureGateMethods());
        $toolingAttributes = array_keys(RichterConfig::toolingAttributes());
        $baseOf = static fn (string $file): ?string => self::baseSource($mergeBase, $file, $prefix);
        $headOf = static fn (string $file): ?string => self::headSource($head, $file, $prefix);
        $classSource = ClassSources::reader($baseOf, $headOf);
        $inertiaPageChecker = new InertiaPageChecker();
        $frontendChanges = new FrontendChanges();

        $hunks = MovedOutOfApp::addTo($diffPaths->diff(UnifiedDiffParser::parse($diff->output())), $baseOf, $headOf);

        foreach ($hunks as $file => $hunk) {
            // Before every branch: the new path can be any file kind, the old one still went away.
            array_push($changed, ...NonPhpFileChange::renamedAway(
                $file,
                $hunk['oldPath'],
                static fn (): ?string => self::baseSource($mergeBase, $hunk['oldPath'], $prefix),
                static fn (): ?string => self::headSource($head, $hunk['oldPath'], $prefix),
            ));

            if (str_starts_with($file, 'app/') && str_ends_with($file, '.php')) {
                $changed[] = self::appPhpChange($file, $hunk, $head, $mergeBase, $prefix, $eagerLoadChecker, $featureGateChecker, $inertiaPageChecker, $classSource, $toolingAttributes);

                continue;
            }

            // A changed frontend file (opt-in via richter.frontend.roots) seeds the route nodes of
            // the backend endpoints it references — Wayfinder imports and Ziggy route() calls.
            if ($frontendChanges->handles($file)) {
                $headSrc = self::headSource($head, $file, $prefix);

                // Same honesty rule as the PHP branch above: a diff that adds lines proves the file
                // exists at head, so an unreadable head is an I/O failure, not a deletion — scanning
                // '' would read as a determined "no references", the forbidden falsely-empty result.
                if ($headSrc === null && $hunk['added'] !== []) {
                    $changed[] = new ChangedFileSymbols($file, '', [], cosmeticOnly: false,
                        findings: ['frontend source could not be read at head — references could not be checked'],
                        unresolvedFrontendReferences: true);

                    continue;
                }

                $changed[] = $frontendChanges->resolve($file, $headSrc, self::baseSource($mergeBase, $hunk['oldPath'], $prefix));

                continue;
            }

            // A file no hazard lane reaches — a route file, the middleware-group bootstrap, a
            // migration, a Blade view. Each has its own reader; sources are resolved lazily so an
            // unclaimed file costs no `git show`.
            $nonPhp = NonPhpFileChange::resolve(
                $file,
                static fn (): ?string => self::headSource($head, $file, $prefix),
                static fn (): ?string => self::baseSource($mergeBase, $hunk['oldPath'], $prefix),
                $hunk['isNew'],
                $hunk['added'] !== [],
                $frontendChanges,
                $featureGateChecker,
            );

            if ($nonPhp instanceof ChangedFileSymbols) {
                $changed[] = $nonPhp;

                continue;
            }

            // Nothing above analyses this file. A file the frontend configuration declines to scan
            // (generated Wayfinder output, a `.d.ts`) was not overlooked but configured away, and
            // reporting it would make the note noisiest on exactly the churn the user silenced.
            if (! $frontendChanges->isDeliberatelyIgnored($file)) {
                $outOfScope[] = $file;
                $outOfScopeBasePaths[$file] = $hunk['oldPath'];
                $outOfScopeNew[$file] = $hunk['isNew'];
            }
        }

        $changed = DeletedClass::settle($changed, $hunks, $head, $classSource);
        $changed = RemovedEnumCase::settle($changed, $hunks, $head, $classSource);

        // HEAD mode only: an explicit head names a committed tree that a file which was never
        // `git add`-ed cannot be part of. {@see MigrationChanges::resolveUntracked()} says why a
        // migration is the one untracked shape worth reading rather than only warning about.
        if ($head === 'HEAD') {
            $changed = [...$changed, ...MigrationChanges::resolveUntracked(
                self::untrackedMigrations($diffPaths),
                static fn (string $file): ?string => self::headSource($head, $file, $prefix),
            )];
        }

        // Built here because this is the only place both trees are reachable, and memoized rather
        // than returned: the analyzer is reached through two commands and an MCP tool, and a new
        // return key would carry it to some of them and not others.
        SiblingReadIndex::remember(SiblingReadIndex::build(
            $changed,
            static fn (string $directory): array => SiblingReadIndex::baseDirectoryListing($mergeBase, $directory, $prefix),
            static fn (string $file): ?string => self::baseSource($mergeBase, $file, $prefix),
            static fn (string $file): ?string => self::headSource($head, $file, $prefix),
        ));

        $includes = IncludedFiles::changesIn(
            $outOfScopeBasePaths,
            static fn (string $file): ?string => self::baseSource($mergeBase, $file, $prefix),
            static fn (string $file): ?string => self::headSource($head, $file, $prefix),
        );

        return [
            'changed' => $changed,
            'outOfScope' => $outOfScope,
            'includeChanged' => $includes['changed'],
            'includeRemoved' => $includes['removed'],
            'includeAdded' => array_values(array_filter($includes['changed'], static fn (string $file): bool => $outOfScopeNew[$file] ?? false)),
            // Both trees are only reachable here.
            'configKeys' => ConfigKeyChanges::of(
                $outOfScopeBasePaths,
                $outOfScopeNew,
                static fn (string $file): ?string => self::baseSource($mergeBase, $file, $prefix),
                static fn (string $file): ?string => self::headSource($head, $file, $prefix),
            ),
            'inertDependencyFiles' => DevOnlyDependencyChange::inertFiles(
                $outOfScope,
                static fn (string $file): ?string => self::baseSource($mergeBase, $file, $prefix),
                static fn (string $file): ?string => self::headSource($head, $file, $prefix),
                base_path(),
            ),
        ];
    }

    /**
     * The untracked migrations {@see resolveWithScope()} analyses in HEAD mode — the subset of
     * {@see untrackedRelevantFiles()} that has a reader able to work from the working tree alone.
     * Callers that only WARN about untracked files exclude these, because they are not unanalysed.
     *
     * @return list<string>
     */
    public static function untrackedMigrations(ChangedPathFilter $diffPaths = new ChangedPathFilter()): array
    {
        return array_values(array_filter(self::untrackedRelevantFiles($diffPaths), MigrationChanges::handles(...)));
    }

    /**
     * Untracked (never `git add`-ed) files under `app/`, `routes/`, the Blade views root, or a
     * configured frontend root, plus `bootstrap/app.php` — the one gap `git diff` can never close: a brand-new uncommitted file shows in
     * no diff form, HEAD-mode or otherwise, so it stays invisible however faithfully `resolve()`
     * reads the rest of the working tree. Callers surface this as an honest stderr-only warning
     * (never stdout, so `--json`/`--plain` output contracts stay intact) rather than pretend the
     * analysis saw everything.
     *
     * @param  ChangedPathFilter  $diffPaths  drops the files it does not keep, so they get no warning either
     * @return list<string> project-relative paths; empty when `git status` fails or nothing matches
     */
    public static function untrackedRelevantFiles(ChangedPathFilter $diffPaths = new ChangedPathFilter()): array
    {
        $status = Process::path(base_path())->run(['git', '-c', 'core.quotepath=off', 'status', '--porcelain', '--end-of-options']);

        if (! $status->successful()) {
            return [];
        }

        // `routes/` rides along because a route file is now read for the guards its routes declare,
        // and a brand-new one that was never `git add`-ed carries exactly the routes a reviewer has
        // not seen yet. `database/migrations/` rides along for the same reason and more sharply: a new
        // file IS the normal migration shape, so an unadded one is the commonest way a schema drop
        // reaches a branch unseen.
        $roots = ['app/', 'resources/views/', 'routes/', 'database/migrations/', 'bootstrap/app.php', ...array_map(
            static fn (string $root): string => rtrim($root, '/') . '/',
            RichterConfig::frontendRoots(),
        )];

        // `status --porcelain` prints repo-root-relative paths even from a subdirectory, so
        // GitProjectPaths re-roots each to base_path() before the roots (base_path()-relative) match,
        // dropping anything outside base_path()'s subtree and failing closed if the layout is unknown.
        $untrackedPaths = array_map(
            static fn (string $line): string => UnifiedDiffParser::unquote(substr($line, 3)),
            array_values(array_filter(
                explode("\n", $status->output()),
                static fn (string $line): bool => str_starts_with($line, '?? '),
            )),
        );

        return GitProjectPaths::relevantUntracked($untrackedPaths, $roots, $diffPaths->keeps(...));
    }

    /**
     * One changed PHP file under `app/`, classified to its members. Split out of the diff loop
     * because the loop sits at the class's complexity ceiling, so its branches live beside it.
     *
     * @param  array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>, oldPath: string, isNew: bool}  $hunk
     * @param  Closure(string, bool): ?string  $classSource
     * @param  list<string>  $toolingAttributes  the `richter.tests.tooling_attributes` entries
     */
    private static function appPhpChange(string $file, array $hunk, string $head, string $mergeBase, string $prefix, EagerLoadStringChecker $eagerLoadChecker, FeatureGateChecker $featureGateChecker, InertiaPageChecker $inertiaPageChecker, Closure $classSource, array $toolingAttributes): ChangedFileSymbols
    {
        $isPureRename = $hunk['added'] === [] && $hunk['removed'] === [] && $hunk['oldPath'] !== $file;
        $headSrc = self::headSource($head, $file, $prefix);
        // Use the pre-change path so a rename still resolves the base-side members.
        $baseSrc = $isPureRename ? null : self::baseSource($mergeBase, $hunk['oldPath'], $prefix);

        $change = match (true) {
            // A 100%-similarity rename emits no hunks, but the old FQCN disappears — every caller of it
            // breaks. Never cosmetic: seed the vanished old FQCN directly (head-tree callers still
            // reference it) and the new FQCN coarsely (a class-level change with no member to pin).
            $isPureRename => new ChangedFileSymbols($file, Fqcn::fromPath($file), [self::coarseClassChange()],
                cosmeticOnly: false, directSeeds: [Fqcn::fromPath($hunk['oldPath'])]),
            // An unreadable head source (failed `git show` on a diff that *adds* lines, so the file
            // must exist at head) cannot classify — an empty string would read as cosmetic/additive,
            // the forbidden falsely-empty "no impact". Seed coarsely instead. A pure deletion
            // legitimately has no head source and classifies from the base side in classifyFile().
            $headSrc === null && $hunk['added'] !== [] => new ChangedFileSymbols($file, Fqcn::fromPath($file), [self::coarseClassChange()], cosmeticOnly: false),
            default => self::classifyFile($file, $headSrc ?? '', $baseSrc,
                ['added' => $hunk['added'], 'removed' => $hunk['removed']],
                $eagerLoadChecker, $featureGateChecker, $inertiaPageChecker, isNew: $hunk['isNew'], classSource: $classSource, toolingAttributes: $toolingAttributes, isDeleted: $headSrc === null),
        };

        return ServiceProviderChange::mark($change, $headSrc, $baseSrc, $classSource, $toolingAttributes);
    }

    /**
     * @param  array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>}  $hunk
     * @param  (Closure(string, bool): ?string)|null  $classSource  another app class's source on the base side (true) or the head side (false)
     * @param  list<string>  $toolingAttributes  the `richter.tests.tooling_attributes` entries ({@see ToolingAttributes})
     * @param  bool  $isDeleted  whether the file is gone at head, which only the reason text reads
     */
    public static function classifyFile(string $file, string $headSrc, ?string $baseSrc, array $hunk, ?EagerLoadStringChecker $eagerLoadChecker = null, ?FeatureGateChecker $featureGateChecker = null, ?InertiaPageChecker $inertiaPageChecker = null, bool $isNew = false, ?Closure $classSource = null, array $toolingAttributes = [], bool $isDeleted = false): ChangedFileSymbols
    {
        // A null base on a file that is NOT genuinely new is an unreadable base — an I/O failure (a
        // transient `git show` error, or a mis-rooted path in a nested-app repo). Classifying its head
        // members against the empty base would mark a real change's members CHANGE_ADDED (additive /
        // no-impact) and silently under-select — the cardinal rule's forbidden failure. Seed a coarse
        // class change. `$isNew` (from the diff's `--- /dev/null`, {@see UnifiedDiffParser}) is the only
        // signal that distinguishes this from a real new file, which is legitimately additive.
        if ($baseSrc === null && ! $isNew) {
            return new ChangedFileSymbols($file, Fqcn::fromPath($file), [self::coarseClassChange()], cosmeticOnly: false, isDeletedFile: $isDeleted);
        }

        ['hunk' => $hunk, 'entries' => $changedAttributes, 'onlyAttributes' => $onlyAttributes] = ToolingAttributes::strip($hunk, $headSrc, $baseSrc, $toolingAttributes);
        $head = MemberResolver::resolve($headSrc);
        $base = $baseSrc !== null ? MemberResolver::resolve($baseSrc) : ['parsed' => true, 'members' => [], 'classRanges' => []];

        $differs = NameResolvedChange::unitComparison($headSrc, $baseSrc, $toolingAttributes);
        $members = self::changedMembers($file, $hunk, $head['members'], $base['members'], $headSrc, $baseSrc, $differs);
        $members = PropertyDefaultChange::refine($members, Fqcn::fromPath($file), $headSrc, $baseSrc, $classSource);

        // A new file ($baseSrc === null) is additive as a whole — its class header/braces must not read as a class-level modification.
        $classLevelChange = $baseSrc !== null && self::hasClassLevelChange($hunk, $head, $base, $differs);

        if ($classLevelChange) {
            $members = McpMetadataChange::pinnedTo($members, $headSrc, $baseSrc) ?? [...$members, self::coarseClassChange()];
        }

        $members = NameResolvedChange::addTo($members, $hunk, $head, $base, $headSrc, $baseSrc, $classLevelChange, $toolingAttributes);

        // An unparseable changed side must not read as cosmetic — a real change we can't map to a member falls back to a coarse class seed rather than seeding nothing.
        $parseFailed = (! $head['parsed'] && $hunk['added'] !== []) || ($baseSrc !== null && ! $base['parsed'] && $hunk['removed'] !== []);

        if ($members === [] && $parseFailed) {
            $members[] = self::coarseClassChange();
        }

        [$modelFieldSet, $addedModelFields] = self::modelFields($file, $isNew, $headSrc, $baseSrc);
        [$removedResourceKeys, $addedResourceKeys] = ResourceKeyParser::diffFor($file, $isNew, $headSrc, $baseSrc);
        [$removedRequestFields, $addedRequestFields] = RequestFieldParser::diffFor($file, $isNew, $headSrc, $baseSrc);
        $inlineRequestFields = RequestFieldParser::inlineDiffFor($file, $isNew, $headSrc, $baseSrc);
        [$hazards, $addedHazardTokens, $hazardFindings] = HazardLanes::for($file, $isNew, $headSrc, $baseSrc);

        ['members' => $members, 'seeds' => $serverSeeds, 'cosmeticOnly' => $cosmeticOnly] = McpServerListChange::split($members, Fqcn::fromPath($file), $headSrc, $baseSrc);

        return new ChangedFileSymbols($file, Fqcn::fromPath($file), $members, $cosmeticOnly, directSeeds: $serverSeeds, findings: [...self::sourceFindings($members, $head['members'], $headSrc, $eagerLoadChecker, $featureGateChecker, $inertiaPageChecker), ...$hazardFindings], modelFieldSet: $modelFieldSet, addedModelFields: $addedModelFields, isNewFile: $isNew, removedResourceKeys: $removedResourceKeys, addedResourceKeys: $addedResourceKeys, removedRequestFields: $removedRequestFields, addedRequestFields: $addedRequestFields, inlineRequestFields: $inlineRequestFields, hazards: $hazards, addedHazardTokens: $addedHazardTokens, siblingReads: SiblingReads::forChangedMembers($file, $headSrc, $members), guardArrivals: GuardCalls::arrivals($file, $headSrc, $baseSrc, $isNew), toolingAttributes: $changedAttributes, onlyToolingAttributes: $onlyAttributes, isDeletedFile: $isDeleted);
    }

    /**
     * The members the diff touches, each with what the change did to it.
     *
     * @param  array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>}  $hunk
     * @param  list<array{name: string, kind: string, resolvable: bool, start: int, end: int}>  $headMembers
     * @param  list<array{name: string, kind: string, resolvable: bool, start: int, end: int}>  $baseMembers
     * @param  Closure(string): bool  $differs  {@see NameResolvedChange::unitComparison()}
     * @return list<MemberChange>
     */
    private static function changedMembers(string $file, array $hunk, array $headMembers, array $baseMembers, string $headSrc, ?string $baseSrc, Closure $differs): array
    {
        $baseSpans = self::spansByKey($baseMembers);
        $headSpans = self::spansByKey($headMembers);

        $members = [];

        // Modified/added: a HEAD member whose span a `+` line falls within, or whose BASE span a `-`
        // line does, as when a line is deleted. A name that occurs twice in the file, in a second
        // class or in an anonymous class inside the method, is one member with several spans.
        foreach ($headMembers as $member) {
            $key = self::memberKey($member);
            $existedBefore = isset($baseSpans[$key]);
            $added = self::textsIn($hunk['added'], $headSpans[$key]);
            $removed = self::textsIn($hunk['removed'], $baseSpans[$key] ?? []);

            if ($added === [] && $removed === []) {
                continue;
            }

            // The line texts are compared without their whitespace, so equal texts can still hold a
            // changed space inside a string, or a statement that moved.
            if ($existedBefore && self::normalize($added) === self::normalize($removed) && ! $differs($key)) {
                continue;
            }

            $members[] = new MemberChange(
                $member['name'],
                $member['kind'],
                self::changeTypeFor($existedBefore, $headSrc, $baseSrc, $member, $file),
                $member['resolvable'],
            );
        }

        // Removed: a BASE member whose span a `-` line falls within and that is gone from HEAD.
        foreach ($baseMembers as $member) {
            $key = self::memberKey($member);
            if (isset($headSpans[$key])) {
                continue;
            }

            if (self::textsIn($hunk['removed'], [$member]) === []) {
                continue;
            }

            $members[] = new MemberChange(
                $member['name'],
                $member['kind'],
                MemberChange::CHANGE_REMOVED,
                $member['resolvable'],
            );
        }

        return $members;
    }

    /**
     * The payload-parity checker's diff-time inputs for a changed `app/Models` file: the head-side
     * field union and the names added by this diff. `$isNew` (a brand-new model has no established
     * payload contract yet) and an unreadable base (already coarse-seeded above, before this runs)
     * both carry nothing — this is reached only past that early return, so `$baseSrc` is never null
     * here for a genuinely existing model.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function modelFields(string $file, bool $isNew, string $headSrc, ?string $baseSrc): array
    {
        if ($isNew || $baseSrc === null || ! str_starts_with($file, 'app/Models/')) {
            return [[], []];
        }

        return [EloquentConfig::fieldSet($headSrc), EloquentConfig::addedNames($headSrc, $baseSrc)];
    }

    /**
     * Advisory notes about the changed source itself, from every source checker — nothing to note
     * on a file without member-level changes. Feature-gate and Inertia-page notes are scoped to
     * the CHANGED members' line spans (a class-level coarse change scans the whole file): an
     * untouched sibling method's flag check or render must never read as part of the change.
     *
     * @param  list<MemberChange>  $members
     * @param  list<array{name: string, kind: string, resolvable: bool, start: int, end: int}>  $headMembers
     * @return list<string>
     */
    private static function sourceFindings(array $members, array $headMembers, string $headSrc, ?EagerLoadStringChecker $eagerLoadChecker, ?FeatureGateChecker $featureGateChecker, ?InertiaPageChecker $inertiaPageChecker): array
    {
        if ($members === []) {
            return [];
        }

        $changedRanges = self::changedMemberRanges($members, $headMembers);

        return [
            ...($eagerLoadChecker ?? new EagerLoadStringChecker())->findingsFor($headSrc),
            ...($featureGateChecker ?? new FeatureGateChecker())->findingsFor($headSrc, $changedRanges),
            ...($inertiaPageChecker ?? new InertiaPageChecker())->findingsFor($headSrc, $changedRanges),
        ];
    }

    /**
     * The head-side line spans of the changed members, or null (whole file) when a class-level
     * change means no member span can bound the edit.
     *
     * @param  list<MemberChange>  $members
     * @param  list<array{name: string, kind: string, resolvable: bool, start: int, end: int}>  $headMembers
     * @return list<array{int, int}>|null
     */
    private static function changedMemberRanges(array $members, array $headMembers): ?array
    {
        $ranges = [];

        foreach ($members as $member) {
            if ($member->kind === MemberChange::KIND_CLASS) {
                return null;
            }

            foreach ($headMembers as $headMember) {
                if ($headMember['name'] === $member->name && $headMember['kind'] === $member->kind) {
                    $ranges[] = [$headMember['start'], $headMember['end']];
                }
            }
        }

        return $ranges;
    }

    /**
     * A brand-new member is additive; so is an addition-only edit to a model's `$fillable`/`$casts`/
     * `casts()` — harmless to existing code, never a coarse modification.
     *
     * The exceptions change what untouched callers get ({@see AddedMember}). A new file is exempt:
     * it has no existing callers to change for, so `$baseSrc` gates them.
     *
     * @param  array{name: string, kind: string, resolvable: bool, start: int, end: int}  $member
     */
    private static function changeTypeFor(bool $existedBefore, string $headSrc, ?string $baseSrc, array $member, string $file): string
    {
        if (! $existedBefore) {
            return AddedMember::changeType($member['name'], $member['kind'], $member['start'], $headSrc, $baseSrc, Fqcn::fromPath($file));
        }

        $additionOnlyConfigEdit = $baseSrc !== null
            && EloquentConfig::isConfigMember($member['name'], $member['kind'])
            && EloquentConfig::isAdditionOnlyEdit($headSrc, $baseSrc, $member['name'], $member['kind']);

        return $additionOnlyConfigEdit ? MemberChange::CHANGE_ADDED : MemberChange::CHANGE_MODIFIED;
    }

    private static function coarseClassChange(): MemberChange
    {
        return new MemberChange('', MemberChange::KIND_CLASS, MemberChange::CHANGE_MODIFIED, resolvable: false);
    }

    /**
     * A class declaration / attribute / modifier line changed (e.g. adding `final`): a `+`/`-`
     * line inside a class span but outside every member, that isn't whitespace-only.
     *
     * @param  array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>}  $hunk
     * @param  array{parsed: bool, members: list<array{name: string, kind: string, resolvable: bool, start: int, end: int}>, classRanges: list<array{start: int, end: int}>}  $head
     * @param  array{parsed: bool, members: list<array{name: string, kind: string, resolvable: bool, start: int, end: int}>, classRanges: list<array{start: int, end: int}>}  $base
     * @param  Closure(string): bool  $differs  {@see NameResolvedChange::unitComparison()}
     */
    private static function hasClassLevelChange(array $hunk, array $head, array $base, Closure $differs): bool
    {
        $addedOuter = self::outerLines($hunk['added'], $head['classRanges'], $head['members']);
        $removedOuter = self::outerLines($hunk['removed'], $base['classRanges'], $base['members']);

        if ($addedOuter === [] && $removedOuter === []) {
            return false;
        }

        // Equal texts can still hold a changed space inside a string, as in an attribute.
        return self::normalize($addedOuter, sort: true) !== self::normalize($removedOuter, sort: true) || $differs(NameResolvedChange::HEADER);
    }

    /**
     * Lines inside a class span but outside every member (the class header / modifiers / `}`).
     *
     * @param  list<array{line: int, text: string}>  $lines
     * @param  list<array{start: int, end: int}>  $classRanges
     * @param  list<array{name: string, kind: string, resolvable: bool, start: int, end: int}>  $members
     * @return list<string>
     */
    private static function outerLines(array $lines, array $classRanges, array $members): array
    {
        $texts = [];

        foreach ($lines as $line) {
            $inClass = array_any($classRanges, static fn (array $range): bool => $line['line'] >= $range['start'] && $line['line'] <= $range['end']);
            if (! $inClass) {
                continue;
            }

            foreach ($members as $member) {
                if ($line['line'] >= $member['start'] && $line['line'] <= $member['end']) {
                    continue 2;
                }
            }

            // A comment or blank line between members carries no declaration signal, so it must never
            // coarse-seed the whole class.
            if (self::isNonStructuralLine($line['text'])) {
                continue;
            }

            $texts[] = $line['text'];
        }

        return $texts;
    }

    /**
     * A line that cannot carry a class-level change: a whitespace-only line, or a full-line comment —
     * `//`, `/*`, a block-comment continuation `*`, or a `#` line (never a `#[Attr]`). Whitespace-only
     * is judged by the same `\s` class {@see normalize()} strips, so the two never disagree.
     *
     * A blank line counts because git puts a separator above each added or removed member, outside
     * every member span. Two of them made the added and removed sides differ and reported an untouched
     * declaration as changed, while one compared equal — the member count decided the verdict.
     */
    private static function isNonStructuralLine(string $text): bool
    {
        return preg_match('~^\s*(?:$|//|/\*|\*|#(?!\[))~', $text) === 1;
    }

    /**
     * @param  list<array{line: int, text: string}>  $lines
     * @param  list<array{start: int, end: int, ...}>  $spans
     * @return list<string> the texts of the lines in any of the spans
     */
    private static function textsIn(array $lines, array $spans): array
    {
        return array_column(array_filter(
            $lines,
            static fn (array $line): bool => array_any($spans, static fn (array $span): bool => $line['line'] >= $span['start'] && $line['line'] <= $span['end']),
        ), 'text');
    }

    /**
     * Whitespace-stripped, order-preserving by default (a statement reorder in a body is a real
     * change). Pass `sort: true` for the class-header / import region, where a reorder is cosmetic.
     *
     * @param  list<string>  $texts
     */
    private static function normalize(array $texts, bool $sort = false): string
    {
        $normalized = array_map(static fn (string $text): string => (string) preg_replace('/\s+/', '', $text), $texts);

        if ($sort) {
            sort($normalized);
        }

        return implode("\n", $normalized);
    }

    /**
     * @param  list<array{name: string, kind: string, resolvable: bool, start: int, end: int}>  $members
     * @return array<string, list<array{start: int, end: int}>>
     */
    private static function spansByKey(array $members): array
    {
        $spans = [];

        foreach ($members as $member) {
            $spans[self::memberKey($member)][] = ['start' => $member['start'], 'end' => $member['end']];
        }

        return $spans;
    }

    /** @param  array{name: string, kind: string, resolvable: bool, start: int, end: int}  $member */
    private static function memberKey(array $member): string
    {
        return $member['kind'] . '|' . $member['name'];
    }

    private static function baseSource(string $mergeBase, string $file, string $prefix): ?string
    {
        if ($mergeBase === '') {
            return null;
        }

        // The diff paths are base_path()-relative (via `--relative`); `git show {ref}:PATH` resolves
        // PATH against the repo root, so re-root it through {@see GitProjectPaths} (no-op at the root).
        $show = Process::path(base_path())->run(['git', 'show', '--end-of-options', "{$mergeBase}:" . GitProjectPaths::objectPath($prefix, $file)]);

        return $show->successful() ? $show->output() : null;
    }

    /** Null means the head source could not be read — the caller decides what that implies per hunk shape. */
    private static function headSource(string $head, string $file, string $prefix): ?string
    {
        if ($head === 'HEAD') {
            if (! is_file(base_path($file))) {
                return null;
            }

            $contents = file_get_contents(base_path($file));

            // A failed read (permissions, race with a checkout) must not read as an empty file —
            // empty classifies as cosmetic, the forbidden falsely-empty "no impact".
            return $contents === false ? null : $contents;
        }

        // See baseSource(): re-root the base_path()-relative path for `git show`.
        $show = Process::path(base_path())->run(['git', 'show', '--end-of-options', "{$head}:" . GitProjectPaths::objectPath($prefix, $file)]);

        return $show->successful() ? $show->output() : null;
    }
}
