<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Closure;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Changes\ClassSources;
use SanderMuller\Richter\Changes\ServiceProviderChange;
use SanderMuller\Richter\Changes\ToolingAttributes;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Support\Fqcn;
use SanderMuller\Richter\Support\RichterConfig;
use SanderMuller\Richter\Tracers\FactoryModels;

/**
 * What a changed file that no analysis lane reads means for a test selection.
 *
 * The diff loop sorts such a file into `outOfScope` and nothing looks at it again. That is right
 * for a stylesheet and wrong for `config/services.php`, a model factory or the base test case: each
 * can change a test's result, and a selection that ignores them is determined and too small. That
 * is the one direction `richter:affected-tests` must never fail in.
 *
 * Each file gets one of four outcomes. A changed test or spec is selected elsewhere, as before. An
 * INERT file cannot change a PHP test's result: it matches a glob, or it sits outside the
 * application and no code names it. A MAPPED file names what it reaches: a support class or a file
 * of helper functions under `tests/` its users ({@see TestSupportUsers}), a model factory the tests
 * of its model, a config file, a seeder and a file outside the application the tests and the files
 * that name them ({@see NamedFileImpact}). Every other file is a VETO: the run is not determinable.
 *
 * `selected` holds the tests to add. `readers` holds application files to analyse as if they had
 * changed: a class that reads a changed config key runs differently, and what that reaches is the
 * ordinary question the analysis already answers. `withheld` holds, for `--explain` only, the
 * tests a file reached by name would select, and the files that made it withdraw the selection
 * instead: a reader the graph cannot place, a service provider, or a support file whose users are
 * not known or that no test is seen to use. `withheldReaders` holds, for `--explain` too, the
 * application files such a file names that the analysis would have read as changed: what they reach
 * is withheld as well.
 * `droppedIncludes` holds, for the reason, each vetoed file that lost an include, with what it lost.
 *
 * {@see ToolingAttributes::addTo()} also writes to `selected` for an application file that a lane
 * did read: a changed attribute that only a tool reads. `untestedAttributes` holds, for a reason of
 * its own, each such file with the entries whose globs select no test.
 *
 * @phpstan-type UnreadReason array{file: string, via: 'support'|'factory'|'config'|'seeder'|'path'|'class'|'attribute'}
 * @phpstan-type UnreadBlocker array{file: string, cause: 'reader'|'provider'|'support'|'key'}
 * @phpstan-type UnreadWithheld array{file: string, via: 'factory'|'config'|'seeder'|'path', blockers: list<UnreadBlocker>, reader?: string}
 * @phpstan-type UnreadImpact array{selected: array<string, list<UnreadReason>>, vetoed: list<string>, readers: array<string, list<UnreadReason>>, withheld?: array<string, list<UnreadWithheld>>, withheldReaders?: array<string, list<UnreadWithheld>>, droppedIncludes?: array<string, list<string>>, untestedAttributes?: array<string, list<string>>}
 *
 * @internal
 */
final class UnreadFileImpact
{
    /**
     * Files that by convention do not change the result of a PHP test: prose, CI definitions,
     * static-analysis and style configuration, editor and agent settings, and the frontend's
     * packages, build configuration and sources. `phpunit.xml`, every `.env` file and `composer.*`
     * are deliberately absent: each one can.
     *
     * A glob with a `/` crosses directories. A glob without one matches a file in the project root
     * only ({@see matches()}), which `tests.unrunnable_paths` does not do.
     */
    public const array DEFAULT_INERT = [
        '*.md', 'docs/*', '.github/*', '.gitlab/*', 'LICENSE*', 'CHANGELOG*',
        'phpstan*.neon*', 'pint.json', 'rector*.php', '.editorconfig', '.gitignore', '.gitattributes',
        '.claude/*', '.cursor/*', '.ai/*', '.vscode/*', '.idea/*', '.mcp.json',
        'package.json', 'package-lock.json', 'yarn.lock', 'pnpm-lock.yaml',
        'vite.config.*', 'vitest.config.*', 'tailwind*.js', 'tailwind*.ts', 'tsconfig*.json',
        'resources/css/*', 'resources/js/*', 'resources/sass/*',
    ];

