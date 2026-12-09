<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use App\Models\User;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\PendingCommand;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Support\RichterConfig;
use SanderMuller\Richter\Tests\Support\FakesGit;
use SanderMuller\Richter\Tests\Support\RebindsConsoleOutput;
use SanderMuller\Richter\Tests\Support\SplitConsoleOutput;
use SanderMuller\Richter\Tests\TestCase;

final class CommandsTest extends TestCase
{
    use FakesGit;
    use RebindsConsoleOutput;

    #[Test]
    public function benchmark_warns_when_no_cases_are_configured(): void
    {
        $this->runArtisan('richter:benchmark')
            ->expectsOutputToContain('No benchmark cases configured')
            ->assertSuccessful();
    }

    #[Test]
    public function benchmark_warns_when_no_fixture_matches_the_case_filter(): void
    {
        config()->set('richter.benchmark_cases', [$this->benchmarkCase()]);

        $this->runArtisan('richter:benchmark', ['--case' => 'nope'])
            ->expectsOutputToContain('No benchmark fixture matches')
            ->assertFailed();
    }

    #[Test]
    public function benchmark_skips_a_configured_case_whose_commit_is_unavailable(): void
    {
        config()->set('richter.benchmark_cases', [$this->benchmarkCase()]);

        $this->fakeGit([
            '*cat-file*' => Process::result(errorOutput: 'missing', exitCode: 1),
        ]);

        $this->runArtisan('richter:benchmark')
            ->expectsOutputToContain('SKIP')
            ->expectsOutputToContain('0 passed, 0 failed, 1 skipped (not evaluated) of 1 fixtures.')
            ->assertSuccessful();
    }

    #[Test]
    public function detect_changes_reports_an_empty_diff(): void
    {
        // A valid, empty diff — the command reports it without building the graph.
        $this->fakeEmptyDiff();

        $this->runArtisan('richter:detect-changes', ['--base' => 'HEAD'])
            ->expectsOutputToContain('No changed PHP files under app/ against HEAD.')
            ->assertSuccessful();
    }

    #[Test]
    public function detect_changes_profile_says_so_when_there_was_nothing_to_build(): void
    {
        $this->fakeEmptyDiff();
        // An empty diff returns before the graph is built, so --profile has no table to print. Silence
        // there reads as a broken flag: reported from a real run as two attempts that produced no output
        // at all, on a diff that happened to hold no PHP under app/.
        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:detect-changes', ['--base' => 'HEAD', '--profile' => true]);

        $this->assertStringContainsString('Build profile: nothing was built', Artisan::output());
    }

    #[Test]
    public function detect_changes_profile_json_says_so_too_and_stays_one_document(): void
    {
        $this->fakeEmptyDiff();
        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:detect-changes', ['--base' => 'HEAD', '--profile' => true, '--json' => true]);
        $output = Artisan::output();

        $this->assertStringContainsString('Build profile: nothing was built', $output);
        // The note rides on stderr, which the harness folds into one stream — so the payload still has
        // to decode from the first '{' onward, exactly as the profile table's own test requires.
        $decoded = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($decoded);
        $this->assertSame([], $decoded['changed'] ?? null, 'the empty-diff payload, undisturbed by the note');
    }

    #[Test]
    public function detect_changes_falls_back_to_the_configured_base_ref(): void
    {
        $this->fakeEmptyDiff();
        config()->set('richter.default_base', 'HEAD');

        $this->runArtisan('richter:detect-changes')
            ->expectsOutputToContain('No changed PHP files under app/ against HEAD.')
            ->assertSuccessful();
    }

    #[Test]
    public function detect_changes_notes_a_root_namespace_composer_json_does_not_corroborate(): void
    {
        $this->fakeEmptyDiff();
        // The skeleton maps `App\` to app/, so a configured `Wrong\` root can only under-report —
        // every app class sits outside it. That is the one check that explains an empty report.
        config()->set('richter.root_namespace', 'Wrong\\');

        $this->runArtisan('richter:detect-changes', ['--base' => 'HEAD'])
            ->expectsOutputToContain('richter traced the root namespace "Wrong\", which composer.json does not map to app/')
            ->assertSuccessful();
    }

    #[Test]
    public function detect_changes_markdown_carries_the_root_namespace_note_in_the_document(): void
    {
        // Stderr does not reach a posted PR comment, so the caveat has to be inside the markdown.
        config()->set('richter.root_namespace', 'Wrong\\');

        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--markdown' => true]);

        $this->assertStringContainsString('> ⚠️ Note: richter traced the root namespace "Wrong\\"', Artisan::output());
    }

    #[Test]
    public function impact_stays_silent_about_the_root_namespace_on_a_conventional_app(): void
    {
        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:impact', ['symbol' => User::class]);

        // Asserted on the note's own opening, not on the phrase "root namespace": the miss
        // diagnostic mentions the same words as one of its suggestions, and an absence assertion
        // that broad passes or fails on unrelated copy.
        $this->assertStringNotContainsString('Note: richter traced the root namespace', Artisan::output());
    }

    #[Test]
    public function impact_reports_the_blast_radius_of_a_symbol(): void
    {
        // Builds the real graph of the testbench skeleton. Both formatter branches (matched and
        // unmatched) quote the symbol, so the assertion holds regardless of what that graph contains.
        $this->runArtisan('richter:impact', ['symbol' => User::class])
            ->expectsOutputToContain('Resolving code graph…')
            ->expectsOutputToContain(User::class)
            ->assertSuccessful();
    }

    #[Test]
    public function detect_changes_warns_on_a_broken_base_ref(): void
    {
        $this->fakeUnknownBase('this-ref-does-not-exist-zzz');
        $this->runArtisan('richter:detect-changes', ['--base' => 'this-ref-does-not-exist-zzz'])
            ->expectsOutputToContain("git diff against 'this-ref-does-not-exist-zzz' failed")
            ->assertSuccessful();
    }

    #[Test]
    public function detect_changes_rejects_an_option_injection_shaped_base_ref(): void
    {
        $this->fakeGit([]);
        $this->expectException(InvalidArgumentException::class);

        $this->runArtisan('richter:detect-changes', ['--base' => '--upload-pack=evil'])->run();
    }

