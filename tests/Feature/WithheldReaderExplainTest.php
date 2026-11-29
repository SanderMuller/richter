<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\FakesGit;
use SanderMuller\Richter\Tests\TestCase;

/**
 * `--explain` for a test that an application file reading a changed fixture would select, when
 * another file that names the fixture withdraws the selection. The application file is analysed
 * as changed only when the selection holds, so before, the test got "no axis matched it".
 */
final class WithheldReaderExplainTest extends TestCase
{
    use FakesGit;

    private const string FIXTURE = 'tests/Fixtures/data/catalog.json';

    private const string READER = 'app/Support/CatalogReader.php';

    private const string BLOCKER = 'config/catalog.php';

    private const string READER_TEST = 'tests/Feature/CatalogReaderTest.php';

    /** @var list<string> absolute paths */
    private array $written = [];

    /** @var list<string> absolute paths */
    private array $directories = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->directories = [base_path('tests/Fixtures/data'), base_path('app/Support')];
        $this->write(self::FIXTURE, "{}\n");
        $this->write(self::READER, "<?php\nnamespace App\\Support;\n\nfinal class CatalogReader\n{\n    public function read(): string\n    {\n        return (string) file_get_contents(base_path('" . self::FIXTURE . "'));\n    }\n}\n");
        $this->write(self::READER_TEST, "<?php\nuse App\\Support\\CatalogReader;\nit('reads the catalog', fn () => expect(new CatalogReader())->toBeObject());\n");
        $this->write('tests/Feature/OtherTest.php', "<?php\nit('runs', fn () => expect(true)->toBeTrue());\n");
    }

    protected function tearDown(): void
    {
        File::delete($this->written);

        foreach ($this->directories as $directory) {
            File::deleteDirectory($directory);
        }

        parent::tearDown();
    }

    private function write(string $file, string $source): void
    {
        File::ensureDirectoryExists(dirname(base_path($file)));
        File::put(base_path($file), $source);
        $this->written[] = base_path($file);
    }

    private function blockTheFixture(): void
    {
        $this->write(self::BLOCKER, "<?php\nreturn ['path' => '" . self::FIXTURE . "'];\n");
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
            '*status*' => Process::result(''),
            '*diff*' => Process::result($diff),
        ]);
    }

    /**
     * @param  list<string>  $files
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function affected(array $files, array $options = []): array
    {
        $this->fakeDiffOf($files);
        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--json' => true, '--no-cache' => true] + $options);
        $output = Artisan::output();
        $document = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($document);

        /** @var array<string, mixed> $document */
        return $document;
    }

    #[Test]
    public function a_fixture_only_diff_explains_the_test_its_placed_reader_would_select(): void
    {
        $this->blockTheFixture();

        $explanation = $this->affected([self::FIXTURE], ['--explain' => self::READER_TEST]);

        $this->assertFalse($explanation['selected']);
        $this->assertSame('withheld', $explanation['notSelected'] ?? null);
        $this->assertSame([[
            'file' => self::FIXTURE,
            'via' => 'path',
            'blockers' => [['file' => self::BLOCKER, 'cause' => 'reader']],
            'reader' => self::READER,
        ]], $explanation['withheld'] ?? null);
    }

    #[Test]
    public function a_test_that_reaches_the_reader_only_through_a_route_is_explained(): void
    {
        // A copy of the fixture project, whose routes the graph reads: a controller behind a route
        // calls the reader, and the test requests the route without naming the reader's class.
        $project = sys_get_temp_dir() . '/richter-withheld-' . bin2hex(random_bytes(4));
        File::copyDirectory(self::fixtureProjectPath(), $project);
        $this->directories[] = $project;
        $app = $this->app;
        $this->assertInstanceOf(Application::class, $app);
        $app->setBasePath($project);

        $this->write(self::FIXTURE, "{}\n");
        $this->write(self::READER, "<?php\nnamespace App\\Support;\n\nfinal class CatalogReader\n{\n    public function read(): string\n    {\n        return (string) file_get_contents(base_path('" . self::FIXTURE . "'));\n    }\n}\n");
        $this->write('app/Http/Controllers/CatalogController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Support\\CatalogReader;\n\nfinal class CatalogController\n{\n    public function show(): string\n    {\n        return (new CatalogReader())->read();\n    }\n}\n");
        File::append($project . '/routes/web.php', "\nRoute::get('/catalog', [App\\Http\\Controllers\\CatalogController::class, 'show'])->name('catalog.show');\n");
        $this->write('tests/Feature/CatalogPageTest.php', "<?php\nit('shows the catalog', fn () => \$this->get('/catalog')->assertOk());\n");

        $selected = $this->affected([self::FIXTURE]);
        $this->assertSame(['tests/Feature/CatalogPageTest.php'], $selected['tests']);

        $this->blockTheFixture();
        $explanation = $this->affected([self::FIXTURE], ['--explain' => 'tests/Feature/CatalogPageTest.php']);

        $this->assertSame('withheld', $explanation['notSelected'] ?? null);
        $this->assertIsArray($explanation['withheld'] ?? null);
        $this->assertSame([self::READER], array_column($explanation['withheld'], 'reader'));
    }

    #[Test]
    public function a_route_file_that_reads_the_changed_fixture_selects_through_its_route(): void
    {
        // The diff changes only the fixture. The route file reads it, so its routes are analysed as
        // changed: it is not a route file of the diff, and it must not withdraw the selection.
        $project = sys_get_temp_dir() . '/richter-withheld-' . bin2hex(random_bytes(4));
        File::copyDirectory(self::fixtureProjectPath(), $project);
        $this->directories[] = $project;
        $app = $this->app;
        $this->assertInstanceOf(Application::class, $app);
        $app->setBasePath($project);

        $this->write(self::FIXTURE, "{}\n");
        $this->write('app/Http/Controllers/CatalogController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nfinal class CatalogController\n{\n    public function show(string \$catalog): string\n    {\n        return \$catalog;\n    }\n}\n");
        File::append($project . '/routes/web.php', "\n\$catalog = file_get_contents(base_path('" . self::FIXTURE . "'));\nRoute::get('/catalog-raw', [App\\Http\\Controllers\\CatalogController::class, 'show'])->defaults('catalog', \$catalog)->name('catalog.raw');\n");
        $this->write('tests/Feature/CatalogRawTest.php', "<?php\nit('serves the catalog', fn () => \$this->get('/catalog-raw')->assertOk());\n");

        $selected = $this->affected([self::FIXTURE]);

        $this->assertTrue($selected['determinable']);
        $this->assertSame(['tests/Feature/CatalogRawTest.php'], $selected['tests']);
    }

    #[Test]
    public function a_closure_route_that_reads_the_changed_fixture_selects_its_test(): void
    {
        // The closure calls nothing the graph tracks, so the route is in no edge.
        $project = sys_get_temp_dir() . '/richter-withheld-' . bin2hex(random_bytes(4));
        File::copyDirectory(self::fixtureProjectPath(), $project);
        $this->directories[] = $project;
        $app = $this->app;
        $this->assertInstanceOf(Application::class, $app);
        $app->setBasePath($project);

        $this->write(self::FIXTURE, "{}\n");
        File::append($project . '/routes/web.php', "\nRoute::get('/catalog-raw', static fn () => file_get_contents(base_path('" . self::FIXTURE . "')))->name('catalog.raw');\n");
        $this->write('tests/Feature/CatalogRawTest.php', "<?php\nit('serves the catalog', fn () => \$this->get('/catalog-raw')->assertOk());\n");

        $selected = $this->affected([self::FIXTURE]);

        $this->assertTrue($selected['determinable']);
        $this->assertSame(['tests/Feature/CatalogRawTest.php'], $selected['tests']);
    }

    #[Test]
    public function a_diff_that_also_changes_application_code_explains_it_too(): void
    {
        $this->blockTheFixture();
        $this->write('app/Support/Unrelated.php', "<?php\nnamespace App\\Support;\n\nfinal class Unrelated {}\n");

        $explanation = $this->affected([self::FIXTURE, 'app/Support/Unrelated.php'], ['--explain' => self::READER_TEST]);

        $this->assertSame('withheld', $explanation['notSelected'] ?? null);
        $this->assertIsArray($explanation['withheld'] ?? null);
        $this->assertSame([self::READER], array_column($explanation['withheld'], 'reader'));
    }

    #[Test]
    public function the_withheld_tests_are_the_ones_the_reader_selects_without_the_blocker(): void
    {
        $selected = $this->affected([self::FIXTURE]);
        $this->assertTrue($selected['determinable']);
        $this->assertSame([self::READER_TEST], $selected['tests']);

        $this->blockTheFixture();

        $this->assertSame('withheld', $this->affected([self::FIXTURE], ['--explain' => self::READER_TEST])['notSelected'] ?? null);
        $this->assertSame('no-axis-matched', $this->affected([self::FIXTURE], ['--explain' => 'tests/Feature/OtherTest.php'])['notSelected'] ?? null);
    }

    #[Test]
    public function asking_for_an_explanation_does_not_change_the_selection(): void
    {
        $this->blockTheFixture();

        $plain = $this->affected([self::FIXTURE]);
        $explanation = $this->affected([self::FIXTURE], ['--explain' => self::READER_TEST]);

        $this->assertFalse($plain['determinable']);
        $this->assertSame([], $plain['tests']);
        $this->assertSame($plain['determinable'], $explanation['determinable']);
    }

    #[Test]
    public function the_text_answer_names_the_reader(): void
    {
        $this->blockTheFixture();
        $this->fakeDiffOf([self::FIXTURE]);
        $this->withoutMockingConsoleOutput();

        Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--no-cache' => true, '--explain' => self::READER_TEST]);

        $this->assertStringContainsString('the changed file ' . self::FIXTURE . ' would select it through ' . self::READER . ', but withdraws the selection:', Artisan::output());
    }
}
