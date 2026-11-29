<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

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

    /** @var list<string> */
    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->write(self::FIXTURE, "{}\n");
        $this->write(self::READER, "<?php\nnamespace App\\Support;\n\nfinal class CatalogReader\n{\n    public function read(): string\n    {\n        return (string) file_get_contents(base_path('" . self::FIXTURE . "'));\n    }\n}\n");
        $this->write(self::READER_TEST, "<?php\nuse App\\Support\\CatalogReader;\nit('reads the catalog', fn () => expect(new CatalogReader())->toBeObject());\n");
        $this->write('tests/Feature/OtherTest.php', "<?php\nit('runs', fn () => expect(true)->toBeTrue());\n");
    }

    protected function tearDown(): void
    {
        foreach ($this->written as $file) {
            File::delete(base_path($file));
        }

        File::deleteDirectory(base_path('tests/Fixtures/data'));
        File::deleteDirectory(base_path('app/Support'));

        parent::tearDown();
    }

    private function write(string $file, string $source): void
    {
        File::ensureDirectoryExists(dirname(base_path($file)));
        File::put(base_path($file), $source);
        $this->written[] = $file;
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

        $this->assertStringContainsString('the changed file ' . self::FIXTURE . ' would select it through ' . self::READER . ', which names it, but withdraws the selection:', Artisan::output());
    }
}