    #[Test]
    public function detect_changes_reports_a_real_diff_end_to_end(): void
    {
        // Faked git plumbing; the graph is built for real, so this covers the full
        // resolve → analyze → format chain. The changed file does not exist in the skeleton
        // working tree, which also exercises the unreadable-head-source honesty path: the file
        // must read UNRESOLVED, never as a falsely-empty "no impact".
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
        ]);

        // The report is one multi-line write; PendingCommand consumes only a single
        // expectsOutputToContain() per write, so assert on the raw output instead.
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'some-base']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Changed files:', $output);
        $this->assertStringContainsString('app/Models/User.php', $output);
        $this->assertStringContainsString('UNRESOLVED', $output);
        $this->assertStringContainsString('Risk:', $output);
    }

    #[Test]
    public function detect_changes_profile_prints_the_build_phase_split(): void
    {
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--profile' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Build profile', $output);
        $this->assertStringContainsString('brain-analyze', $output);
        $this->assertStringContainsString('total', $output);
        // The normal text report must still be there — --profile adds to the output, it never replaces it.
        $this->assertStringContainsString('Changed files:', $output);
    }

    #[Test]
    public function detect_changes_head_analyses_the_committed_tree(): void
    {
        // Without --head the diff is the working tree, which is what a developer wants before
        // committing. With it, the uncommitted work is excluded — the run in a dirty checkout whose
        // WIP is not the subject. `HEAD` must resolve to the commit, or the flag would silently mean
        // "working tree" for the most obvious value anyone would type.
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*rev-parse*' => Process::result("def456\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result(''),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--head' => 'HEAD']);

        $this->assertSame(0, $exitCode);
        // The diff range is the two-dot-three form against the resolved commit, never the
        // single-ref working-tree form.
        Process::assertRan(static fn (PendingProcess $process): bool => is_array($process->command)
            && in_array('diff', $process->command, true)
            && in_array('some-base...def456', $process->command, true));
    }

    #[Test]
    public function detect_changes_reads_test_references_from_the_working_tree(): void
    {
        // The control for the named-head case below: same diff, same tests/, no --head.
        $output = $this->runWithAHandlerTest([]);

        $this->assertStringContainsString('route::GET::/posts/{post}/reviews', $output);
        $this->assertStringContainsString('test-referenced', $output);
    }

    #[Test]
    public function detect_changes_does_not_check_test_references_under_a_named_head(): void
    {
        $output = $this->runWithAHandlerTest(['--head' => 'some-head']);

        $this->assertStringContainsString('route::GET::/posts/{post}/reviews', $output);
        $this->assertStringNotContainsString('test-referenced', $output);
        $this->assertStringNotContainsString('no test references this', $output);
        $this->assertStringContainsString('test references were not checked', $output);
    }

    #[Test]
    public function detect_changes_json_does_not_check_test_references_under_a_named_head(): void
    {
        // The JSON path builds its own index.
        $control = json_decode($this->runWithAHandlerTest(['--json' => true]), true, flags: JSON_THROW_ON_ERROR);
        $named = json_decode($this->runWithAHandlerTest(['--json' => true, '--head' => 'some-head']), true, flags: JSON_THROW_ON_ERROR);

        $this->assertIsArray($control);
        $this->assertIsArray($named);
        $this->assertIsArray($control['entryPointTestReferences']);
        $this->assertNotSame([], $control['entryPointTestReferences']);
        $this->assertNotSame([], $named['entryPoints']);
        $this->assertSame([], $named['entryPointTestReferences']);
        // Unchecked is unverified: the same no-hazard change grades a level higher.
        $this->assertSame('low', $control['risk']);
        $this->assertSame('medium', $named['risk']);
    }

    #[Test]
    public function task_slice_does_not_check_test_references_under_a_named_head(): void
    {
        // Task-slice composes the detect-changes document through `AffectedTests`' full analysis,
        // a third index. A surface left unchecked must read as unproven in every part of the slice.
        $control = json_decode($this->runWithAHandlerTest(['--json' => true], 'richter:task-slice'), true, flags: JSON_THROW_ON_ERROR);
        $named = json_decode($this->runWithAHandlerTest(['--json' => true, '--head' => 'some-head'], 'richter:task-slice'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertIsArray($control);
        $this->assertIsArray($named);
        $this->assertIsArray($control['verificationFalse']);
        $this->assertIsArray($named['verificationFalse']);
        $this->assertNotContains('route::GET::/posts/{post}/reviews', $control['verificationFalse']);
        $this->assertContains('route::GET::/posts/{post}/reviews', $named['verificationFalse']);
        $this->assertIsArray($named['unreferencedKept']);
        $this->assertContains('route::GET::/posts/{post}/reviews', $named['unreferencedKept']);
    }

    /**
     * A one-line body change in the fixture's review controller, plus a working-tree test that names
     * the controller and requests the reviews URI, so both reached routes resolve as referenced: one
     * through its handler, one through the literal URI, which needs no graph.
     *
     * @param  array<string, string|bool>  $options
     */
    private function runWithAHandlerTest(array $options, string $command = 'richter:detect-changes'): string
    {
        $this->useFixtureProject();

        $file = 'app/Http/Controllers/Post/ReviewController.php';
        $head = (string) file_get_contents(self::fixtureProjectPath() . '/' . $file);
        $base = str_replace('$post->load([Post::REVIEWS]);', '$post->loadMissing([Post::REVIEWS]);', $head);
        $this->assertNotSame($head, $base);

        $line = array_search('        $post->load([Post::REVIEWS]);', explode("\n", $head), true);
        $this->assertIsInt($line);
        ++$line;

        $diff = "diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n"
            . "@@ -{$line},1 +{$line},1 @@\n"
            . "-        \$post->loadMissing([Post::REVIEWS]);\n"
            . "+        \$post->load([Post::REVIEWS]);\n";

        $this->fakeGit([
            '*cat-file*' => Process::result(),
            '*merge-base*' => Process::result("abc123\n"),
            '*rev-parse*' => Process::result("def456\n"),
            '*diff*' => Process::result($diff),
            '*show*' => static fn (PendingProcess $process): mixed => Process::result(
                in_array("def456:{$file}", (array) $process->command, true) ? $head : $base,
            ),
        ]);

        $testsDir = self::fixtureProjectPath() . '/tests';
        // The cleanup below removes this tree. Fail loudly rather than delete a real fixture dir if
        // one is ever added.
        $this->assertDirectoryDoesNotExist($testsDir);
        $test = $testsDir . '/Feature/ReviewControllerTest.php';
        @mkdir(dirname($test), 0777, true);
        file_put_contents($test, "<?php\n\nuse App\\Http\\Controllers\\Post\\ReviewController;\n\n\$this->get('/posts/1/reviews')->assertJsonPath('data.id', 1);\n");

        try {
            $this->withoutMockingConsoleOutput();
            $exitCode = Artisan::call($command, ['--base' => 'some-base', ...$options]);
            $output = Artisan::output();
        } finally {
            $this->deleteTree($testsDir);
        }

        $this->assertSame(0, $exitCode);

        return $output;
    }

    #[Test]
    public function detect_changes_head_stays_silent_about_untracked_files(): void
    {
        // The flag exists for a dirty checkout, so the guard it was added around must not fire in
        // it: a file never `git add`-ed cannot be part of the committed tree being analysed, and
        // naming it would report a gap this run does not have.
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            // Two different rev-parse calls: the prefix lookup that re-roots `git status` paths
            // must stay EMPTY, or untracked detection breaks and the guard under test never fires.
            '*show-prefix*' => Process::result(),
            '*^{commit}*' => Process::result("def456\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*status*' => Process::result("?? app/Models/Report.php\n"),
            '*diff*' => Process::result(''),
        ]);

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--head' => 'HEAD']);

        $this->assertStringNotContainsString('untracked file(s)', Artisan::output());
    }

    #[Test]
    public function affected_tests_head_is_determinable_despite_untracked_files(): void
    {
        // Same guard, and here it cost the whole feature: the untracked short-circuit returned exit
        // 2 before the head was even read, so `--head` forced the full suite in exactly the checkout
        // it was added to analyse around.
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            // Two different rev-parse calls: the prefix lookup that re-roots `git status` paths
            // must stay EMPTY, or untracked detection breaks and the guard under test never fires.
            '*show-prefix*' => Process::result(),
            '*^{commit}*' => Process::result("def456\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*status*' => Process::result("?? app/Models/Report.php\n"),
            '*diff*' => Process::result(''),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--head' => 'HEAD', '--json' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, 'an untracked file cannot affect a committed tree');
        $decoded = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['determinable']);
    }

    #[Test]
    public function affected_tests_names_a_changed_test_file_and_skips_a_deleted_one(): void
    {
        // `tests/` is outside every tree the analysis reads, so no lane can find these. A test the
        // diff touched is affected by definition; a test the diff DELETED is a path a runner would
        // choke on.
        $existing = 'tests/Feature/TouchedTest.php';
        @mkdir(base_path('tests/Feature'), 0777, true);
        file_put_contents(base_path($existing), "<?php\n");
        $diff = "diff --git a/{$existing} b/{$existing}\n--- a/{$existing}\n+++ b/{$existing}\n@@ -0,0 +1,1 @@\n+// touched\n"
            . "diff --git a/tests/Feature/GoneTest.php b/tests/Feature/GoneTest.php\ndeleted file mode 100644\n--- a/tests/Feature/GoneTest.php\n+++ /dev/null\n@@ -1,1 +0,0 @@\n-// gone\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*status*' => Process::result(''),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--json' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $decoded = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($decoded);
        File::delete(base_path($existing));

        $this->assertSame([$existing], $decoded['tests']);
    }

    #[Test]
    public function affected_tests_excludes_a_changed_test_the_runner_cannot_execute(): void
    {
        // A diff that edits ONLY a browser test never reaches select() — `$changed` is empty and the
        // fast path returns straight away. That is also the diff shape most likely to hit the
        // exclusion, so the filter has to run here too.
        config(['richter.tests.unrunnable_paths' => ['tests/Browser/*']]);

        $browser = 'tests/Browser/SmokeTest.php';
        $feature = 'tests/Feature/StillRunnableTest.php';
        @mkdir(base_path('tests/Browser'), 0777, true);
        @mkdir(base_path('tests/Feature'), 0777, true);
        file_put_contents(base_path($browser), "<?php\n");
        file_put_contents(base_path($feature), "<?php\n");

        $diff = "diff --git a/{$browser} b/{$browser}\n--- a/{$browser}\n+++ b/{$browser}\n@@ -0,0 +1,1 @@\n+// touched\n"
            . "diff --git a/{$feature} b/{$feature}\n--- a/{$feature}\n+++ b/{$feature}\n@@ -0,0 +1,1 @@\n+// touched\n";

        Process::fake([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*status*' => Process::result(''),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--json' => true]);
        $output = Artisan::output();

        File::delete(base_path($browser));
        File::delete(base_path($feature));

        $decoded = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($decoded);
        $this->assertSame(0, $exitCode);
        $this->assertSame([$feature], $decoded['tests']);
        $this->assertSame(1, $decoded['testsExcluded']);
        // Still determinable: the runner cannot execute the file, which is a configuration answer,
        // not a reason to distrust the selection.
        $this->assertTrue($decoded['determinable']);
    }

    #[Test]
    public function affected_tests_seeds_a_frontend_spec_the_diff_itself_changed(): void
    {
        // The seeding asymmetry: a changed PHP test is listed, a changed spec was not. The
        // endpoint-reference axis cannot find a spec for a pure function — it references no
        // endpoint — so without seeding it is invisible.
        $spec = 'resources/js/lib/__tests__/thresholds.test.ts';
        @mkdir(base_path('resources/js/lib/__tests__'), 0777, true);
        file_put_contents(base_path($spec), "export const x = 1;\n");

        $diff = "diff --git a/{$spec} b/{$spec}\n--- a/{$spec}\n+++ b/{$spec}\n@@ -0,0 +1,1 @@\n+// touched\n";

        Process::fake([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*status*' => Process::result(''),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--json' => true]);
        $output = Artisan::output();

        File::delete(base_path($spec));

        $decoded = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($decoded);
        $this->assertSame(0, $exitCode);
        $this->assertSame([$spec], $decoded['frontendTests']);
    }

    #[Test]
    public function affected_tests_reports_the_selection_share_in_prose_but_never_in_plain(): void
    {
        // `--plain` is a command-substitution contract: it feeds
        // `php artisan test $(php artisan richter:affected-tests --plain)`, so one extra line there
        // reaches the runner as a file argument.
        $existing = 'tests/Feature/SharedTouchedTest.php';
        @mkdir(base_path('tests/Feature'), 0777, true);
        file_put_contents(base_path($existing), "<?php\n");
        $diff = "diff --git a/{$existing} b/{$existing}\n--- a/{$existing}\n+++ b/{$existing}\n@@ -0,0 +1,1 @@\n+// touched\n";

        Process::fake([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*status*' => Process::result(''),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:affected-tests', ['--base' => 'some-base']);
        $prose = Artisan::output();

        Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--plain' => true]);
        $plain = Artisan::output();

        File::delete(base_path($existing));

        $this->assertStringContainsString('runnable test files', $prose);
        $this->assertSame($existing, trim($plain));
        foreach (explode("\n", trim($plain)) as $line) {
            $this->assertStringEndsWith('Test.php', trim($line));
        }
    }

    #[Test]
    public function affected_tests_explain_names_every_reason_a_file_was_selected(): void
    {
        $existing = 'tests/Feature/ExplainedTest.php';
        @mkdir(base_path('tests/Feature'), 0777, true);
        file_put_contents(base_path($existing), "<?php\n");
        $diff = "diff --git a/{$existing} b/{$existing}\n--- a/{$existing}\n+++ b/{$existing}\n@@ -0,0 +1,1 @@\n+// touched\n";

        Process::fake([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*status*' => Process::result(''),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--explain' => $existing]);
        $output = Artisan::output();

        File::delete(base_path($existing));

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString("{$existing} IS in the selection.", $output);
        $this->assertStringContainsString('the diff changed this file', $output);
    }

    #[Test]
    public function affected_tests_explain_answers_for_a_file_that_does_not_exist(): void
    {
        // Answered, not rejected. The command never stats the path — a caller asking about a file
        // they just deleted gets the honest answer rather than a usage error.
        Process::fake([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*status*' => Process::result(''),
            '*diff*' => Process::result(''),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--explain' => 'tests/Feature/GoneForeverTest.php']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('is NOT in the selection.', $output);
        $this->assertStringContainsString('no axis matched it: the diff did not change it', $output);
    }

    #[Test]
    public function affected_tests_explain_says_when_a_path_could_never_be_selected(): void
    {
        Process::fake([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*status*' => Process::result(''),
            '*diff*' => Process::result(''),
        ]);

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--explain' => 'tests/Support/InteractsWithPosts.php']);

        $this->assertStringContainsString('only conventionally-named *Test.php files', Artisan::output());
    }

    #[Test]
    public function affected_tests_explain_emits_a_sparse_json_document(): void
    {
        Process::fake([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*status*' => Process::result(''),
            '*diff*' => Process::result(''),
        ]);

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--explain' => 'tests/Feature/UnmatchedTest.php', '--json' => true]);
        $decoded = json_decode(Artisan::output(), associative: true);

        $this->assertIsArray($decoded);
        $this->assertSame('tests/Feature/UnmatchedTest.php', $decoded['test']);
        $this->assertFalse($decoded['selected']);
        $this->assertSame('no-axis-matched', $decoded['notSelected']);
        // Sparse: the keys that do not apply are absent, never null.
        $this->assertArrayNotHasKey('excludedBy', $decoded);
        $this->assertArrayNotHasKey('reasons', $decoded);
    }

    #[Test]
    public function affected_tests_explain_is_rejected_alongside_plain(): void
    {
        // `--plain` feeds `php artisan test $(…)`, so an explanation line there arrives as a file
        // argument to the runner.
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'HEAD', '--explain' => 'tests/Feature/AnyTest.php', '--plain' => true]);
        $decoded = json_decode(Artisan::output(), associative: true);

        $this->assertSame(1, $exitCode);
        $this->assertIsArray($decoded);
        $error = $decoded['error'] ?? null;
        $this->assertIsString($error);
        $this->assertStringContainsString('mutually exclusive', $error);
    }

    #[Test]
    public function affected_tests_explain_still_answers_when_the_selection_is_undeterminable(): void
    {
        // The exit code is the SELECTION's, untouched — asking why one file was picked must never
        // change what the command says about the whole diff.
        Process::fake([
            '*merge-base*' => Process::result(errorOutput: 'fatal: bad revision', exitCode: 128),
            '*rev-parse*' => Process::result(),
            '*status*' => Process::result(''),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'this-ref-does-not-exist-zzz', '--explain' => 'tests/Feature/AnyTest.php']);
        $output = Artisan::output();

        $this->assertSame(2, $exitCode);
        $this->assertStringContainsString('is NOT in the selection.', $output);
        $this->assertStringContainsString('floor, not the answer', $output);
    }

    #[Test]
    public function affected_tests_an_unresolvable_head_is_undetermined_not_an_error(): void
    {
        // The exit code is the contract: 2 means "run the full suite", 1 means the command itself
        // broke. A ref that will not resolve is an expected failure and has to come out as the
        // former, or a CI job reading the code learns the wrong thing.
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*^{commit}*' => Process::result(errorOutput: 'unknown revision', exitCode: 128),
            '*status*' => Process::result(''),
            '*diff*' => Process::result(''),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--head' => 'nope', '--json' => true]);
        $output = Artisan::output();

        $this->assertSame(2, $exitCode);
        $decoded = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($decoded);
        $this->assertFalse($decoded['determinable']);
    }

    #[Test]
    public function task_slice_emits_one_document_with_an_empty_diff(): void
    {
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*^{commit}*' => Process::result("abc123\n"),
            '*status*' => Process::result(''),
            '*diff*' => Process::result(''),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:task-slice', ['--base' => 'some-base']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $decoded = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($decoded);
        // Every declared field, in order — the same contract the other machine documents keep.
        $this->assertSame([
            'base', 'kept', 'unreferencedKept', 'hazards', 'findings', 'verificationFalse',
            'runImpact', 'runImpactOn', 'affectedTestsDeterminable', 'affectedTests',
            'affectedFrontendTests', 'affectedTestsReasons', 'droppedHubCount', 'entryPointCount',
            'changedFiles', 'risk', 'riskCause', 'unresolved', 'lowConfidence',
        ], array_keys($decoded));
        $this->assertSame([], $decoded['kept']);
        $this->assertFalse($decoded['runImpact']);
    }

    #[Test]
    public function task_slice_reads_a_kept_route_as_proven_through_its_handler_class(): void
    {
        // The stub names neither the route nor its URI, only the controller, so the surface resolves
        // solely through the graph. Both halves have to hold for the route to leave `unreferencedKept`:
        // the presenter must be handed the test index at all, and that index must be bound to the graph.
        $this->fakeBenchmarkReplayReachingRoutes([
            '*show-prefix*' => Process::result(),
            '*^{commit}*' => Process::result("abc123\n"),
            '*status*' => Process::result(''),
        ]);
        $testsDir = self::fixtureProjectPath() . '/tests';
        // The cleanup below removes this tree. Fail loudly rather than delete a real fixture dir if
        // one is ever added.
        $this->assertDirectoryDoesNotExist($testsDir);
        $test = $testsDir . '/Feature/ReviewPageTest.php';
        @mkdir(dirname($test), 0777, true);
        file_put_contents($test, "<?php\n\nuse App\\Http\\Controllers\\Post\\ReviewController;\n\nit('renders', fn () => \$this->assertSame(ReviewController::class, ReviewController::class));\n");

        try {
            $this->withoutMockingConsoleOutput();
            $exitCode = Artisan::call('richter:task-slice', ['--base' => 'some-base']);
            $output = Artisan::output();
        } finally {
            $this->deleteTree($testsDir);
        }

        $this->assertSame(0, $exitCode);
        $decoded = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($decoded);
        $this->assertIsArray($decoded['kept']);
        $this->assertIsArray($decoded['unreferencedKept']);
        $this->assertIsArray($decoded['verificationFalse']);
        $this->assertContains('route::GET::/posts/{post}/reviews', $decoded['kept']);
        $this->assertNotContains('route::GET::/posts/{post}/reviews', $decoded['unreferencedKept']);
        // The analysis grades risk BEFORE the selection runs, so it reads the index unbound unless the
        // bind comes first — the route then counts as unverified and the level floors at medium.
        $this->assertNotContains('route::GET::/posts/{post}/reviews', $decoded['verificationFalse']);
        $this->assertSame('low', $decoded['risk']);
    }

    #[Test]
    public function the_keep_set_lists_its_surfaces_in_the_reading_order_of_the_entry_points(): void
    {
        // Two changed controllers, one explaining two routes and one explaining a single route. The
        // reading order puts the more specifically explained route first; the walk reaches it last.
        $app = $this->app;
        $this->assertInstanceOf(Application::class, $app);
        $app->setBasePath(self::fixtureProjectPath());
        $review = 'app/Http/Controllers/Post/ReviewController.php';
        $reviewSource = (string) file_get_contents(self::fixtureProjectPath() . '/' . $review);
        $reviewLine = array_search('        return ReviewResource::make($post);', explode("\n", $reviewSource), true);
        $this->assertIsInt($reviewLine);
        ++$reviewLine;
        $search = 'app/Http/Controllers/Post/DashboardSearchController.php';
        $searchSource = (string) file_get_contents(self::fixtureProjectPath() . '/' . $search);
        $searchLine = array_search('        return Post::query()->get();', explode("\n", $searchSource), true);
        $this->assertIsInt($searchLine);
        ++$searchLine;

        $this->fakeGit([
            '*show-prefix*' => Process::result(),
            '*^{commit}*' => Process::result("abc123\n"),
            '*status*' => Process::result(''),
            '*cat-file*' => Process::result(),
            '*merge-base*' => Process::result("base123\n"),
            '*diff*' => Process::result("diff --git a/{$review} b/{$review}\n--- a/{$review}\n+++ b/{$review}\n"
                . "@@ -{$reviewLine},1 +{$reviewLine},1 @@\n"
                . "-        return ReviewResource::make(\$post->withoutRelations());\n"
                . "+        return ReviewResource::make(\$post);\n"
                . "diff --git a/{$search} b/{$search}\n--- a/{$search}\n+++ b/{$search}\n"
                . "@@ -{$searchLine},1 +{$searchLine},1 @@\n"
                . "-        return Post::query()->latest()->get();\n"
                . "+        return Post::query()->get();\n"),
            "*show*{$search}*" => Process::result($searchSource),
            '*show*' => Process::result($reviewSource),
        ]);

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--json' => true]);
        $output = Artisan::output();

        $decoded = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($decoded);
        $this->assertIsArray($decoded['entryPointKeepSet']);
        $this->assertSame(
            ['route::GET::/dashboard/search', 'route::GET::/posts/{post}/edit', 'route::GET::/posts/{post}/reviews'],
            $decoded['entryPoints'],
        );
        // No hub list is configured, so the keep set is every surface, in the same order.
        $this->assertSame($decoded['entryPoints'], $decoded['entryPointKeepSet']['kept']);
    }

    #[Test]
    public function task_slice_stays_one_document_when_the_ref_will_not_resolve(): void
    {
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*^{commit}*' => Process::result(errorOutput: 'unknown revision', exitCode: 128),
            '*status*' => Process::result(''),
            '*diff*' => Process::result(''),
        ]);

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:task-slice', ['--base' => 'some-base', '--head' => 'nope']);
        $output = Artisan::output();

        $decoded = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($decoded);
        // The selection fails safe rather than erroring, so the slice reports it as undeterminable.
        $this->assertFalse($decoded['affectedTestsDeterminable']);
        $this->assertNotSame([], $decoded['affectedTestsReasons']);
    }

    #[Test]
    public function detect_changes_json_stays_one_document_when_head_will_not_resolve(): void
    {
        // --json owns stdout. An unresolvable ref must travel through the command's JSON error path,
        // not escape from a preflight before that path exists.
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*^{commit}*' => Process::result(errorOutput: 'unknown revision', exitCode: 128),
            '*status*' => Process::result(''),
            '*diff*' => Process::result(''),
        ]);

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--head' => 'nope', '--json' => true]);
        $output = Artisan::output();

        $decoded = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($decoded, 'stdout must still be one parseable document');
        $this->assertArrayHasKey('error', $decoded);
    }

    #[Test]
    public function detect_changes_profile_names_the_analysis_path(): void
    {
        // The label exists to answer "did the partial rebuild engage?", and it is only worth having
        // if the flag documented to show it can reach it. It could not: --profile used to force a
        // fully fresh build, which discards the merge base, so the path was always `full` by
        // construction and the question had no answer.
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--profile' => true]);
        $output = Artisan::output();

        $this->assertMatchesRegularExpression('/brain-analyze \((full|scoped|scoped-rejected)\)/', $output);
        $this->assertStringContainsString('forced rebuild', $output);
    }

    #[Test]
    public function detect_changes_profile_names_why_the_scoped_path_was_not_taken(): void
    {
        // The label alone reads the same for a first run, an entry this version cannot revive, and a
        // precondition that genuinely failed — and those want three different responses. Whichever it
        // was has to reach the operator, since the process is the only place that knows.
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
        ]);

        config()->set('richter.cache.enabled', true);
        config()->set('richter.cache.directory', sys_get_temp_dir() . '/richter-profile-reason-' . bin2hex(random_bytes(8)));

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--profile' => true]);
        $output = Artisan::output();

        $this->assertStringContainsString('no scoped rebuild: no-cache-entry', $output);
        $this->assertStringContainsString('nothing cached yet', $output);

        new Filesystem()->deleteDirectory(RichterConfig::cacheDirectory());
    }

    #[Test]
    public function detect_changes_profile_with_no_cache_reports_a_cold_build(): void
    {
        // The other half of the split: --no-cache alongside --profile still measures a build with no
        // merge base at all, so the cold number stays available.
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--profile' => true, '--no-cache' => true]);
        $output = Artisan::output();

        $this->assertStringContainsString('cold build, cache bypassed', $output);
    }

    #[Test]
    public function detect_changes_profile_json_still_emits_a_single_document(): void
    {
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--json' => true, '--profile' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Build profile', $output);

        // --profile writes to stderr, --json to stdout; the test harness captures both into one
        // buffer (profile lines first), so decode the report from the first '{' onward.
        $decoded = json_decode(substr($output, (int) strpos($output, '{')), associative: true);

        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('entryPointPaths', $decoded);
    }

    #[Test]
    public function detect_changes_json_warns_about_untracked_files_on_stderr_only(): void
    {
        // `git diff` never shows an untracked file — HEAD mode or not — so an untracked file under
        // app/ gets an honest stderr note. --json must still be a single parseable document on stdout.
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            // base_path() is modelled as the git repo root here, so `git rev-parse --show-prefix`
            // returns an empty prefix and the `app/`-relative status paths below need no re-rooting.
            '*rev-parse*' => Process::result(),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*status*' => Process::result("?? app/Models/Report.php\n"),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--json' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('untracked file(s)', $output);
        $this->assertStringContainsString('app/Models/Report.php', $output);

        // The warning writes to stderr, --json to stdout; the harness captures both into one buffer
        // (warning first), so decode the report from the first '{' onward, same as --profile above.
        $decoded = json_decode(substr($output, (int) strpos($output, '{')), associative: true);

        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('entryPointPaths', $decoded);
    }

    #[Test]
    public function detect_changes_accepts_the_explain_flag(): void
    {
        $this->fakeEmptyDiff();
        $this->runArtisan('richter:detect-changes', ['--base' => 'HEAD', '--explain' => true])
            ->expectsOutputToContain('No changed PHP files under app/ against HEAD.')
            ->assertSuccessful();
    }

    #[Test]
    public function detect_changes_json_carries_the_entry_point_paths_field(): void
    {
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--json' => true]);
        $decoded = json_decode(Artisan::output(), associative: true);

        $this->assertSame(0, $exitCode);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('entryPointPaths', $decoded);
    }

    #[Test]
    public function detect_changes_markdown_reports_a_real_diff_end_to_end(): void
    {
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--markdown' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('## Richter change impact', $output);
        $this->assertStringContainsString('**Risk:**', $output);
        // The file resolved to no graph node, so the row echoes the FQCN the path derived to — the one
        // fact that tells a reader whether the miss is a coverage gap or a wrong root namespace.
        $this->assertStringContainsString('| `app/Models/User.php`<br>→ `App\Models\User` |', $output);
        $this->assertStringContainsString('UNRESOLVED', $output);
    }

    #[Test]
    public function detect_changes_markdown_renders_the_gate_verdict_as_markdown(): void
    {
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--markdown' => true, '--fail-on-unresolved' => true]);
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('**Gate:** FAIL', $output);
    }

    #[Test]
    public function detect_changes_rejects_json_combined_with_markdown_as_a_json_error(): void
    {
        // With --json present even the usage error must keep stdout a single parseable document.
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--json' => true, '--markdown' => true]);
        $decoded = json_decode(Artisan::output(), associative: true);

        $this->assertSame(1, $exitCode);
        $this->assertIsArray($decoded);
        $this->assertIsString($decoded['error']);
        $this->assertStringContainsString('mutually exclusive', $decoded['error']);
    }

    /**
     * The faked diff every --html case below runs against: one changed, ungraphed model file.
     *
     * The trailing '*' catch-all matters: a command matching no pattern is NOT faked, it is really
     * executed — which for --open would launch a browser during the suite.
     */
    private function fakeDiff(): void
    {
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
            '*' => Process::result(),
        ]);
    }

    private function reportPath(): string
    {
        return sys_get_temp_dir() . '/richter-report-' . getmypid() . '.html';
    }

    #[Test]
    public function detect_changes_rejects_html_combined_with_json_as_a_json_error(): void
    {
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--html' => 'x.html', '--json' => true]);
        $decoded = json_decode(Artisan::output(), associative: true);

        $this->assertSame(1, $exitCode);
        $this->assertIsArray($decoded);
        $this->assertIsString($decoded['error']);
        $this->assertStringContainsString('cannot be combined', $decoded['error']);
    }

    #[Test]
    public function detect_changes_rejects_html_combined_with_markdown(): void
    {
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--html' => 'x.html', '--markdown' => true]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('cannot be combined', Artisan::output());
    }

    #[Test]
    public function detect_changes_open_without_html_is_a_usage_error(): void
    {
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--open' => true]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('requires --html', Artisan::output());
    }

    #[Test]
    public function detect_changes_html_writes_a_self_contained_file(): void
    {
        $this->fakeDiff();
        $path = $this->reportPath();

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--html' => $path]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertFileExists($path);

        $html = (string) file_get_contents($path);
        File::delete($path);

        $this->assertStringContainsString('<!DOCTYPE html>', $html);
        $this->assertStringNotContainsString('https://', $html);

        foreach (['Overview', 'Graph', 'Paths', 'Changes', 'Advisory'] as $tab) {
            $this->assertStringContainsString(">{$tab}</button>", $html);
        }

        // stdout carries the confirmation, not a second copy of the report.
        $this->assertStringContainsString('Report written to', $output);
        $this->assertStringNotContainsString('Richter change impact', $output);
    }

    #[Test]
    public function detect_changes_html_writes_a_report_even_for_an_empty_diff(): void
    {
        $this->fakeEmptyDiff();
        // Asking for a file and getting none reads as a failure, and CI would link a missing artifact.
        $path = $this->reportPath();

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'HEAD', '--html' => $path]);

        $this->assertSame(0, $exitCode);
        $this->assertFileExists($path);

        $html = (string) file_get_contents($path);
        File::delete($path);

        $this->assertStringContainsString('>LOW</strong>', $html);
        $this->assertStringContainsString('Nothing reached — no graph to draw.', $html);
    }

    #[Test]
    public function detect_changes_html_on_an_empty_diff_still_reflects_a_gated_run(): void
    {
        $this->fakeEmptyDiff();
        // An empty diff always passes, but a report from a gated run must not claim it was advisory.
        $path = $this->reportPath();

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'HEAD', '--html' => $path, '--fail-on' => 'low']);

        $this->assertSame(0, $exitCode);

        $html = (string) file_get_contents($path);
        File::delete($path);

        $this->assertStringNotContainsString('(advisory)', $html);
        $this->assertStringContainsString('not tripped', $html);
    }

    #[Test]
    public function detect_changes_html_fails_loudly_when_the_report_cannot_be_written(): void
    {
        // Announcing a report that was never written is the artifact-shaped version of a false
        // "no impact" — CI would publish a link to a file that does not exist.
        $this->fakeDiff();

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', [
            '--base' => 'some-base',
            '--html' => sys_get_temp_dir() . '/richter-no-such-dir-' . getmypid() . '/report.html',
        ]);
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Could not write the report', $output);
        $this->assertStringNotContainsString('Report written to', $output);
    }

    #[Test]
    public function detect_changes_rejects_an_empty_html_path(): void
    {
        // `--html=` parses to "" rather than null, which would otherwise reach file_put_contents('').
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--html' => '']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('requires a path', Artisan::output());
    }

    #[Test]
    public function detect_changes_rejects_a_bare_html_flag_with_no_value(): void
    {
        // `--html` with no value parses to null — indistinguishable from an absent flag through
        // `option()` — so before the token check it fell through and wrote the TEXT report to stdout,
        // producing no file and no message. A reader who asked for HTML got something else in silence.
        // The `--fail-on` flags already fail closed the same way, via the same `hasParameterOption()`.
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--html' => null]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('requires a path', Artisan::output());
    }

    #[Test]
    public function detect_changes_html_renders_editor_links_when_configured(): void
    {
        // The editor config drives clickable file references end to end.
        config()->set('richter.editor', 'phpstorm');
        $this->fakeDiff();
        $path = $this->reportPath();

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--html' => $path]);

        $html = (string) file_get_contents($path);
        File::delete($path);

        $this->assertStringContainsString('<a class="ref" href="phpstorm://open?file=', $html);
    }

    #[Test]
    public function detect_changes_html_still_evaluates_the_gate(): void
    {
        // --html is a rendering choice; it must never turn a failing gate green.
        $this->fakeDiff();
        $path = $this->reportPath();

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--html' => $path, '--fail-on-unresolved' => true]);
        $output = Artisan::output();

        File::delete($path);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Gate: FAIL', $output);
    }

    #[Test]
    public function detect_changes_open_invokes_the_platform_opener(): void
    {
        $this->fakeDiff();
        $path = $this->reportPath();

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--html' => $path, '--open' => true]);

        File::delete($path);

        Process::assertRan(static fn (PendingProcess $process): bool => is_array($process->command)
            && in_array($path, $process->command, strict: true));
    }

    #[Test]
    public function detect_changes_warns_but_still_succeeds_when_the_opener_fails(): void
    {
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";
        $path = $this->reportPath();

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
            // The report is already on disk, so a dead opener is a warning, never a failed run.
            '*' => Process::result(errorOutput: 'no opener', exitCode: 1),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--html' => $path, '--open' => true]);
        $output = Artisan::output();

        File::delete($path);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Could not open', $output);
    }

    #[Test]
    public function impact_markdown_emits_a_document_without_the_progress_line(): void
    {
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:impact', ['symbol' => 'Zzz\\Nonexistent\\Symbol', '--markdown' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('## Richter blast radius:', $output);
        $this->assertStringNotContainsString('Resolving code graph…', $output);
    }

    #[Test]
    public function impact_rejects_json_combined_with_markdown_as_a_json_error(): void
    {
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:impact', ['symbol' => 'X', '--json' => true, '--markdown' => true]);
        $decoded = json_decode(Artisan::output(), associative: true);

        $this->assertSame(1, $exitCode);
        $this->assertIsArray($decoded);
        $this->assertIsString($decoded['error']);
        $this->assertStringContainsString('mutually exclusive', $decoded['error']);
    }

    #[Test]
    public function impact_accepts_the_no_cache_flag(): void
    {
        $this->runArtisan('richter:impact', ['symbol' => 'Zzz\\Nonexistent\\Symbol', '--no-cache' => true])
            ->expectsOutputToContain('No graph nodes matched')
            ->assertSuccessful();
    }

    #[Test]
    public function affected_tests_reports_an_empty_diff_as_a_determinable_empty_selection(): void
    {
        $this->fakeEmptyDiff();
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'HEAD', '--plain' => true]);

        $this->assertSame(0, $exitCode);
        $this->assertSame('', trim(Artisan::output()));
    }

    #[Test]
    public function affected_tests_text_mode_reports_a_determinable_empty_selection(): void
    {
        $this->fakeEmptyDiff();
        $this->runArtisan('richter:affected-tests', ['--base' => 'HEAD'])
            ->expectsOutputToContain('Affected tests: 0')
            ->assertSuccessful();
    }

    #[Test]
    public function affected_tests_accepts_the_no_cache_flag(): void
    {
        $this->fakeEmptyDiff();
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'HEAD', '--plain' => true, '--no-cache' => true]);

        $this->assertSame(0, $exitCode);
    }

    #[Test]
    public function affected_tests_json_empty_diff_is_determinable(): void
    {
        $this->fakeEmptyDiff();
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'HEAD', '--json' => true]);
        $decoded = json_decode(Artisan::output(), associative: true);

        $this->assertSame(0, $exitCode);
        $this->assertIsArray($decoded);
        $this->assertSame('HEAD', $decoded['base']);
        $this->assertTrue($decoded['determinable']);
        $this->assertSame([], $decoded['tests']);
    }

    #[Test]
    public function a_removed_resource_key_still_read_by_a_consumer_is_a_finding(): void
    {
        // End-to-end consumer parity: the fixture's review-consumer.ts fetches the
        // reviews route and reads `.summary`; the faked diff removes 'summary' from the
        // resource that route's controller composes. It is a tier-2 HAZARD — a payload key a
        // consumer still reads is a thing that breaks — so switching the lane off removes it.
        $withLane = $this->detectChangesJsonForRemovedResourceKey();
        $withoutLane = $this->detectChangesJsonForRemovedResourceKey(noPayloadParity: true);

        $hazards = $withLane['hazards'] ?? null;
        $this->assertIsArray($hazards);
        $expected = "resources/js/review-consumer.ts references GET /posts/{post}/reviews and reads 'summary', which this diff removes from App\\Http\\Resources\\Api\\v2\\Post\\ReviewResource";
        $this->assertContains($expected, array_column($hazards, 'evidence'));
        $this->assertContains('parity', array_column($hazards, 'lane'));
        $this->assertContains(2, array_column($hazards, 'tier'));

        $withoutHazards = $withoutLane['hazards'] ?? null;
        $this->assertIsArray($withoutHazards);
        $this->assertNotContains($expected, array_column($withoutHazards, 'evidence'));
        // The lane's own findings list is untouched either way — what moved is the destination.
        $this->assertSame($withoutLane['findings'], $withLane['findings']);
    }

    #[Test]
    public function consumer_parity_findings_never_alter_the_affected_tests_selection(): void
    {
        // Findings are advisory strings — the selection and its determinability must be
        // byte-identical with the whole parity family on or off.
        $this->fakeRemovedResourceKeyDiff();
        config()->set('richter.payload_parity.enabled', true);
        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--json' => true]);
        $withLane = Artisan::output();

        $this->fakeRemovedResourceKeyDiff();
        config()->set('richter.payload_parity.enabled', false);
        Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--json' => true]);

        $this->assertSame($withLane, Artisan::output());
    }

    /** Fixture base path, frontend root config, the reviews route on the running router, and a faked diff removing 'summary' from ReviewResource. */
    private function fakeRemovedResourceKeyDiff(): void
    {
        $this->useFixtureProject();
        config()->set('richter.frontend.roots', ['resources/js']);
        // The consumer index resolves endpoint literals against the RUNNING app's router.
        Route::get('/posts/{post}/reviews', ['App\Http\Controllers\Post\ReviewController', 'show'])->name('posts.reviews.show');

        $file = 'app/Http/Resources/Api/v2/Post/ReviewResource.php';
        $headSource = (string) file_get_contents(self::fixtureProjectPath() . '/' . $file);
        $needle = "            'slug' => \$this->slug,";
        $index = array_search($needle, explode("\n", $headSource), true);
        $this->assertIsInt($index);
        $line = $index + 1;
        $baseSource = str_replace($needle, $needle . "\n            'summary' => true,", $headSource);

        $diff = "diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n"
            . '@@ -' . ($line + 1) . ",1 +{$line},0 @@\n"
            . "-            'summary' => true,\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*rev-parse*' => Process::result(),
            '*status*' => Process::result(''),
            '*show*' => Process::result($baseSource),
            '*diff*' => Process::result($diff),
        ]);
    }

    /** @return array<mixed> */
    private function detectChangesJsonForRemovedResourceKey(bool $noPayloadParity = false): array
    {
        $this->fakeRemovedResourceKeyDiff();

        $this->withoutMockingConsoleOutput();
        $parameters = ['--base' => 'some-base', '--json' => true];

        if ($noPayloadParity) {
            $parameters['--no-payload-parity'] = true;
        }

        Artisan::call('richter:detect-changes', $parameters);

        $document = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);

        return $document;
    }

    #[Test]
    public function impact_reports_the_reached_entry_surfaces_with_annotations(): void
    {
        // The job's callers walk reaches the route through the controller; the fixture
        // has no tests/ dir, so the surface carries the unreferenced tag.
        $this->useFixtureProject();

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:impact', ['symbol' => 'App\\Jobs\\ProcessPostJob']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Entry surfaces reached (', $output);
        $this->assertStringContainsString('route::GET::/posts/{post}/reviews', $output);
        $this->assertStringContainsString('no test references this', $output);
    }

    #[Test]
    public function impact_reads_a_route_as_referenced_through_its_handler_class(): void
    {
        // The stub names neither the route (`auth.login`) nor its URI — only the controller — so name
        // and URI matching both miss and the surface resolves solely by following
        // `route-to-controller` through the graph. Naming either would destroy the test's point.
        $this->useFixtureProject();
        $testsDir = self::fixtureProjectPath() . '/tests';
        // The cleanup below removes this tree. Fail loudly rather than delete a real fixture dir if
        // one is ever added.
        $this->assertDirectoryDoesNotExist($testsDir);
        $test = $testsDir . '/Feature/SocialAuthTest.php';
        @mkdir(dirname($test), 0777, true);
        file_put_contents($test, "<?php\n\nuse App\\Http\\Controllers\\Auth\\SocialAuthController;\n");

        try {
            $this->withoutMockingConsoleOutput();
            $exitCode = Artisan::call('richter:impact', ['symbol' => 'App\\Http\\Controllers\\Auth\\SocialAuthController']);
            $output = Artisan::output();
        } finally {
            $this->deleteTree($testsDir);
        }

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('route::GET::/auth/login', $output);
        $this->assertStringContainsString('test-referenced', $output);
        $this->assertStringNotContainsString('/auth/login  [⚠ no test references this]', $output);
    }

    #[Test]
    public function impact_explain_renders_the_chain_to_the_entry_surface(): void
    {
        $this->useFixtureProject();

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:impact', ['symbol' => 'App\\Jobs\\ProcessPostJob', '--explain' => true]);

        $this->assertStringContainsString('↳', Artisan::output());
    }

    #[Test]
    public function impact_renders_zero_reached_entry_surfaces_as_none(): void
    {
        // Routes are graph roots — nothing calls one, so its impact reaches no entry
        // surface and the section must say so rather than disappear.
        $this->useFixtureProject();

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:impact', ['symbol' => 'dashboard/search']);
        $output = Artisan::output();

        $this->assertStringContainsString('Entry surfaces reached (0):', $output);
        $this->assertStringContainsString('(none)', $output);
    }

    #[Test]
    public function impact_json_carries_the_annotation_keys_in_the_declared_order(): void
    {
        $this->useFixtureProject();

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:impact', ['symbol' => 'App\\Jobs\\ProcessPostJob', '--json' => true]);

        $document = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertIsArray($document);
        $this->assertSame([
            'target',
            'callers',
            'dependencies',
            'entryPoints',
            'associationEntryPoints',
            'associationEntryPointsVia',
            'entryPointPaths',
            'entryPointLocations',
            'entryPointSecurity',
            'entryPointGates',
            'entryPointAuthGates',
            'entryPointRuntimeGuards',
            'entryPointTestReferences',
        ], array_keys($document));
        $entryPoints = $document['entryPoints'] ?? null;
        $this->assertIsArray($entryPoints);
        $this->assertContains('route::GET::/posts/{post}/reviews', $entryPoints);

        $references = $document['entryPointTestReferences'] ?? null;
        $this->assertIsArray($references);
        $this->assertSame('unreferenced', $references['route::GET::/posts/{post}/reviews'] ?? null);
    }

    private function useFixtureProject(): void
    {
        $app = $this->app;
        $this->assertInstanceOf(Application::class, $app);
        $app->setBasePath(self::fixtureProjectPath());
    }

    #[Test]
    public function affected_tests_untracked_file_wins_the_reason_over_an_unresolvable_base(): void
    {
        // Characterization for the assembly extraction (spec: agent-surface-expansion,
        // Phase 2). baseRef() validates only the argument SHAPE (a "-" prefix) — a
        // well-formed but unresolvable ref fails later, in ChangedSymbols::resolve(),
        // which the untracked short-circuit precedes. So with both present, the
        // untracked reason wins and the emitted base stays the requested ref.
        $this->fakeGit([
            '*rev-parse*' => Process::result(errorOutput: 'fatal: bad revision', exitCode: 128),
            '*merge-base*' => Process::result(errorOutput: 'fatal: bad revision', exitCode: 128),
            '*status*' => Process::result("?? app/Models/Report.php\n"),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'nonsense-ref', '--json' => true]);
        $output = Artisan::output();

        // The stderr untracked-files note precedes the JSON document in the combined
        // buffer; the document starts at the first brace.
        $braceAt = strpos($output, '{');
        $this->assertIsInt($braceAt);
        $document = json_decode(substr($output, $braceAt), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(2, $exitCode);
        $this->assertIsArray($document);
        $this->assertFalse($document['determinable']);
        $this->assertSame('nonsense-ref', $document['base']);
        // The stderr note's data source never leaks into the document — the key set IS
        // the declared --json contract.
        $this->assertSame(['base', 'determinable', 'reasons', 'tests', 'testsTotal', 'testsShare', 'testsExcluded', 'frontendTests', 'unreferencedEntryPoints', 'unresolvedDispatchSites', 'unreadFiles'], array_keys($document));

        $reasons = $document['reasons'] ?? null;
        $this->assertIsArray($reasons);
        $this->assertCount(1, $reasons);
        $reason = $reasons[0] ?? null;
        $this->assertIsString($reason);
        $this->assertStringContainsString('untracked', strtolower($reason));
    }

    #[Test]
    public function affected_tests_a_malformed_base_wins_the_reason_over_an_untracked_file(): void
    {
        // The one base failure that DOES precede the untracked check: baseRef() rejects
        // a "-"-prefixed ref at argument-validation time, so its reason wins and the
        // emitted base degrades to the requested string.
        $this->fakeGit([
            '*status*' => Process::result("?? app/Models/Report.php\n"),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => '-bad', '--json' => true]);
        $output = Artisan::output();

        $braceAt = strpos($output, '{');
        $this->assertIsInt($braceAt);
        $document = json_decode(substr($output, $braceAt), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(2, $exitCode);
        $this->assertIsArray($document);
        $this->assertFalse($document['determinable']);
        $this->assertSame('-bad', $document['base']);

        $reasons = $document['reasons'] ?? null;
        $this->assertIsArray($reasons);
        $this->assertCount(1, $reasons);
        $reason = $reasons[0] ?? null;
        $this->assertIsString($reason);
        $this->assertStringContainsString('may not start with', $reason);
    }

    #[Test]
    public function affected_tests_plain_exits_undetermined_with_an_untracked_file_present(): void
    {
        // An untracked file is invisible to every diff form, so the selection can never vouch for
        // completeness — this is the blocker finding: exit 2 (undetermined), not a silently narrowed
        // determinable selection. --plain stdout must still carry nothing (no test paths at all).
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            // base_path() modelled as the repo root: empty prefix, so the `app/`-relative status path
            // below is matched as-is (no monorepo re-rooting). See GitProjectPaths.
            '*rev-parse*' => Process::result(),
            '*diff*' => Process::result(''),
            '*status*' => Process::result("?? app/Models/Report.php\n"),
        ]);

        $this->withoutMockingConsoleOutput();
        $output = new SplitConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--plain' => true], $output);
        $errors = $output->fetchError();

        $this->assertSame(2, $exitCode);
        // An undetermined selection prints no test path, so --plain's own stdout stays exactly empty.
        $this->assertSame('', $output->fetch());
        $this->assertStringStartsWith(
            'Note: 1 untracked file(s) are invisible to `git diff` and were not analysed: app/Models/Report.php',
            $errors,
        );
    }

    #[Test]
    public function detect_changes_names_the_changed_files_no_lane_analysed(): void
    {
        // The whole diff is out of scope, so the report is `No changed PHP files under app/` — true
        // of the analyser, and read as "no impact" by anyone who just changed a stylesheet and a
        // deploy config. The note is the difference between "nothing to review" and "not looked at".
        $file = static fn (string $path): string => "diff --git a/{$path} b/{$path}\n--- a/{$path}\n+++ b/{$path}\n@@ -0,0 +1,1 @@\n+x\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*rev-parse*' => Process::result(),
            '*diff*' => Process::result($file('resources/sass/app.scss') . $file('vapor.yml')),
            '*status*' => Process::result(''),
        ]);

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:detect-changes', ['--base' => 'some-base']);
        $output = Artisan::output();

        $this->assertStringContainsString('2 changed file(s) are outside the analysed scope', $output);
        $this->assertStringContainsString('resources/sass/app.scss, vapor.yml', $output);
        // The report itself is unchanged — the note is stderr, beside it, never instead of it.
        $this->assertStringContainsString('No changed PHP files under app/', $output);
    }

    #[Test]
    public function affected_tests_fails_closed_on_an_untracked_file_whose_path_git_quotes(): void
    {
        // git status --porcelain double-quotes any path with a space, independent of
        // core.quotepath. If the quoting isn't undone, the root-prefix check misses the
        // file and the fail-closed silently doesn't fire — the exact under-selection bug.
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*rev-parse*' => Process::result(),
            '*diff*' => Process::result(''),
            '*status*' => Process::result("?? \"resources/views/my page.blade.php\"\n"),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--plain' => true]);
        $output = Artisan::output();

        $this->assertSame(2, $exitCode);
        $this->assertStringContainsString('untracked file(s)', $output);
        $this->assertStringContainsString('resources/views/my page.blade.php', $output);
        $this->assertStringNotContainsString('"resources/views', $output); // the leading quote was stripped
    }

    #[Test]
    public function affected_tests_plain_exits_undetermined_when_a_tracked_change_has_an_untracked_sibling(): void
    {
        // The exact regression this fixes: a tracked change under app/ ALONGSIDE a brand-new,
        // un-`git add`-ed file must not silently narrow the selection to just the tracked change —
        // the untracked file's own surface is invisible to `git diff`, so the whole selection is
        // undetermined, not "determinable but partial".
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            // base_path() modelled as the repo root: empty prefix, so the `app/`-relative status path
            // below is matched as-is (no monorepo re-rooting). See GitProjectPaths.
            '*rev-parse*' => Process::result(),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
            '*status*' => Process::result("?? app/Jobs/Foo.php\n"),
        ]);

        $this->withoutMockingConsoleOutput();
        $output = new SplitConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--plain' => true], $output);

        $this->assertSame(2, $exitCode);
        $this->assertSame('', $output->fetch());
        $this->assertStringStartsWith(
            'Note: 1 untracked file(s) are invisible to `git diff` and were not analysed: app/Jobs/Foo.php',
            $output->fetchError(),
        );
    }

    /**
     * @return array{0: string, 1: string} the project-relative path, and the source written there
     */
    private function writeUntrackedMigration(): array
    {
        $file = 'database/migrations/2026_08_22_000000_drop_subtitle.php';
        @mkdir(base_path('database/migrations'), 0777, true);
        file_put_contents(base_path($file), <<<'PHP'
            <?php

            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Database\Schema\Blueprint;
            use Illuminate\Support\Facades\Schema;

            return new class extends Migration
            {
                public function up(): void
                {
                    Schema::table('posts', function (Blueprint $table): void {
                        $table->dropColumn('subtitle');
                    });
                }
            };
            PHP);

        return [$file, base_path($file)];
    }

    #[Test]
    public function a_dropped_column_names_the_model_that_still_lists_it(): void
    {
        // The destructive half says the column is gone; this says who has not been told.
        [$file, $absolute] = $this->writeUntrackedMigration();
        @mkdir(base_path('app/Models'), 0777, true);
        $model = base_path('app/Models/Post.php');
        file_put_contents($model, <<<'PHP'
            <?php declare(strict_types=1);

            namespace App\Models;

            use Illuminate\Database\Eloquent\Model;

            final class Post extends Model
            {
                protected $fillable = ['title', 'subtitle'];
            }
            PHP);

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*rev-parse*' => Process::result(),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result(''),
            '*status*' => Process::result("?? {$file}\n"),
        ]);

        $this->withoutMockingConsoleOutput();

        try {
            Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--no-cache' => true]);
            $output = Artisan::output();
        } finally {
            File::delete($absolute);
            File::delete($model);
        }

        $this->assertStringContainsString('still named by', $output);
        $this->assertStringContainsString('fillable', $output);
    }

    #[Test]
    public function detect_changes_analyses_an_untracked_migration_instead_of_only_naming_it(): void
    {
        // Every other watched root holds files that are normally EDITED, so a diff sees them. A
        // migration is normally a brand-new file, which left this lane silent locally at exactly the
        // moment the migration is newest — the pre-commit check on the one just written.
        [$file, $absolute] = $this->writeUntrackedMigration();

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*rev-parse*' => Process::result(),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result(''),
            '*status*' => Process::result("?? {$file}\n"),
        ]);

        $this->withoutMockingConsoleOutput();

        try {
            Artisan::call('richter:detect-changes', ['--base' => 'some-base']);
            $output = Artisan::output();
        } finally {
            File::delete($absolute);
        }

        $this->assertStringContainsString('tier 2 migration', $output);
        $this->assertStringContainsString('subtitle', $output);
        // And it must not also be named as unanalysed: that sentence would report a gap now closed.
        $this->assertStringNotContainsString('were not analysed', $output);
    }

    #[Test]
    public function an_untracked_migration_is_not_analysed_against_an_explicit_head(): void
    {
        // `--head` names a COMMITTED tree, which a file that was never `git add`-ed cannot be part of.
        // Folding it in would report a hazard the named tree does not carry.
        [$file, $absolute] = $this->writeUntrackedMigration();

        // `git show` RESOLVES here, returning the migration's own source. Without that, dropping the
        // HEAD-mode guard would still raise no hazard — the read would simply fail — and this test
        // would pass while proving nothing.
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            // `--show-prefix` first and empty: a non-empty prefix would re-root the status path and
            // drop the file before the guard under test is ever consulted.
            '*show-prefix*' => Process::result(),
            '*rev-parse*' => Process::result("some-head\n"),
            '*show*' => Process::result((string) file_get_contents($absolute)),
            '*diff*' => Process::result(''),
            '*status*' => Process::result("?? {$file}\n"),
        ]);

        $this->withoutMockingConsoleOutput();

        try {
            Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--head' => 'some-head']);
            $output = Artisan::output();
        } finally {
            File::delete($absolute);
        }

        $this->assertStringNotContainsString('tier 2 migration', $output);
    }

    #[Test]
    public function affected_tests_json_reports_determinable_false_when_an_untracked_relevant_file_is_present(): void
    {
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            // base_path() modelled as the repo root: empty prefix, so the `app/`-relative status path
            // below is matched as-is (no monorepo re-rooting). See GitProjectPaths.
            '*rev-parse*' => Process::result(),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
            '*status*' => Process::result("?? app/Jobs/Foo.php\n"),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--json' => true]);
        $output = Artisan::output();

        // The stderr warning writes first, --json to stdout; decode the report from the first '{'
        // onward, same pattern as the detect-changes untracked-file JSON test above.
        $decoded = json_decode(substr($output, (int) strpos($output, '{')), associative: true);

        $this->assertSame(2, $exitCode);
        $this->assertIsArray($decoded);
        $this->assertFalse($decoded['determinable']);
        $this->assertSame([], $decoded['tests']);
        $this->assertIsArray($decoded['reasons']);
        $reason = $decoded['reasons'][0];
        $this->assertIsString($reason);
        $this->assertStringContainsString('app/Jobs/Foo.php', $reason);
        $this->assertStringContainsString('git add', $reason);
    }

    #[Test]
    public function affected_tests_with_no_untracked_files_still_returns_its_normal_determinable_selection(): void
    {
        // Regression guard: a diff with no untracked relevant files must be unaffected by the new
        // undetermined path — the pre-existing determinable-empty-diff contract still holds.
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            // base_path() modelled as the repo root: empty prefix. README.notes is filtered by the
            // root allowlist (not under app/), not by re-rooting. See GitProjectPaths.
            '*rev-parse*' => Process::result(),
            '*diff*' => Process::result(''),
            '*status*' => Process::result("?? README.notes\n"),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--json' => true]);
        $decoded = json_decode(Artisan::output(), associative: true);

        $this->assertSame(0, $exitCode);
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['determinable']);
        $this->assertSame([], $decoded['tests']);
    }

    #[Test]
    public function detect_changes_json_still_warns_and_continues_with_an_untracked_file_present(): void
    {
        // Regression guard: detect-changes is advisory and must keep its warn-and-continue
        // behaviour unchanged — only affected-tests forces undetermined on an untracked file.
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            // base_path() modelled as the repo root: empty prefix, so the `app/`-relative status path
            // below is matched as-is (no monorepo re-rooting). See GitProjectPaths.
            '*rev-parse*' => Process::result(),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
            '*status*' => Process::result("?? app/Models/Report.php\n"),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'some-base']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('untracked file(s)', $output);
        $this->assertStringContainsString('app/Models/Report.php', $output);
        $this->assertStringContainsString('Changed files:', $output);
        $this->assertStringContainsString('Risk:', $output);
    }

    #[Test]
    public function affected_tests_plain_prints_nothing_and_exits_2_when_undeterminable(): void
    {
        // Faked plumbing where `git show` fails → the changed file reads UNRESOLVED → the selection
        // cannot be determined. Plain mode must keep stdout empty so command substitution degrades
        // to the full suite, and the exit code must say why nothing was printed.
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        $output = new SplitConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--plain' => true], $output);

        $this->assertSame(2, $exitCode);
        $this->assertSame('', $output->fetch());
        // The reasons go to stderr, one per line, so a wrapper can show them without a second run.
        $errors = explode("\n", trim($output->fetchError()));
        $this->assertNotSame([''], $errors);

        foreach ($errors as $error) {
            $this->assertStringStartsWith('! ', $error);
        }

        $this->assertStringContainsString('UNRESOLVED', implode("\n", $errors));
    }

    #[Test]
    public function affected_tests_plain_writes_a_reason_with_line_breaks_on_one_line(): void
    {
        $this->fakeGit(['*merge-base*' => Process::result('', "fatal: Not a valid object name bad-ref\nhint: fetch it first\n", 128)]);
        $this->withoutMockingConsoleOutput();
        $output = new SplitConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'bad-ref', '--plain' => true], $output);

        $this->assertSame(2, $exitCode);

        $this->assertMatchesRegularExpression('/^! [^\r\n]*bad-ref[^\r\n]*hint: fetch it first\R\z/', $output->fetchError());
    }

    #[Test]
    public function affected_tests_plain_keeps_a_single_stream_output_empty_when_undeterminable(): void
    {
        // Artisan::call() writes both streams into one buffer. A reason there would reach the test
        // runner as a file argument, so it is left out.
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--plain' => true]);

        $this->assertSame(2, $exitCode);
        $this->assertSame('', trim(Artisan::output()));
    }

    #[Test]
    public function affected_tests_plain_writes_nothing_to_stderr_when_determinable(): void
    {
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*rev-parse*' => Process::result(),
            '*diff*' => Process::result(''),
            '*status*' => Process::result(''),
        ]);

        $this->withoutMockingConsoleOutput();
        $output = new SplitConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--plain' => true], $output);

        $this->assertSame(0, $exitCode);
        $this->assertSame('', $output->fetchError());
    }

    #[Test]
    public function affected_tests_json_reports_the_undeterminable_reasons(): void
    {
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--json' => true]);
        $decoded = json_decode(Artisan::output(), associative: true);

        $this->assertSame(2, $exitCode);
        $this->assertIsArray($decoded);
        $this->assertFalse($decoded['determinable']);
        $this->assertIsArray($decoded['reasons']);
        $this->assertStringContainsString('UNRESOLVED', json_encode($decoded['reasons'], JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function affected_tests_text_mode_names_the_reasons_and_exits_2(): void
    {
        $this->fakeUnknownBase('this-ref-does-not-exist-zzz');
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--base' => 'this-ref-does-not-exist-zzz']);
        $output = Artisan::output();

        $this->assertSame(2, $exitCode);
        $this->assertStringContainsString('run the full suite', $output);
        $this->assertStringContainsString('this-ref-does-not-exist-zzz', $output);
    }

    #[Test]
    public function affected_tests_rejects_json_combined_with_plain_as_a_json_error(): void
    {
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:affected-tests', ['--json' => true, '--plain' => true]);
        $decoded = json_decode(Artisan::output(), associative: true);

        $this->assertSame(1, $exitCode);
        $this->assertIsArray($decoded);
        $this->assertIsString($decoded['error']);
        $this->assertStringContainsString('mutually exclusive', $decoded['error']);
    }

    #[Test]
    public function benchmark_fails_a_case_whose_diff_cannot_be_resolved(): void
    {
        config()->set('richter.benchmark_cases', [self::benchmarkCase()]);

        // The merge base resolves, so the failure under test is the diff's. A merge base that fails
        // prints the same `git diff against` prefix and would pass this test for the wrong reason.
        $this->fakeGit([
            '*cat-file*' => Process::result(),
            '*merge-base*' => Process::result("base123\n"),
            '*diff*' => Process::result(errorOutput: 'boom', exitCode: 1),
        ]);

        $this->runArtisan('richter:benchmark')
            ->expectsOutputToContain("FAIL — git diff against 'abc1234^' failed: boom")
            ->expectsOutputToContain('Score: 0 passed, 1 failed of 1 fixtures.')
            ->assertFailed();
    }

    #[Test]
    public function benchmark_passes_a_signal_case_end_to_end(): void
    {
        // The full pass chain — config → commit check → historical diff → member resolution →
        // graph walk → PASS — is exercised nowhere else: benchmark_cases ships empty and the other
        // benchmark tests cover only the warn/skip/fail branches.
        config()->set('richter.benchmark_cases', [self::benchmarkCase()]);

        $this->fakeBenchmarkReplayReachingRoutes();

        $this->runArtisan('richter:benchmark')
            ->expectsOutputToContain('PASS')
            ->expectsOutputToContain('Score: 1 passed, 0 failed of 1 fixtures.')
            ->assertSuccessful();
    }

    #[Test]
    public function benchmark_passes_a_control_case_within_its_risk_cap(): void
    {
        // The replayed change reaches route entry points (MEDIUM risk); a control capped at high
        // tolerates that, and its resolved seed also clears the fixture-drift guard.
        config()->set('richter.benchmark_cases', [self::benchmarkCase(expectSignal: false, maxRisk: 'high')]);

        $this->fakeBenchmarkReplayReachingRoutes();

        $this->runArtisan('richter:benchmark')
            ->expectsOutputToContain('PASS')
            ->expectsOutputToContain('Score: 1 passed, 0 failed of 1 fixtures.')
            ->assertSuccessful();
    }

    #[Test]
    public function benchmark_fails_a_control_case_that_exceeds_its_risk_cap(): void
    {
        // Same replay, cap lowered to low: the two reached route entry points rate MEDIUM, so the
        // over-reporting cap must trip — a control flipping green→red is detectable in CI.
        config()->set('richter.benchmark_cases', [self::benchmarkCase(expectSignal: false, maxRisk: 'low')]);

        $this->fakeBenchmarkReplayReachingRoutes();

        $this->runArtisan('richter:benchmark')
            ->expectsOutputToContain('FAIL — risk medium exceeds the expected maximum of low')
            ->expectsOutputToContain('Score: 0 passed, 1 failed of 1 fixtures.')
            ->assertFailed();
    }

    #[Test]
    public function benchmark_add_rejects_an_option_shaped_commit(): void
    {
        Process::fake();

        $this->runArtisan('richter:benchmark:add', ['fix-commit' => '--upload-pack=x'])
            ->expectsOutputToContain('may not start with')
            ->assertFailed();
    }

    #[Test]
    public function benchmark_add_keeps_the_stanza_exact_under_a_rebound_console_writer(): void
    {
        // The stanza is pasted into a config file by hand, so its bytes are the deliverable. A host
        // package that rewrites console output would change what the user copies: the double space in
        // this commit subject reaches `bug_class`, and a cleaner collapsing whitespace runs would hand
        // them a value they did not ask for. {@see WritesDocuments}
        $this->fakeBenchmarkReplayReachingRoutes(['*log*' => Process::result("PROJ-42 Fix  duplicated post reviews\n")]);
        $this->installPaoLikeCleaner();

        Artisan::call('richter:benchmark:add', ['fix-commit' => 'abc1234']);
        $output = Artisan::output();

        $this->assertStringContainsString("'bug_class' => 'PROJ-42 Fix  duplicated post reviews'", $output);
        // And the fixed indentation the pasted block relies on.
        $this->assertStringContainsString("        'key' => 'PROJ-42',", $output);
    }

    #[Test]
    public function benchmark_add_reports_an_unavailable_commit(): void
    {
        $this->fakeGit(['*cat-file*' => Process::result(exitCode: 1)]);

        $this->runArtisan('richter:benchmark:add', ['fix-commit' => 'abc1234'])
            ->expectsOutputToContain('is not available')
            ->assertFailed();
    }

    #[Test]
    public function benchmark_add_scaffolds_a_signal_case_from_a_replayed_fix(): void
    {
        $this->fakeBenchmarkReplayReachingRoutes(['*log*' => Process::result("PROJ-42 Fix duplicated post reviews\n")]);

        $this->runArtisan('richter:benchmark:add', ['fix-commit' => 'abc1234'])
            ->expectsOutputToContain("'key' => 'PROJ-42'")
            ->expectsOutputToContain("'fix_commit' => 'abc1234'")
            ->expectsOutputToContain("'bug_class' => 'PROJ-42 Fix duplicated post reviews'")
            ->expectsOutputToContain("'expect_signal' => true")
            ->expectsOutputToContain("'max_risk' => 'high'")
            ->expectsOutputToContain('Would currently PASS')
            ->assertSuccessful();
    }

    #[Test]
    public function benchmark_add_scaffolds_a_control_case_capped_at_the_replayed_risk(): void
    {
        $this->fakeBenchmarkReplayReachingRoutes(['*log*' => Process::result("PROJ-42 Fix duplicated post reviews\n")]);

        $this->runArtisan('richter:benchmark:add', ['fix-commit' => 'abc1234', '--control' => true])
            ->expectsOutputToContain("'expect_signal' => false")
            ->expectsOutputToContain("'max_risk' => 'medium'")
            ->assertSuccessful();
    }

    #[Test]
    public function benchmark_add_refuses_a_control_for_a_change_that_already_reports_high(): void
    {
        // High is the ceiling of the risk enum, so a control capped there can never fail. Scaffolding
        // one hands back a case that looks like coverage and asserts nothing — and the person running
        // this is usually triaging a control that just went red, where pasting the green no-op is the
        // tempting move.
        $this->fakeBenchmarkReplayReachingHighRisk();

        $this->runArtisan('richter:benchmark:add', ['fix-commit' => 'abc1234', '--control' => true])
            ->expectsOutputToContain('Refusing to scaffold a control')
            ->doesntExpectOutputToContain("'max_risk' => 'high'")
            ->assertFailed();
    }

    #[Test]
    public function benchmark_add_still_scaffolds_the_same_high_change_as_a_signal(): void
    {
        // The refusal is about the control's cap, not about the commit: dropping --control asks a
        // question High can answer, so the same replay must still produce a stanza.
        $this->fakeBenchmarkReplayReachingHighRisk();

        $this->runArtisan('richter:benchmark:add', ['fix-commit' => 'abc1234'])
            ->expectsOutputToContain("'expect_signal' => true")
            ->assertSuccessful();
    }

    #[Test]
    public function benchmark_add_falls_back_to_the_short_sha_key_when_the_subject_has_no_ticket(): void
    {
        $this->fakeBenchmarkReplayReachingRoutes([
            '*log*' => Process::result("Fix duplicated post reviews\n"),
            '*rev-parse*' => Process::result("abc1234\n"),
        ]);

        $this->runArtisan('richter:benchmark:add', ['fix-commit' => 'deadbee'])
            ->expectsOutputToContain("'key' => 'abc1234'")
            ->assertSuccessful();
    }

    #[Test]
    public function benchmark_add_honors_an_explicit_key_option(): void
    {
        // The subject carries a derivable ticket id, so this proves --key wins over derivation.
        $this->fakeBenchmarkReplayReachingRoutes(['*log*' => Process::result("PROJ-42 Fix duplicated post reviews\n")]);

        $this->runArtisan('richter:benchmark:add', ['fix-commit' => 'abc1234', '--key' => 'CUSTOM-7'])
            ->expectsOutputToContain("'key' => 'CUSTOM-7'")
            ->assertSuccessful();
    }

    #[Test]
    public function benchmark_add_escapes_quotes_and_backslashes_in_the_stanza(): void
    {
        // An apostrophe in a commit subject is completely ordinary ("Fix user's dashboard");
        // this pins the one code path that keeps the printed stanza syntactically valid PHP.
        $this->fakeBenchmarkReplayReachingRoutes(['*log*' => Process::result("Fix user's dash\\board rendering\n")]);

        $this->runArtisan('richter:benchmark:add', ['fix-commit' => 'abc1234', '--key' => "O'Brien-7"])
            ->expectsOutputToContain('\'key\' => \'O\\\'Brien-7\'')
            ->expectsOutputToContain('\'bug_class\' => \'Fix user\\\'s dash\\\\board rendering\'')
            ->assertSuccessful();
    }

    #[Test]
    public function benchmark_add_stanza_is_valid_php_for_awkward_subjects(): void
    {
        // Same fixture as the test above, but pins the exact printed lines — indentation and
        // trailing comma included — rather than round-tripping the stanza through eval(), which
        // spaze/phpstan-disallowed-calls forbids in this codebase.
        $this->fakeBenchmarkReplayReachingRoutes(['*log*' => Process::result("Fix user's dash\\board rendering\n")]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:benchmark:add', ['fix-commit' => 'abc1234', '--key' => "O'Brien-7"]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('        \'key\' => \'O\\\'Brien-7\',', $output);
        $this->assertStringContainsString("        'fix_commit' => 'abc1234',", $output);
        $this->assertStringContainsString('        \'bug_class\' => \'Fix user\\\'s dash\\\\board rendering\',', $output);
    }

    #[Test]
    public function benchmark_add_prints_the_expect_finding_line_when_supplied(): void
    {
        $this->fakeBenchmarkReplayReachingRoutes(['*log*' => Process::result("PROJ-42 Fix duplicated post reviews\n")]);

        // The replay's findings never actually contain "layout", so the case would currently FAIL —
        // the stanza is still printed for the operator to paste in, unconditionally.
        $this->runArtisan('richter:benchmark:add', ['fix-commit' => 'abc1234', '--expect-finding' => 'layout'])
            ->expectsOutputToContain("'expect_finding' => 'layout'")
            ->assertFailed();
    }

    #[Test]
    public function benchmark_add_omits_the_expect_finding_line_when_not_supplied(): void
    {
        $this->fakeBenchmarkReplayReachingRoutes(['*log*' => Process::result("PROJ-42 Fix duplicated post reviews\n")]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:benchmark:add', ['fix-commit' => 'abc1234']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringNotContainsString("'expect_finding'", $output);
    }

    #[Test]
    public function benchmark_add_fails_when_the_commit_changes_no_app_php(): void
    {
        $this->fakeGit([
            '*cat-file*' => Process::result(),
            '*log*' => Process::result("subject\n"),
            '*merge-base*' => Process::result("base123\n"),
            '*diff*' => Process::result(''),
        ]);

        $this->runArtisan('richter:benchmark:add', ['fix-commit' => 'abc1234'])
            ->expectsOutputToContain('would never exercise')
            ->assertFailed();
    }

    #[Test]
    public function impact_json_emits_parseable_json_with_empty_arrays_for_a_no_match_symbol(): void
    {
        // No progress line pollutes stdout in JSON mode, so the whole buffer must decode.
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:impact', ['symbol' => 'Zzz\\Nonexistent\\Symbol', '--json' => true]);
        $decoded = json_decode(Artisan::output(), associative: true);

        $this->assertSame(0, $exitCode);
        $this->assertIsArray($decoded);
        $this->assertSame('Zzz\\Nonexistent\\Symbol', $decoded['target']);
        $this->assertSame([], $decoded['callers']);
        $this->assertSame([], $decoded['dependencies']);
    }

    #[Test]
    public function detect_changes_json_emits_the_canonical_empty_object_on_an_empty_diff(): void
    {
        $this->fakeEmptyDiff();
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'HEAD', '--json' => true]);
        $decoded = json_decode(Artisan::output(), associative: true);

        $this->assertSame(0, $exitCode);
        $this->assertIsArray($decoded);
        $this->assertSame('HEAD', $decoded['base']);
        $this->assertSame('low', $decoded['risk']);
        $this->assertSame([], $decoded['changed']);
        $this->assertFalse($decoded['unresolved']);
        // The blast-radius summary only — never the raw walk internals.
        $this->assertArrayNotHasKey('callers', $decoded);
    }

    #[Test]
    public function detect_changes_json_reports_an_option_injection_ref_as_json_not_a_stack_trace(): void
    {
        $this->fakeGit([]);
        // baseRef() throws before the command's happy path; JSON mode must still emit one parseable
        // document (advisory exit 0 with no gate flag), never a leaked framework exception.
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => '--upload-pack=evil', '--json' => true]);
        $output = Artisan::output();
        $decoded = json_decode($output, associative: true);

        $this->assertSame(0, $exitCode);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('error', $decoded);
        $this->assertStringNotContainsStringIgnoringCase('InvalidArgumentException', $output);
    }

    #[Test]
    public function detect_changes_fails_on_an_invalid_fail_on_value(): void
    {
        $this->runArtisan('richter:detect-changes', ['--fail-on' => 'bogus'])
            ->expectsOutputToContain('Invalid --fail-on value')
            ->assertFailed();
    }

    #[Test]
    public function detect_changes_json_reports_an_invalid_fail_on_value_as_error(): void
    {
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--fail-on' => 'bogus', '--json' => true]);
        $decoded = json_decode(Artisan::output(), associative: true);

        $this->assertSame(1, $exitCode);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('error', $decoded);
    }

    #[Test]
    public function detect_changes_fails_on_an_explicitly_empty_fail_on_value(): void
    {
        // A gating flag fails closed: `--fail-on=` (e.g. an unset CI variable) is a usage error, not
        // a silently disabled gate.
        $this->runArtisan('richter:detect-changes', ['--fail-on' => ''])
            ->expectsOutputToContain('Invalid --fail-on value')
            ->assertFailed();
    }

    #[Test]
    public function detect_changes_fails_on_a_valueless_fail_on_flag(): void
    {
        // Bare `--fail-on` (present but no value) must fail closed, not silently run ungated.
        $this->runArtisan('richter:detect-changes', ['--fail-on' => null])
            ->expectsOutputToContain('requires a value')
            ->assertFailed();
    }

    #[Test]
    public function detect_changes_fails_on_a_broken_base_ref_under_a_gate(): void
    {
        $this->fakeUnknownBase('this-ref-does-not-exist-zzz');
        // Advisory would exit 0 (see detect_changes_warns_on_a_broken_base_ref); a gate flips it: a
        // diff that can't be assessed must not read as "pass".
        $this->runArtisan('richter:detect-changes', ['--base' => 'this-ref-does-not-exist-zzz', '--fail-on' => 'low'])
            ->expectsOutputToContain("git diff against 'this-ref-does-not-exist-zzz' failed")
            ->assertFailed();
    }

    #[Test]
    public function detect_changes_passes_the_gate_on_an_empty_diff(): void
    {
        $this->fakeEmptyDiff();
        // An empty diff always passes: --fail-on=low must not trip on zero changes (low >= low).
        $this->runArtisan('richter:detect-changes', ['--base' => 'HEAD', '--fail-on' => 'low'])
            ->assertSuccessful();
    }

    #[Test]
    public function detect_changes_json_empty_diff_gate_reports_not_tripped(): void
    {
        $this->fakeEmptyDiff();
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'HEAD', '--json' => true, '--fail-on' => 'high']);
        $decoded = json_decode(Artisan::output(), associative: true);

        $this->assertSame(0, $exitCode);
        $this->assertIsArray($decoded);
        $gate = $decoded['gate'];
        $this->assertIsArray($gate);
        $this->assertFalse($gate['tripped']);
    }

    #[Test]
    public function detect_changes_fails_the_unresolved_gate_end_to_end(): void
    {
        // Faked plumbing where `git show` fails → the changed file reads UNRESOLVED. With
        // --fail-on-unresolved that trips the gate and fails the build.
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--fail-on-unresolved' => true]);
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Gate: FAIL', $output);
        $this->assertStringContainsString('UNRESOLVED', $output);
    }

    #[Test]
    public function detect_changes_fails_the_hazard_gate_end_to_end(): void
    {
        // A guard the head side no longer runs. `--fail-on-hazard` blocks on the hazard alone, with
        // no `--fail-on` in sight: gating a removed guard and gating a missing test are different
        // policies, so each gets its own flag.
        $this->fakeGuardRemovalDiff();

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--fail-on-hazard' => '3']);
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Gate: FAIL', $output);
        $this->assertStringContainsString('tier 3 or above', $output);
        $this->assertStringContainsString('Hazards (', $output);
    }

    #[Test]
    public function the_hazard_gate_passes_when_no_hazard_reaches_its_tier(): void
    {
        $this->fakeGuardRemovalDiff();

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--no-hazards' => true, '--fail-on-hazard' => '3']);

        $this->assertSame(0, $exitCode);
    }

    #[Test]
    public function the_gate_payload_names_the_hazard_policy_it_was_configured_with(): void
    {
        // A run gated solely by --fail-on-hazard would otherwise describe itself as ungated, and on an
        // empty diff — where the gate is never evaluated and `reasons` is empty — the payload is all a
        // consumer has to read the policy from.
        $this->fakeGuardRemovalDiff();

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--json' => true, '--fail-on-hazard' => '2']);
        $payload = json_decode(Artisan::output(), true);

        $this->assertIsArray($payload);
        $this->assertIsArray($payload['gate']);
        $this->assertSame(2, $payload['gate']['failOnHazard']);
        $this->assertNull($payload['gate']['failOn']);
        $this->assertTrue($payload['gate']['tripped']);
    }

    #[Test]
    public function an_invalid_fail_on_hazard_value_is_a_usage_error(): void
    {
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--fail-on-hazard' => 'bogus']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Invalid --fail-on-hazard value', Artisan::output());
    }

    /**
     * A diff whose head side drops the ability check its base side ran — the smallest end-to-end
     * tier-3 hazard.
     *
     * The head side is read from the FILESYSTEM, not from git (`ChangedSymbols::headSource()` special
     * cases `HEAD`), so this points the app at the fixture project and derives the base by adding a
     * guard to the real file on disk. Faking only `git show` would leave head empty, which is a
     * deletion — a different comparison entirely.
     */
    private function fakeGuardRemovalDiff(): void
    {
        $app = $this->app;
        $this->assertInstanceOf(Application::class, $app);
        $app->setBasePath(self::fixtureProjectPath());

        $file = 'app/Http/Controllers/Post/ReviewController.php';
        $head = (string) file_get_contents(self::fixtureProjectPath() . '/' . $file);
        $base = str_replace(
            '        $post->load([Post::REVIEWS]);',
            "        \$this->authorize('view', \$post);\n\n        \$post->load([Post::REVIEWS]);",
            $head,
        );
        $this->assertNotSame($head, $base);

        $line = array_search('        $post->load([Post::REVIEWS]);', explode("\n", $head), true);
        $this->assertIsInt($line);
        ++$line;

        $diff = "diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n"
            . "@@ -{$line},2 +{$line},1 @@\n"
            . "-        \$this->authorize('view', \$post);\n"
            . "-\n"
            . "+        \$post->load([Post::REVIEWS]);\n";

        $this->fakeGit([
            '*cat-file*' => Process::result(),
            '*merge-base*' => Process::result("abc123\n"),
            '*diff*' => Process::result($diff),
            '*show*' => Process::result($base),
        ]);
    }

    #[Test]
    public function detect_changes_json_gate_object_reports_a_trip(): void
    {
        $diff = "diff --git a/app/Models/User.php b/app/Models/User.php\n--- a/app/Models/User.php\n+++ b/app/Models/User.php\n@@ -0,0 +1,1 @@\n+    public function added(): void {}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
        ]);

        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('richter:detect-changes', ['--base' => 'some-base', '--json' => true, '--fail-on-unresolved' => true]);
        $decoded = json_decode(Artisan::output(), associative: true);

        $this->assertSame(1, $exitCode);
        $this->assertIsArray($decoded);
        $gate = $decoded['gate'];
        $this->assertIsArray($gate);
        $this->assertTrue($gate['tripped']);
    }

    /**
     * Narrows testbench's `artisan()` union return — a string command always yields a PendingCommand.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function runArtisan(string $command, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($command, $parameters);

        $this->assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }

    /** @return array{key: string, fix_commit: string, bug_class: string, expect_signal: bool, max_risk: string} */
    private function benchmarkCase(bool $expectSignal = true, string $maxRisk = 'high'): array
    {
        return [
            'key' => 'CASE-1',
            'fix_commit' => 'abc1234',
            'bug_class' => 'background-job change',
            'expect_signal' => $expectSignal,
            'max_risk' => $maxRisk,
        ];
    }

    /**
     * Points the graph at the fixture project and fakes the four git calls a benchmark replay makes,
     * so the configured case replays a modification inside ReviewController::show() — a member the
     * fixture graph resolves and walks up to its two routes (see CodeGraphBuilderTest). The testbench
     * skeleton's app/ is empty, so its graph could never resolve a seed, let alone reach an entry
     * point. Both `git show` sides return the real fixture source; the diff's line number is derived
     * from that exact source so the change lands inside the method's span, not at class level.
     *
     * @param  array<string, mixed>  $extraFakes  additional `Process::fake` patterns layered in ahead
     *   of the four replay patterns — kept in ONE `Process::fake` call, since repeated calls are an
     *   ordering trap.
     */
    /**
     * A replay whose changed symbol the fixture graph reaches widely enough to score HIGH — the
     * shape that makes a control's risk cap vacuous.
     */
    private function fakeBenchmarkReplayReachingHighRisk(): void
    {
        $app = $this->app;
        $this->assertInstanceOf(Application::class, $app);
        $app->setBasePath(self::fixtureProjectPath());

        $file = 'app/Http/Controllers/Post/ReviewController.php';
        $source = (string) file_get_contents(self::fixtureProjectPath() . '/' . $file);
        $changedLine = array_search('        return ReviewResource::make($post);', explode("\n", $source), true);
        $this->assertIsInt($changedLine);
        ++$changedLine;

        // HIGH comes from a HAZARD, not from breadth: the head side drops the ability check the base
        // side ran, which is a tier-3 `auth` hazard and therefore HIGH at every reach class. Breadth
        // cannot reach HIGH any more — it does not decide the level at all.
        $head = str_replace("        request()->user()?->can(PostPolicy::UPDATE, \$post);\n\n", '', $source);
        $this->assertNotSame($source, $head);

        $added = 'app/Http/Controllers/Post/DashboardSearchController.php';

        $diff = "diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n"
            . "@@ -{$changedLine},1 +{$changedLine},1 @@\n"
            . "-        return ReviewResource::make(\$post->withoutRelations());\n"
            . "+        return ReviewResource::make(\$post);\n"
            . "diff --git a/{$added} b/{$added}\n--- /dev/null\n+++ b/{$added}\n"
            . "@@ -0,0 +1,1 @@\n"
            . "+<?php declare(strict_types=1);\n";

        $this->fakeGit([
            '*cat-file*' => Process::result(),
            '*log*' => Process::result("Rework the post model\n"),
            // The subject names no ticket, so the stanza key falls back to the short sha.
            '*rev-parse*' => Process::result("abc1234\n"),
            '*merge-base*' => Process::result("base123\n"),
            '*diff*' => Process::result($diff),
            // Base and head must differ, or every hazard predicate — each of them a comparison —
            // has nothing to compare. Ordered ahead of the catch-all `*show*`, which is the head side.
            '*show*base123:*' => Process::result($source),
            '*show*' => Process::result($head),
        ]);
    }

    /**
     * A replay of a real member-level change in the fixture project that reaches a route entry
     * point. Both `git show` sides return the real fixture source; the diff's line number is derived
     * from that exact source so the change lands inside the method's span, not at class level.
     *
     * @param  array<string, mixed>  $extraFakes  additional `Process::fake` patterns layered in ahead
     *   of the four replay patterns — kept in ONE `Process::fake` call, since repeated calls are an
     *   ordering trap.
     */
    private function fakeBenchmarkReplayReachingRoutes(array $extraFakes = []): void
    {
        $app = $this->app;
        $this->assertInstanceOf(Application::class, $app);
        $app->setBasePath(self::fixtureProjectPath());

        $file = 'app/Http/Controllers/Post/ReviewController.php';
        $source = (string) file_get_contents(self::fixtureProjectPath() . '/' . $file);
        $changedLine = array_search('        return ReviewResource::make($post);', explode("\n", $source), true);
        $this->assertIsInt($changedLine);
        ++$changedLine; // explode() indexes from 0, diff hunk headers from 1.

        $diff = "diff --git a/{$file} b/{$file}\n"
            . "--- a/{$file}\n"
            . "+++ b/{$file}\n"
            . "@@ -{$changedLine},1 +{$changedLine},1 @@\n"
            . "-        return ReviewResource::make(\$post->withoutRelations());\n"
            . "+        return ReviewResource::make(\$post);\n";

        $this->fakeGit(array_merge($extraFakes, [
            '*cat-file*' => Process::result(),
            '*merge-base*' => Process::result("base123\n"),
            '*diff*' => Process::result($diff),
            '*show*' => Process::result($source),
        ]));
    }
}