    private const string FACTORIES = 'database/factories/';

    /** Files named in the reason before the rest collapses into a count, as the dispatch sites are. */
    private const int NAMED_FILES = 15;

    /**
     * The unread files that still need an answer: every path that is neither a test nor a spec (the
     * caller selects those itself) nor inert.
     *
     * @param  list<string>  $outOfScope
     * @param  list<string>  $inertGlobs
     * @return list<string>
     */
    public static function candidates(array $outOfScope, array $inertGlobs): array
    {
        return array_values(array_filter($outOfScope, static function (string $file) use ($inertGlobs): bool {
            if (FrontendTestIndex::isSpecFile($file)) {
                return false;
            }

            if (str_starts_with($file, 'tests/') && TestReferenceIndex::runnableOnly([$file]) !== []) {
                return false;
            }

            return ! array_any($inertGlobs, static fn (string $glob): bool => self::matches($glob, $file));
        }));
    }

    /**
     * A glob with a `/` is a path, and its `*` crosses directories: `docs/*` covers the tree. A
     * glob without one names a file in the project ROOT only. `*.md` is the README and the
     * changelog, not `resources/skills/orders/SKILL.md`, which an application can load.
     */
    private static function matches(string $glob, string $file): bool
    {
        return (str_contains($glob, '/') || ! str_contains($file, '/')) && fnmatch($glob, $file);
    }

    /**
     * @param  list<string>  $files  {@see candidates()}
     * @param  Closure(): TestReferenceIndex  $tests  resolved only when a file can be mapped
     * @param  Closure(): CodeGraph  $graph  resolved only for a changed factory or a file with readers
     * @param  Closure(string): ?string  $sourceOf  a file's source on disk, or null when it is gone
     * @param  string  $projectRoot  where {@see NamedFileImpact} reads who names a file
     * @param  list<string>  $changedTests  the runnable tests the diff changed, which other tests may extend
     * @param  list<string>  $includeChanged  the changed files whose includes changed
     * @param  array<string, list<string>>  $includeRemoved  the changed files whose diff removes an
     *   include, with the include expressions removed: their users are not known
     * @param  list<string>  $includeAdded  the new files whose includes changed
     * @param  array<string, list<string>|null>  $configKeys  a changed config file => its changed keys
     *   ({@see NamedFileImpact::of()})
     * @return UnreadImpact
     */
    public static function assess(array $files, Closure $tests, Closure $graph, Closure $sourceOf, string $projectRoot, array $changedTests = [], array $includeChanged = [], array $includeRemoved = [], array $includeAdded = [], array $configKeys = []): array
    {
        $impact = self::none();
        $named = [];
        $impactOf = new NamedFileImpact($projectRoot);
        /** @var array<string, string> $seederOf a seeder that builds through a changed factory => that factory's file */
        $seederOf = [];

        // A changed test that other tests extend or use: an abstract `BaseApiTest` runs nothing
        // itself, and what it changed runs in every test under it.
        foreach ($changedTests as $file) {
            $users = self::usersAfterIncludeChange($file, $tests(), $includeChanged, $includeRemoved, $includeAdded);
            self::record($impact, $file, 'support', $users);
        }

        foreach ($files as $file) {
            $php = str_ends_with($file, '.php');

            if ($php && str_starts_with($file, 'tests/')) {
                self::record($impact, $file, 'support', self::usersOfSupportFile($file, $tests(), $includeChanged, $includeRemoved, $includeAdded));

                continue;
            }

            if (! $php || ! str_starts_with($file, self::FACTORIES)) {
                $named[] = $file;

                continue;
            }

            $factory = self::testsOfFactory($sourceOf($file), $tests(), $graph);
            self::record($impact, $file, 'factory', $factory['tests'] ?? null);

            // A seeder that builds through the factory runs it too, for every test that runs the seeder.
            foreach ($factory === null ? [] : $impactOf->seedersBuilding($factory['classes']) as $seeder) {
                $seederOf[$seeder] ??= $file;
            }
        }

        $named = array_values(array_unique([...$named, ...array_keys($seederOf)]));

        if ($named === []) {
            return self::sorted($impact, $includeRemoved);
        }

        $answers = $impactOf->of(
            $named,
            static fn (array $support): ?array => $tests()->runnableUsersOf($support),
            static fn (string $file): bool => $tests()->isUnstartedScript($file),
            $configKeys,
        );

        $classSource = ClassSources::reader($sourceOf, $sourceOf);
        $readsInProvider = static fn (string $reader): bool => str_starts_with($reader, 'app/') && str_ends_with($reader, '.php')
            && ServiceProviderChange::declaresProvider($sourceOf($reader) ?? '', false, $classSource);

        foreach ($answers as $file => $answer) {
            // What a seeder reaches because it builds through a changed factory is the factory's reach.
            $viaFactory = isset($seederOf[$file]) && ! in_array($file, $files, strict: true);
            // Only a config key is matched closely enough to withdraw the selection for a provider:
            // a path matches on its directory name, and a seeder on its class name in any text.
            $isProvider = self::kindOf($file) === 'config' && $file !== RichterConfig::FILE ? $readsInProvider : static fn (string $reader): bool => false;
            self::recordNamed($impact, $viaFactory ? $seederOf[$file] : $file, $viaFactory ? 'factory' : self::kindOf($file), $answer, $graph, $isProvider);
        }

        return self::sorted($impact, $includeRemoved);
    }

