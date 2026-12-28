<?php declare(strict_types=1);

namespace SanderMuller\Richter\Console;

use Illuminate\Console\Command;
use SanderMuller\Richter\Analysis\AffectedTests;
use SanderMuller\Richter\Analysis\JsonPresenter;
use SanderMuller\Richter\Analysis\SelectionProvenance;
use SanderMuller\Richter\Console\Concerns\WarnsAboutRootNamespace;
use SanderMuller\Richter\Console\Concerns\WritesDocuments;
use SanderMuller\Richter\Graph\GraphCache;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Prints the test files exercising the surface the current diff can reach, so a consumer can run
 * `php artisan test $(php artisan richter:affected-tests --plain)` instead of the full suite.
 *
 * Exit codes are the contract: 0 = the selection is determinable (possibly empty), 2 = it is not —
 * run the full suite. In `--plain` mode an undeterminable run prints nothing on stdout, which makes
 * the command-substitution form fail safe by construction: empty arguments mean the runner executes
 * everything. On the CLI the reasons go to stderr. Selection is reference-based recall, not proof of coverage — reached entry points
 * nothing references contribute nothing, and the report says how many those are.
 */
final class AffectedTestsCommand extends Command
{
    use WarnsAboutRootNamespace;
    use WritesDocuments;

    /** The selection could not be determined — the caller must run the full suite. */
    public const int UNDETERMINED = 2;

    /** How many members one line of `--explain` names. The JSON answer names them all. */
    private const int MEMBER_CAP = 15;

    /** @var string */
    protected $signature = 'richter:affected-tests
        {--base= : Git ref to diff the current branch against (defaults to the richter.default_base config value)}
        {--head= : Select against the COMMITTED tree of this ref instead of the working tree}
        {--json : Emit the selection as JSON on stdout}
        {--plain : Print one test path per line and nothing else — for command substitution}
        {--explain= : Explain why one test file is, or is not, in the selection}
        {--diff-path=* : Build the selection only from the changed files under this path (repeatable)}
        {--no-cache : Build the code graph fresh, bypassing the graph cache}';

    /** @var string */
    protected $description = 'List the test files exercising the surface the current branch diff can reach';

    public function handle(GraphCache $graphs): int
    {
        $json = (bool) $this->option('json');
        $plain = (bool) $this->option('plain');
        $explainOption = $this->option('explain');
        $explain = is_string($explainOption) && $explainOption !== '' ? $explainOption : null;

        if ($json && $plain) {
            // With --json present the usage error honours the JSON contract: stdout stays one parseable document.
            $this->writeDocument(JsonPresenter::encode(['error' => 'The --json and --plain options are mutually exclusive.']));

            return self::FAILURE;
        }

        if ($explain !== null && $plain) {
            // Same reason --json and --plain cannot pair: `--plain` feeds
            // `php artisan test $(…)`, so an explanation line there arrives as a file argument.
            $this->writeDocument(JsonPresenter::encode(['error' => 'The --explain and --plain options are mutually exclusive.']));

            return self::FAILURE;
        }

        $this->warnAboutRootNamespace();
        try {
            $base = $this->option('base');
            $head = $this->option('head');
            // A bare `--diff-path` arrives as null. It becomes '', which the filter rejects.
            $diffPaths = array_values(array_map(static fn (mixed $path): string => is_string($path) ? $path : '', (array) $this->option('diff-path')));
            $selection = AffectedTests::selectForCurrentDiff(
                $graphs,
                is_string($base) ? $base : null,
                (bool) $this->option('no-cache'),
                is_string($head) ? $head : null,
                provenance: $provenance,
                explainWithheld: $explain !== null,
                diffPaths: $diffPaths,
            );

            $this->warnAboutUntrackedFiles($selection['untrackedFiles']);

            if ($explain !== null) {
                // The same run, read a second way. The exit code stays the selection's — this is a
                // diagnostic over the verdict, never a replacement for it.
                return $this->explain($json, $provenance->explain($explain, $selection['determinable']), $selection, diffPathsGiven: $diffPaths !== []);
            }

            return $this->emit($json, $plain, $selection);
        } catch (Throwable $throwable) {
            // Backstop: an unexpected failure is not "no affected tests" — in JSON stdout stays a
            // single parseable document, in plain stdout stays empty (= run everything).
            if ($json) {
                $this->writeDocument(JsonPresenter::encode(['error' => $throwable->getMessage()]));

                return self::FAILURE;
            }

            if ($plain) {
                return self::FAILURE;
            }

            throw $throwable;
        }
    }

