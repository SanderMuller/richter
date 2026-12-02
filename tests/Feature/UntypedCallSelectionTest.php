<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\FakesGit;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A method called only on a receiver the graph cannot type has no caller in the graph. Its callers
 * are then found by its name, so a change to it selects the tests behind those callers and not
 * every test behind its class's other members.
 */
final class UntypedCallSelectionTest extends TestCase
{
    use FakesGit;

    private const string FORMATTER = 'app/Services/Formatter.php';

    /** @var list<string> */
    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/widgets', ['App\\Http\\Controllers\\WidgetController', 'show'])->name('widgets.show');
        Route::get('/reports', ['App\\Http\\Controllers\\ReportController', 'show'])->name('reports.show');
        $this->write('routes/web.php', "<?php\n\nuse App\\Http\\Controllers\\ReportController;\nuse App\\Http\\Controllers\\WidgetController;\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/widgets', [WidgetController::class, 'show'])->name('widgets.show');\nRoute::get('/reports', [ReportController::class, 'show'])->name('reports.show');\n");
        $this->write('tests/Feature/WidgetPageTest.php', "<?php\nit('shows a widget', fn () => \$this->get(route('widgets.show'))->assertOk());\n");
        $this->write('tests/Feature/ReportPageTest.php', "<?php\nit('shows a report', fn () => \$this->get(route('reports.show'))->assertOk());\n");
    }

    protected function tearDown(): void
    {
        foreach ($this->written as $file) {
            File::delete(base_path($file));
        }

        parent::tearDown();
    }

    #[Test]
    public function a_method_called_only_untyped_selects_the_tests_of_its_callers_by_name(): void
    {
        $this->controllers('label');
        $this->changeFormatter('label');

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_method_the_framework_calls_by_convention_selects_every_test_of_its_class(): void
    {
        $this->controllers('handle');
        $this->changeFormatter('handle');

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/ReportPageTest.php', 'tests/Feature/WidgetPageTest.php']], $this->select());
    }

    /** A separate process, because the other tests load a Formatter with no parent. */
    #[Test]
    #[RunInSeparateProcess]
    public function a_method_of_a_class_with_a_framework_parent_selects_every_test_of_its_class(): void
    {
        $this->controllers('label');
        $this->changeFormatter('label', ' extends \\Illuminate\\Support\\Fluent');

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/ReportPageTest.php', 'tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_comment_that_names_the_method_is_not_a_caller(): void
    {
        $this->controllers('label', "        // The widget page shows the label() too.\n");
        $this->changeFormatter('label');

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    /** WidgetController calls `$method` on an untyped receiver; ReportController calls `other()` typed. */
    private function controllers(string $method, string $reportComment = ''): void
    {
        $this->write('app/Http/Controllers/WidgetController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Services\\Formatter;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        return \$this->render(new Formatter());\n    }\n\n    private function render(\$formatter): string\n    {\n        return \$formatter->{$method}();\n    }\n}\n");
        $this->write('app/Http/Controllers/ReportController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Services\\Formatter;\n\nfinal class ReportController\n{\n    public function show(Formatter \$formatter): string\n    {\n{$reportComment}        return \$formatter->other();\n    }\n}\n");
    }

    private function changeFormatter(string $method, string $extends = ''): void
    {
        $formatter = static fn (string $value): string => "<?php\nnamespace App\\Services;\n\nfinal class Formatter{$extends}\n{\n    public function {$method}(): string { return '{$value}'; }\n\n    public function other(): string { return 'other'; }\n}\n";
        $base = $formatter('one');
        $head = $formatter('two');
        $this->write(self::FORMATTER, $head);
        require_once base_path(self::FORMATTER);

        $line = 6;
        $diff = 'diff --git a/' . self::FORMATTER . ' b/' . self::FORMATTER . "\n--- a/" . self::FORMATTER . "\n+++ b/" . self::FORMATTER . "\n@@ -{$line},1 +{$line},1 @@\n-" . explode("\n", $base)[$line - 1] . "\n+" . explode("\n", $head)[$line - 1] . "\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*show*' => Process::result($base),
            '*status*' => Process::result(''),
            '*diff*' => Process::result($diff),
        ]);
    }

    private function write(string $file, string $source): void
    {
        File::ensureDirectoryExists(dirname(base_path($file)));
        File::put(base_path($file), $source);
        $this->written[] = $file;
    }

    /** @return array{exit: int, tests: list<string>} */
    private function select(): array
    {
        $this->withoutMockingConsoleOutput();
        $exit = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--json' => true, '--no-cache' => true]);
        $output = Artisan::output();
        $document = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($document);
        $this->assertIsArray($document['tests'] ?? null);

        $tests = array_values(array_filter($document['tests'], is_string(...)));
        sort($tests);

        return ['exit' => $exit, 'tests' => $tests];
    }
}