    /**
     * The vetoes sorted, and the lost includes of each vetoed file that lost one.
     *
     * @param  UnreadImpact  $impact
     * @param  array<string, list<string>>  $includeRemoved
     * @return UnreadImpact
     */
    private static function sorted(array $impact, array $includeRemoved): array
    {
        $impact['vetoed'] = array_values(array_unique($impact['vetoed']));

        // Diff order for the files handled above, then the named ones: sorted, so a reason reads
        // the same whichever way the files arrived.
        sort($impact['vetoed']);
        $dropped = array_intersect_key($includeRemoved, array_flip($impact['vetoed']));

        if ($dropped !== []) {
            ksort($dropped);
            $impact['droppedIncludes'] = $dropped;
        }

        return $impact;
    }

    /** @return 'config'|'seeder'|'path' how a file reached by name is named */
    private static function kindOf(string $file): string
    {
        return match (true) {
            str_starts_with($file, 'config/') => 'config',
            str_starts_with($file, 'database/seeders/') => 'seeder',
            default => 'path',
        };
    }

    /**
     * Record one answer of {@see NamedFileImpact}: its tests and its readers, or a veto when there is
     * no answer, when it names a reader the graph cannot place or a service provider, both outside a
     * comment, or a support file that blocks the mapping. A veto keeps the answer's tests as withheld,
     * with the files that blocked them, and its readers the graph can place as withheld readers.
     *
     * @param  UnreadImpact  $impact
     * @param  'factory'|'config'|'seeder'|'path'  $via
     * @param  array{tests: list<string>, readers: list<string>, inComments: list<string>, unmapped: list<string>, unnamed?: list<string>}|null  $answer
     * @param  Closure(): CodeGraph  $graph
     * @param  Closure(string): bool  $isProvider  whether a reader is a service provider that withdraws the selection
     */
    private static function recordNamed(array &$impact, string $file, string $via, ?array $answer, Closure $graph, Closure $isProvider): void
    {
        if ($answer === null) {
            self::record($impact, $file, $via, null);

            return;
        }

        [$readers, $blockers] = self::sortReaders($answer['readers'], $answer['inComments'], $graph, $isProvider);

        foreach ($answer['unmapped'] as $support) {
            $blockers[] = ['file' => $support, 'cause' => 'support'];
        }

        // A changed config key nothing names: `file` holds the dotted key.
        foreach ($answer['unnamed'] ?? [] as $key) {
            $blockers[] = ['file' => $key, 'cause' => 'key'];
        }

        // Named only in comments of files the graph cannot place, the file keeps the veto such a
        // file gave it: a fixture or a config key nothing names is read in a way the scan misses.
        if ($answer['tests'] === [] && $readers === [] && $answer['readers'] !== []) {
            self::record($impact, $file, $via, null);

            return;
        }

        self::record($impact, $file, $via, $blockers === [] ? $answer['tests'] : null);

        foreach ($blockers === [] ? $readers : [] as $reader) {
            $impact['readers'][$reader][] = ['file' => $file, 'via' => $via];
        }

        foreach ($blockers === [] ? [] : $answer['tests'] as $test) {
            $impact['withheld'][$test][] = ['file' => $file, 'via' => $via, 'blockers' => $blockers];
        }

        foreach ($blockers === [] ? [] : $readers as $reader) {
            $impact['withheldReaders'][$reader][] = ['file' => $file, 'via' => $via, 'blockers' => $blockers, 'reader' => $reader];
        }
    }

