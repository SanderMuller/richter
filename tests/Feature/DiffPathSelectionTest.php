<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\FakesGit;
use SanderMuller\Richter\Tests\TestCase;

/**
 * `richter:affected-tests --diff-path=<path>`: the selection is built from the changed files under the
 * paths alone. A changed or untracked file outside them adds no test and no reason of its own.
 */
final class DiffPathSelectionTest extends TestCase
{
    use FakesGit;

    private const string CONTROLLER = 'app/Http/Controllers/Post/ReviewController.php';

    private const string SPEC = 'resources/js/specs/post.spec.ts';

    /** @var list<string> */
    private array $written = [];

    protected function tearDown(): void
    {
        foreach ($this->written as $file) {
            File::delete(base_path($file));
        }

        parent::tearDown();
    }

    #[Test]
    public function changed_files_outside_the_paths_add_no_test_and_no_reason(): void
    {
        app()->setBasePath(self::fixtureProjectPath());
        $testsDir = self::fixtureProjectPath() . '/tests';
        // The cleanup below removes this tree. Fail loudly rather than delete a real fixture dir if
        // one is ever added.
        $this->assertDirectoryDoesNotExist($testsDir);
        // It names the route alone, and routes/web.php is outside app/: the graph still reads it.
        $this->write('tests/Feature/ReviewControllerTest.php', "<?php\n\n\$this->get('/posts/1/reviews')->assertOk();\n");
        $this->write('tests/Feature/TouchedTest.php', "<?php\n");

        $withdrawing = ['config/services.php', 'database/migrations/2026_01_01_000000_add_flag_to_posts.php'];
        $outside = [...$withdrawing, 'tests/Feature/TouchedTest.php', self::SPEC];

        try {
            $this->fakeControllerDiff($outside);
            $whole = $this->select();

            $this->fakeControllerDiff($outside);
            $limited = $this->select(['--diff-path' => ['app']]);
        } finally {
            $this->deleteTree($testsDir);
        }

        $this->assertSame(2, $whole['exit'], 'the files outside app/ must withdraw the unlimited selection, or this test proves nothing');
        $this->assertContains('tests/Feature/TouchedTest.php', $whole['document']['tests']);
        $this->assertSame([self::SPEC], $whole['document']['frontendTests']);

        $this->assertSame(0, $limited['exit']);
        $this->assertTrue($limited['document']['determinable']);
        $this->assertSame([], $limited['document']['reasons']);
        $this->assertSame(['tests/Feature/ReviewControllerTest.php'], $limited['document']['tests']);
        $this->assertSame([], $limited['document']['frontendTests']);
        $this->assertSame([], $limited['document']['unreadFiles']);
    }

    #[Test]
    public function an_app_file_outside_the_paths_that_does_not_parse_still_withdraws_the_selection(): void
    {
        app()->setBasePath(self::fixtureProjectPath());
        $this->write('app/Models/Broken.php', "<?php\n\nnamespace App\\Models;\n\nclass Broken {\n");

        $this->fakeControllerDiff([]);
        $result = $this->select(['--diff-path' => ['app/Http']]);

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('could not be parsed', implode("\n", $result['document']['reasons']));
    }

    #[Test]
    public function an_untracked_file_outside_the_paths_does_not_withdraw_the_selection(): void
    {
        // A migration is the one untracked shape the diff reads from the working tree, so it has to
        // be filtered there as well as in the untracked-file guard.
        $migration = 'database/migrations/2026_01_01_000000_add_flag_to_posts.php';
        $this->write($migration, "<?php\n\nreturn new class {};\n");
        $status = "?? {$migration}\n?? routes/extra.php\n";

        $this->fakeEmptyDiff(['*status*' => Process::result($status)]);
        $this->assertSame(2, $this->select()['exit']);

        $this->fakeEmptyDiff(['*status*' => Process::result($status)]);
        $limited = $this->select(['--diff-path' => ['app']]);

        $this->assertSame(0, $limited['exit']);
        $this->assertSame([], $limited['document']['reasons']);
    }

    #[Test]
    public function an_untracked_file_under_the_paths_still_withdraws_the_selection(): void
    {
        $this->fakeEmptyDiff(['*status*' => Process::result("?? app/Models/Draft.php\n")]);

        $result = $this->select(['--diff-path' => ['app']]);

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('app/Models/Draft.php', $result['document']['reasons'][0]);
    }

    #[Test]
    public function an_untracked_directory_above_the_path_still_withdraws_the_selection(): void
    {
        $this->fakeEmptyDiff(['*status*' => Process::result("?? app/\n")]);

        $result = $this->select(['--diff-path' => ['app/Models']]);

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('untracked file(s)', $result['document']['reasons'][0]);
    }

    #[Test]
    public function an_untracked_file_in_an_unknown_layout_still_withdraws_the_selection(): void
    {
        // Without the prefix, `git status` paths stay relative to the repository root, so they cannot
        // be compared with a project-relative path.
        $this->fakeEmptyDiff([
            '*show-prefix*' => Process::result(errorOutput: 'fatal: not a git repository', exitCode: 128),
            '*status*' => Process::result("?? packages/web/app/Models/Draft.php\n"),
        ]);

        $this->assertSame(2, $this->select(['--diff-path' => ['app']])['exit']);
    }