    /**
     * `git diff` never shows an untracked (never `git add`-ed) file, HEAD-mode or otherwise — the one
     * gap the diff-form fix can't close. Stderr only, so `--json`/`--plain` stdout stays a single
     * parseable document or contract-clean output (a bare `--plain` selection, or nothing at all).
     * {@see AffectedTests::selectForCurrentDiff()} additionally forces the selection itself
     * undetermined — this one-line note is not enough on its own, since a silently narrowed
     * selection is exactly the under-selection this tool exists to prevent.
     *
     * @param  list<string>  $untracked
     */
    private function warnAboutUntrackedFiles(array $untracked): void
    {
        if ($untracked === []) {
            return;
        }

        $this->getOutput()->getErrorStyle()->writeln(sprintf(
            'Note: %d untracked file(s) are invisible to `git diff` and were not analysed: %s',
            count($untracked),
            implode(', ', $untracked),
        ));
    }

    /**
     * Frontend specs never print here: this output feeds the PHP test runner.
     *
     * @param  array{determinable: bool, reasons: list<string>, tests: list<string>, ...}  $selection
     */
    private function emitPlain(array $selection): void
    {
        if (! $selection['determinable']) {
            $this->writeReasonsToStderr($selection['reasons']);

            return;
        }

        foreach ($selection['tests'] as $test) {
            $this->writeDocument($test);
        }
    }

    /**
     * One `! <reason>` line each, beneath the console writer so a host package cannot reformat
     * them, and raw so a reason that holds a tag prints as it is. An output with no separate
     * stderr, such as the buffer of `Artisan::call()`, gets none: there a reason would reach the
     * test runner as a file argument.
     *
     * @param  list<string>  $reasons
     */
    private function writeReasonsToStderr(array $reasons): void
    {
        $output = $this->getOutput()->getOutput();

        if (! $output instanceof ConsoleOutputInterface) {
            return;
        }

        foreach ($reasons as $reason) {
            // One line each, so a wrapper that reads `! ` lines gets the whole reason.
            $output->getErrorOutput()->writeln('! ' . preg_replace('/\s*\R\s*/', ' ', $reason), OutputInterface::OUTPUT_RAW);
        }
    }

    /** @param  array{base: string, determinable: bool, reasons: list<string>, tests: list<string>, testsTotal: int, testsShare: float, testsExcluded: int, frontendTests: list<string>, unreferencedEntryPoints: int, unresolvedDispatchSites: list<array{file: string, line: int, dispatcher: string}>, unreadFiles: list<string>, untrackedFiles: list<string>}  $selection */
    private function emit(bool $json, bool $plain, array $selection): int
    {
        $exit = $selection['determinable'] ? self::SUCCESS : self::UNDETERMINED;

        // `untrackedFiles` feeds the stderr note only — every stdout document keeps the
        // declared shape.
        unset($selection['untrackedFiles']);

        if ($json) {
            $this->writeDocument(JsonPresenter::encode($selection));

            return $exit;
        }

        if ($plain) {
            $this->emitPlain($selection);

            return $exit;
        }

        if (! $selection['determinable']) {
            $this->warn('Affected tests could not be determined — run the full suite.');

            foreach ($selection['reasons'] as $reason) {
                $this->line("  ! {$reason}");
            }

            // What the run did name, printed as a floor rather than a selection. It is never enough
            // on its own — that is what the verdict above says — but "nothing" reads as "the tool
            // found no connection", which is a different and wrong statement. Stdout stays empty in
            // `--plain`, so the full-suite fallback a CI script depends on is unchanged.
            if ($selection['tests'] !== []) {
                $this->line('');
                $this->line('Tests this run could still name (a floor, not the selection):');

                foreach ($selection['tests'] as $test) {
                    $this->line("  - {$test}");
                }
            }

            return $exit;
        }

        $this->line('Affected tests: ' . count($selection['tests']));

        // Prose branch only, deliberately. `--plain` is a command-substitution contract — one test
        // path per line and nothing else — so a summary line printed there would reach
        // `php artisan test` as a file argument and fail the run.
        $this->line($this->sizeLine($selection));

        foreach ($selection['tests'] as $test) {
            $this->line("  - {$test}");
        }

        if ($selection['frontendTests'] !== []) {
            $this->line('Frontend specs referencing the touched routes (run with your JS runner): ' . count($selection['frontendTests']));

            foreach ($selection['frontendTests'] as $test) {
                $this->line("  - {$test}");
            }
        }

        if ($selection['unreferencedEntryPoints'] > 0) {
            $this->line("Note: {$selection['unreferencedEntryPoints']} reached entry point(s) have no referencing test — the selection cannot cover them.");
        }

        return $exit;
    }