    /**
     * The readers to analyse as changed, and the ones that withdraw the selection: a reader the graph
     * cannot place, and a service provider that names a changed config key, because each test that
     * boots the app runs it, as {@see UntracedFiles} says of a changed one. A provider is in both
     * lists. A reader that names the file only in a comment withdraws nothing.
     *
     * @param  list<string>  $readers
     * @param  list<string>  $inComments
     * @param  Closure(): CodeGraph  $graph
     * @param  Closure(string): bool  $isProvider
     * @return array{list<string>, list<UnreadBlocker>}
     */
    private static function sortReaders(array $readers, array $inComments, Closure $graph, Closure $isProvider): array
    {
        $analysable = [];
        $blockers = [];

        foreach ($readers as $reader) {
            $inComment = in_array($reader, $inComments, true);

            if (! $inComment && $isProvider($reader)) {
                $blockers[] = ['file' => $reader, 'cause' => 'provider'];
                // For `--explain`: the tests that name the provider are withheld through it.
                $analysable[] = $reader;
            } elseif (self::canBeAnalysed($reader, $graph)) {
                $analysable[] = $reader;
            } elseif (! $inComment) {
                $blockers[] = ['file' => $reader, 'cause' => 'reader'];
            }
        }

        return [$analysable, $blockers];
    }

    /**
     * Whether a reader can be analysed as changed.
     *
     * A PHP file under `app/` always can. Every node of an application class that is in an edge
     * carries its file, so a file the graph holds no node for is one nothing in the graph calls: it
     * reaches no entry point there, and the tests that import its class are still selected by name.
     * Code the framework runs with no edge to it is the gap this leaves; the caller handles a
     * service provider that names a config key first. A route file or a view needs its nodes, and any
     * other file (another config file) has none.
     *
     * @param  Closure(): CodeGraph  $graph
     */
    private static function canBeAnalysed(string $reader, Closure $graph): bool
    {
        return (str_starts_with($reader, 'app/') && str_ends_with($reader, '.php')) || $graph()->nodesAndEdgelessEntryPointsIn($reader) !== [];
    }

    /**
     * @param  UnreadImpact  $impact
     * @param  'support'|'factory'|'config'|'seeder'|'path'  $via
     * @param  list<string>|null  $tests  the tests the file reaches, or null when it withdraws the selection
     */
    private static function record(array &$impact, string $file, string $via, ?array $tests): void
    {
        if ($tests === null) {
            $impact['vetoed'][] = $file;

            return;
        }

        foreach ($tests as $test) {
            $impact['selected'][$test][] = ['file' => $file, 'via' => $via];
        }
    }