    #[Test]
    public function each_path_keeps_the_files_under_it(): void
    {
        $this->fakeDiffOf(['config/services.php', 'routes/console.php']);
        $this->assertSame(0, $this->select(['--diff-path' => ['app']])['exit']);

        $this->fakeDiffOf(['config/services.php', 'routes/console.php']);
        $result = $this->select(['--diff-path' => ['app', 'config']]);

        $this->assertSame(2, $result['exit']);
        $this->assertSame(['config/services.php'], $result['document']['unreadFiles']);
    }

    #[Test]
    public function a_path_that_names_nothing_makes_the_selection_undetermined(): void
    {
        $this->fakeEmptyDiff();

        $result = $this->select(['--diff-path' => ['ap']]);

        $this->assertSame(2, $result['exit']);
        $this->assertFalse($result['document']['determinable']);
        $this->assertStringContainsString('Cannot limit the diff to "ap"', $result['document']['reasons'][0]);
    }

    #[Test]
    public function a_diff_path_with_no_value_makes_the_selection_undetermined(): void
    {
        $this->fakeEmptyDiff();

        $result = $this->select(['--diff-path' => ['app', null]]);

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('Cannot limit the diff to ""', $result['document']['reasons'][0]);
    }

    #[Test]
    public function explain_does_not_say_the_diff_left_a_file_it_changed_outside_the_paths_alone(): void
    {
        $this->write('tests/Feature/TouchedTest.php', "<?php\n");
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result("diff --git a/tests/Feature/TouchedTest.php b/tests/Feature/TouchedTest.php\n--- a/tests/Feature/TouchedTest.php\n+++ b/tests/Feature/TouchedTest.php\n@@ -1,1 +1,1 @@\n-old\n+new\n"),
        ]);
        $this->withoutMockingConsoleOutput();

        $exit = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--explain' => 'tests/Feature/TouchedTest.php', '--diff-path' => ['app']]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('tests/Feature/TouchedTest.php is NOT in the selection.', $output);
        $this->assertStringContainsString('no axis matched it: the diff under --diff-path did not change it', $output);
    }

    /** @param  list<string>  $files */
    private function fakeDiffOf(array $files): void
    {
        $diff = '';

        foreach ($files as $file) {
            $diff .= "diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n@@ -1,1 +1,1 @@\n-old\n+new\n";
        }

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
        ]);
    }

    /** @param  list<string>  $outside */
    private function fakeControllerDiff(array $outside): void
    {
        $file = self::CONTROLLER;
        $head = (string) file_get_contents(base_path($file));
        $base = str_replace('$post->load([Post::REVIEWS]);', '$post->loadMissing([Post::REVIEWS]);', $head);
        $this->assertNotSame($head, $base);

        $line = array_search('        $post->load([Post::REVIEWS]);', explode("\n", $head), true);
        $this->assertIsInt($line);
        ++$line;

        $diff = "diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n"
            . "@@ -{$line},1 +{$line},1 @@\n"
            . "-        \$post->loadMissing([Post::REVIEWS]);\n"
            . "+        \$post->load([Post::REVIEWS]);\n";

        foreach ($outside as $other) {
            $diff .= "diff --git a/{$other} b/{$other}\n--- a/{$other}\n+++ b/{$other}\n@@ -1,1 +1,1 @@\n-old\n+new\n";
        }

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*diff*' => Process::result($diff),
            '*show*' => static fn (PendingProcess $process): mixed => in_array("abc123:{$file}", (array) $process->command, true)
                ? Process::result($base)
                : Process::result(errorOutput: 'bad object', exitCode: 128),
        ]);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{exit: int, document: array{determinable: bool, reasons: list<string>, tests: list<string>, frontendTests: list<string>, unreadFiles: list<string>}}
     */
    private function select(array $options = []): array
    {
        $this->withoutMockingConsoleOutput();
        $exit = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--json' => true] + $options);
        $output = Artisan::output();
        $document = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($document);
        $this->assertIsBool($document['determinable'] ?? null);

        return ['exit' => $exit, 'document' => [
            'determinable' => $document['determinable'],
            'reasons' => $this->strings($document['reasons'] ?? null),
            'tests' => $this->strings($document['tests'] ?? null),
            'frontendTests' => $this->strings($document['frontendTests'] ?? null),
            'unreadFiles' => $this->strings($document['unreadFiles'] ?? null),
        ]];
    }

    /** @return list<string> */
    private function strings(mixed $value): array
    {
        $this->assertIsArray($value);

        return array_values(array_filter($value, is_string(...)));
    }

    private function write(string $file, string $source): void
    {
        File::ensureDirectoryExists(dirname(base_path($file)));
        File::put(base_path($file), $source);
        $this->written[] = $file;
    }
}