    /**
     * The `--explain` answer for one queried path, from the run that just produced the selection.
     *
     * The exit code is the SELECTION's, untouched: a caller who wraps this in a script still gets
     * "run the full suite" from an undeterminable run, and asking why one file was picked must never
     * change what the command says about the whole diff.
     *
     * @param  array{test: string, selected: bool, determinable: bool, reasons?: list<array{axis: string, node?: string, class?: string, origin?: string, file?: string, via?: string}>, notSelected?: string, excludedBy?: string, withheld?: list<array{file: string, via: string, blockers: list<array{file: string, cause: string, provider?: string}>, reader?: string}>, unusedImports?: list<array{class: string, origin: string, members: list<string>}>, entryPointsConsidered: int, classesConsidered: int, methodsConsidered: int}  $explanation
     * @param  array{determinable: bool, reasons: list<string>, ...}  $selection
     */
    private function explain(bool $json, array $explanation, array $selection, bool $diffPathsGiven): int
    {
        $exit = $selection['determinable'] ? self::SUCCESS : self::UNDETERMINED;

        if ($json) {
            $this->writeDocument(JsonPresenter::encode($explanation));

            return $exit;
        }

        $this->line($explanation['selected']
            ? "{$explanation['test']} IS in the selection."
            : "{$explanation['test']} is NOT in the selection.");

        // Read the glob rather than inferring it from the verdict: the two travel together, and a
        // line naming an empty glob would be worse than no line.
        $excludedBy = $explanation['excludedBy'] ?? null;

        if ($excludedBy !== null) {
            $this->line("  - a configured tests.unrunnable_paths glob excludes it: {$excludedBy}");
        }

        foreach ($explanation['reasons'] ?? [] as $reason) {
            $this->line('  - ' . $this->reasonLine($reason));
        }

        if (($explanation['notSelected'] ?? null) === 'not-a-test-file') {
            $this->line('  - only conventionally-named *Test.php files under tests/, and frontend spec files, can be selected.');
        }

        foreach ($explanation['withheld'] ?? [] as $withheld) {
            $through = isset($withheld['reader']) ? " through {$withheld['reader']}," : ',';
            $this->line("  - the changed file {$withheld['file']} would select it{$through} but withdraws the selection:");

            foreach ($withheld['blockers'] as $blocker) {
                $this->line($this->blockerLine($blocker));
            }
        }

        foreach ($explanation['unusedImports'] ?? [] as $import) {
            [$kind, $members] = match ($import['origin']) {
                'changed' => ['a changed class', 'changed or reaches the change'],
                'child' => ['it extends a class the change involves', 'changed or reaches the change'],
                'builder' => ['it queries through a builder or collection the change involves', 'changed or reaches the change'],
                'pivot' => ['a test can write a pivot class the change involves through it', 'writes the pivot'],
                default => ['a caller of the change', 'reaches the change'],
            };
            $this->line("  - it imports or builds {$import['class']} ({$kind}), but uses no member that {$members}: " . implode(', ', array_slice($import['members'], 0, self::MEMBER_CAP)) . (count($import['members']) > self::MEMBER_CAP ? ', …' : ''));
        }

        if (($explanation['notSelected'] ?? null) === 'no-axis-matched') {
            $this->line(sprintf(
                '  - no axis matched it: %s did not change it, it references none of the %d reached entry point(s), it imports none of the %d class(es) the change involves, and it calls none of the %d changed method(s) by name.',
                $diffPathsGiven ? 'the diff under --diff-path' : 'the diff',
                $explanation['entryPointsConsidered'],
                $explanation['classesConsidered'],
                $explanation['methodsConsidered'],
            ));
        }

        if (! $explanation['determinable']) {
            $this->line('');
            $this->warn('The selection is not determinable — it is a floor, not the answer. Run the full suite.');

            foreach ($selection['reasons'] as $reason) {
                $this->line("  - {$reason}");
            }
        }

        return $exit;
    }