    /** @return UnreadImpact */
    public static function none(): array
    {
        return ['selected' => [], 'vetoed' => [], 'readers' => []];
    }

    /**
     * The reasons the vetoed files give, naming them: one for the files that lost an include, with
     * what each one lost, and one for the rest. None when nothing is vetoed.
     *
     * @param  UnreadImpact  $unread
     * @return list<string>
     */
    public static function reasons(array $unread): array
    {
        $dropped = $unread['droppedIncludes'] ?? [];
        $unreadFiles = array_values(array_diff($unread['vetoed'], array_keys($dropped)));
        $named = array_map(
            static fn (string $file, array $lost): string => $file . ' (' . ($lost === [] ? 'a revision does not parse' : 'drops `' . implode('`, `', $lost) . '`') . ')',
            array_keys($dropped),
            array_values($dropped),
        );
        $untested = $unread['untestedAttributes'] ?? [];
        $untestedNamed = array_map(static fn (string $file, array $entries): string => $file . ' (`' . implode('`, `', $entries) . '`)', array_keys($untested), array_values($untested));

        return [
            ...self::reason('changed file(s) under tests/ lost an include, so a test that used what it loaded is found only in the base revision: ', $named),
            ...self::reason('changed file(s) no analysis reads can change test results: ', $unreadFiles),
            ...self::reason('changed file(s) change an attribute in tests.tooling_attributes whose globs match no runnable test: ', $untestedNamed),
        ];
    }

    /**
     * One reason that names the files, or none when there are none.
     *
     * @param  list<string>  $files
     * @return list<string>
     */
    private static function reason(string $prefix, array $files): array
    {
        if ($files === []) {
            return [];
        }

        $shown = array_slice($files, 0, self::NAMED_FILES);
        $rest = count($files) - count($shown);

        return [$prefix . implode(', ', $shown) . ($rest > 0 ? ", … and {$rest} more" : '')];
    }

    /**
     * Why each mapped test is in the selection, and why each withheld one is not, for `--explain`.
     *
     * @param  UnreadImpact  $unread
     */
    public static function recordIn(SelectionProvenance $provenance, array $unread): void
    {
        foreach ($unread['selected'] as $test => $reasons) {
            foreach ($reasons as $reason) {
                $provenance->reachedFromUnreadFile($test, $reason['file'], $reason['via']);
            }
        }

        foreach ($unread['withheld'] ?? [] as $test => $withheld) {
            foreach ($withheld as $entry) {
                $provenance->withheldByUnreadFile($test, $entry);
            }
        }
    }

    /**
     * The diff's changes with the readers added, as changes the analysis can seed from: every node
     * the reader's file defines. Coarser than the member that holds the read, and precise enough to
     * be a real seed, so it draws no low-confidence verdict.
     *
     * @param  UnreadImpact  $unread
     * @param  list<ChangedFileSymbols>  $changed
     * @return list<ChangedFileSymbols> the changes to analyse for the selection
     */
    public static function readersAsChanges(array $unread, array $changed, CodeGraph $graph): array
    {
        $byFile = [];

        foreach ($changed as $index => $file) {
            $byFile[$file->file] = $index;
        }

        foreach (array_keys($unread['readers']) as $file) {
            $seeds = $graph->nodesAndEdgelessEntryPointsIn($file);

            // A reader with no node reaches nothing. Its importing tests are selected by its class.
            if ($seeds === []) {
                continue;
            }

            $existing = isset($byFile[$file]) ? $changed[$byFile[$file]] : null;

            // The diff changed the reader too, in some member. The read can sit in another one, so
            // the whole file is seeded on top of what the diff seeds.
            $reader = $existing instanceof ChangedFileSymbols
                ? $existing->alsoSeeding($seeds)
                : new ChangedFileSymbols($file, Fqcn::fromPath($file), [], cosmeticOnly: false, directSeeds: $seeds);

            $changed[$byFile[$file] ?? count($changed)] = $reader;
            $byFile[$file] ??= count($changed) - 1;
        }

        return array_values($changed);
    }

