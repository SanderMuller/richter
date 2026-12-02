<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\FakesGit;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A class that uses a trait runs the trait's method in place of the one its parent declares. A caller
 * that holds the parent type dispatches to it, so a change to that trait method must still select
 * the test that reaches the caller.
 */
final class TraitOverrideSelectionTest extends TestCase
{
    use FakesGit;

    private const string TRAIT = 'app/Widgets/Concerns/Labels.php';

    /** @var list<string> */
    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/widgets', ['App\\Http\\Controllers\\WidgetController', 'show'])->name('widgets.show');
        $this->write('routes/web.php', "<?php\n\nuse App\\Http\\Controllers\\WidgetController;\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/widgets', [WidgetController::class, 'show'])->name('widgets.show');\n");
        $this->write('tests/Feature/WidgetPageTest.php', "<?php\nit('shows a widget', fn () => \$this->get(route('widgets.show'))->assertOk());\n");
        $this->write('app/Widgets/Base.php', "<?php\nnamespace App\\Widgets;\n\nclass Base\n{\n    public function label(): string { return 'base'; }\n}\n");
        $this->write('app/Widgets/Widget.php', "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends Base\n{\n    use Concerns\\Labels;\n}\n");
        // The action passes a Widget to a method that only knows Base.
        $this->write('app/Http/Controllers/WidgetController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Widgets\\Base;\nuse App\\Widgets\\Widget;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        return \$this->render(new Widget());\n    }\n\n    private function render(Base \$widget): string\n    {\n        return \$widget->label();\n    }\n}\n");
    }

    protected function tearDown(): void
    {
        foreach ($this->written as $file) {
            File::delete(base_path($file));
        }

        File::deleteDirectory(base_path('app/Widgets'));

        parent::tearDown();
    }

    private function write(string $file, string $source): void
    {
        File::ensureDirectoryExists(dirname(base_path($file)));
        File::put(base_path($file), $source);
        $this->written[] = $file;
    }

    private function trait(string $member): string
    {
        return "<?php\nnamespace App\\Widgets\\Concerns;\n\ntrait Labels\n{\n{$member}\n}\n";
    }

    /** The trait changes from `$base` to `$head`, which differ on one line. */
    private function change(string $base, string $head): void
    {
        $this->write(self::TRAIT, $head);
        $baseLines = explode("\n", $base);
        $headLines = explode("\n", $head);
        $line = 0;

        while ($baseLines[$line] === $headLines[$line]) {
            ++$line;
        }

        $number = $line + 1;
        $file = self::TRAIT;
        $diff = "diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n@@ -{$number},1 +{$number},1 @@\n-{$baseLines[$line]}\n+{$headLines[$line]}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*show*' => Process::result($base),
            '*status*' => Process::result(''),
            '*diff*' => Process::result($diff),
        ]);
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

        return ['exit' => $exit, 'tests' => array_values(array_filter($document['tests'], is_string(...)))];
    }

    #[Test]
    public function a_method_added_to_the_trait_selects_the_test_behind_a_parent_typed_caller(): void
    {
        $this->change($this->trait('    // no label yet'), $this->trait("    public function label(): string { return 'widget'; }"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_trait_method_selects_the_test_behind_a_parent_typed_caller(): void
    {
        $this->change($this->trait("    public function label(): string { return 'one'; }"), $this->trait("    public function label(): string { return 'two'; }"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }
}