    /** @param  array{file: string, cause: string, provider?: string}  $blocker */
    private function blockerLine(array $blocker): string
    {
        $provider = $blocker['provider'] ?? $blocker['file'];

        return '    ' . match ($blocker['cause']) {
            'reader' => "{$blocker['file']} names it, and the analysis cannot place that file",
            'provider' => "{$blocker['file']} names it, and each test that boots the app runs " . ($provider === $blocker['file'] ? 'that service provider' : "it through {$provider}"),
            'key' => "nothing names the changed key {$blocker['file']}, so its readers cannot be listed",
            default => "{$blocker['file']} names it, and the tests that use that file cannot be listed",
        };
    }

    /** @param  array{axis: string, node?: string, class?: string, origin?: string, file?: string, via?: string}  $reason */
    private function reasonLine(array $reason): string
    {
        if ($reason['axis'] === SelectionProvenance::AXIS_CHANGED_FILE) {
            return 'the diff changed this file';
        }

        if ($reason['axis'] === SelectionProvenance::AXIS_ENTRY_POINT) {
            $node = $reason['node'] ?? null;

            return match (true) {
                $node === null => 'it references a reached entry point',
                str_starts_with($node, 'view::') => "it names {$node}, which the change reaches",
                default => "it references entry point {$node}",
            };
        }

        if ($reason['axis'] === SelectionProvenance::AXIS_METHOD_CALL) {
            $node = $reason['node'] ?? 'a changed method';

            return "it calls {$node}() by name (a changed method)";
        }

        if ($reason['axis'] === SelectionProvenance::AXIS_UNREAD_FILE) {
            $file = $reason['file'] ?? 'a changed file';

            return match ($reason['via'] ?? '') {
                'factory' => "it imports the model or the factory class that the changed factory {$file} builds",
                'config' => "it names a key of the changed config file {$file}",
                'seeder' => "it runs the changed seeder {$file}",
                'path' => "it names the path of the changed file {$file}",
                'class' => "it names, or runs the type generator for, the changed class in {$file}, which no application code names",
                'attribute' => "it runs the tool that reads a changed attribute in {$file} (tests.tooling_attributes)",
                'interface' => "it checks for an interface that the changed class in {$file} now implements, and no application code does",
                default => "it uses the changed support file {$file}",
            };
        }

        // The origin is the part worth reading: a changed class is the diff itself, a caller is one
        // hop of reasoning, and the two warrant different amounts of trust.
        $class = $reason['class'] ?? null;
        $kind = match ($reason['origin'] ?? '') {
            'changed' => 'a changed class',
            'reader' => 'it names a changed file no analysis reads',
            'child' => 'it extends a class the change involves',
            'builder' => 'it queries through a builder or collection the change involves',
            'pivot' => 'a test can write a pivot class the change involves through it',
            default => 'a caller of the change',
        };

        if ($class === null) {
            return "it imports {$kind}";
        }

        $support = $reason['file'] ?? 'a support file';

        return match ($reason['via'] ?? '') {
            'factory' => "it builds {$class} through a factory class ({$kind})",
            'support' => "it uses {$support}, which imports {$class} ({$kind})",
            'support-factory' => "it uses {$support}, which builds {$class} through a factory class ({$kind})",
            default => "it imports {$class} ({$kind})",
        };
    }

    /**
     * How much of the suite this selection is. Advisory: a large share is a fact about the diff,
     * not a defect in the selection, so it never changes the exit code — a caller that wants to run
     * everything above some share reads `testsShare` from `--json` and picks its own number, which
     * is the number it actually knows.
     *
     * @param  array{tests: list<string>, testsTotal: int, testsShare: float, testsExcluded: int, ...}  $selection
     */
    private function sizeLine(array $selection): string
    {
        $line = $selection['testsTotal'] === 0
            ? 'No runnable test files found in the suite, so there is no share to report'
            : sprintf(
                '%d of %d runnable test files (%d%%)',
                count($selection['tests']),
                $selection['testsTotal'],
                (int) round($selection['testsShare'] * 100),
            );

        return $selection['testsExcluded'] === 0
            ? $line
            : $line . sprintf(', %d excluded as unrunnable', $selection['testsExcluded']);
    }
}