    /**
     * The tests that use a changed support file, or null when that cannot be said.
     *
     * Two answers from {@see TestSupportUsers} are not a mapping. A null is its own "cannot map".
     * And an empty list is unknown, not unused. A class with no user can be used by a convention no
     * scan reads: a request factory that a library finds by the form request's name. A script the
     * project lists by its path and that no file starts is the exception: it runs in no test.
     *
     * @param  list<string>  $includeChanged
     * @param  array<string, list<string>>  $includeRemoved
     * @param  list<string>  $includeAdded
     * @return list<string>|null
     */
    private static function usersOfSupportFile(string $file, TestReferenceIndex $tests, array $includeChanged, array $includeRemoved, array $includeAdded): ?array
    {
        $users = self::usersAfterIncludeChange($file, $tests, $includeChanged, $includeRemoved, $includeAdded);

        return $users === null || ($users === [] && ! $tests->isUnstartedScript($file)) ? null : $users;
    }

    /**
     * The runnable users of a changed file under `tests/`, or null when they cannot be listed. Null
     * too when its diff removes an include: what that include loaded is in the base revision only.
     *
     * @param  list<string>  $includeChanged
     * @param  array<string, list<string>>  $includeRemoved
     * @param  list<string>  $includeAdded
     * @return list<string>|null
     */
    private static function usersAfterIncludeChange(string $file, TestReferenceIndex $tests, array $includeChanged, array $includeRemoved, array $includeAdded): ?array
    {
        return array_key_exists($file, $includeRemoved) ? null : $tests->runnableUsersOf([$file], in_array($file, $includeChanged, true), $includeAdded);
    }

    /**
     * The tests a changed model factory reaches, or null when the factory cannot be tied to a model.
     *
     * Three sets. Tests that import the model. Tests that import the factory class, which many do
     * without importing the model. And the same two sets for every model whose factory builds this
     * one, which the graph's `factory` edges name.
     *
     * A caller of the factory node that is no factory is application code that builds models through
     * it. The selection for that code needs the whole analysis, so it is a null here.
     *
     * @param  Closure(): CodeGraph  $graph
     * @return array{tests: list<string>, classes: list<string>}|null the tests, and every model and
     *   factory class the change can run through
     */
    private static function testsOfFactory(?string $source, TestReferenceIndex $tests, Closure $graph): ?array
    {
        $pair = $source === null ? null : FactoryModels::builtBy($source);

        if ($pair === null) {
            return null;
        }

        $models = [$pair['model'] => [$pair['factory']]];
        $node = "{$pair['model']}::factory";
        $graph = $graph();

        if ($graph->hasNode($node)) {
            foreach ($graph->callersOf([$node]) as $hop) {
                [$class, $member] = [...explode('::', $hop['node'], 2), ''];

                if ($member !== 'factory') {
                    return null;
                }

                $models[$class] ??= FactoryModels::factoryNamesOf($class);
            }
        }

        $found = [];
        $classes = [];

        foreach ($models as $model => $factories) {
            array_push($found, ...$tests->testsImporting($model));
            array_push($classes, $model, ...$factories);

            foreach ($factories as $factory) {
                array_push($found, ...$tests->testsImportingFactory($factory));
            }
        }

        $found = array_values(array_unique($found));
        $runnable = TestReferenceIndex::runnableOnly($found);
        // A support trait that builds the model stands for the tests that use the trait: they need
        // not import the model themselves.
        $support = array_values(array_diff($found, $runnable));
        $users = $tests->runnableUsersOf($support);

        if ($users === null) {
            return null;
        }

        return ['tests' => array_values(array_unique([...$runnable, ...$users])), 'classes' => $classes];
    }
}
