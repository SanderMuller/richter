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
 * the test that reaches the caller. A method that replaces one the parent has from a trait must
 * select it too.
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
        $this->changeFile(self::TRAIT, $base, $head);
    }

    /** The file changes from `$base` to `$head`, which differ on one line. */
    private function changeFile(string $file, string $base, string $head): void
    {
        $this->write($file, $head);
        $baseLines = explode("\n", $base);
        $headLines = explode("\n", $head);
        $line = 0;

        while ($baseLines[$line] === $headLines[$line]) {
            ++$line;
        }

        $number = $line + 1;
        $diff = "diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n@@ -{$number},1 +{$number},1 @@\n-{$baseLines[$line]}\n+{$headLines[$line]}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*show*' => Process::result($base),
            '*status*' => Process::result(''),
            '*diff*' => Process::result($diff),
        ]);
    }

    /** An action that passes a Widget to a method typed as Base, which calls `$call` on it. */
    private function renderingController(string $call): string
    {
        return "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Widgets\\Base;\nuse App\\Widgets\\Widget;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        return \$this->render(new Widget());\n    }\n\n    private function render(Base \$widget): string\n    {\n        return {$call};\n    }\n}\n";
    }

    /** An action that passes a Widget to a method whose parameter has no type. */
    private function untypedController(): string
    {
        return "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Widgets\\Widget;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        return \$this->render(new Widget());\n    }\n\n    private function render(\$widget): string\n    {\n        return \$widget->label();\n    }\n}\n";
    }

    private function shared(string $members): string
    {
        return "<?php\nnamespace App\\Widgets\\Concerns;\n\ntrait Shared\n{\n{$members}\n}\n";
    }

    /** The file loses line `$number`. */
    private function deleteLine(string $file, string $base, int $number): void
    {
        $lines = explode("\n", $base);
        $removed = $lines[$number - 1];
        unset($lines[$number - 1]);
        $this->write($file, implode("\n", $lines));
        $diff = "diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n@@ -{$number},1 +" . ($number - 1) . ",0 @@\n-{$removed}\n";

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

    #[Test]
    public function a_changed_override_of_a_method_the_parent_has_from_a_trait_selects_the_test(): void
    {
        $this->sharedLabelOnBase();
        $widget = static fn (string $body): string => "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends Base\n{\n{$body}\n}\n";
        $this->changeFile('app/Widgets/Widget.php', $widget("    public function label(): string { return 'one'; }"), $widget("    public function label(): string { return 'two'; }"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function an_added_override_of_a_method_the_parent_has_from_a_trait_selects_the_test(): void
    {
        $this->sharedLabelOnBase();
        $widget = static fn (string $body): string => "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends Base\n{\n{$body}\n}\n";
        $this->changeFile('app/Widgets/Widget.php', $widget('    // no label yet'), $widget("    public function label(): string { return 'widget'; }"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_body_of_a_method_a_trait_declares_abstract_selects_the_test(): void
    {
        // Shared::render() calls its own abstract label(), which Base and then Widget implement.
        $this->write('app/Widgets/Concerns/Shared.php', "<?php\nnamespace App\\Widgets\\Concerns;\n\ntrait Shared\n{\n    abstract public function label(): string;\n\n    public function render(): string { return \$this->label(); }\n}\n");
        $this->write('app/Widgets/Base.php', "<?php\nnamespace App\\Widgets;\n\nclass Base\n{\n    use Concerns\\Shared;\n\n    public function label(): string { return 'base'; }\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Widgets\\Widget;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        return (new Widget())->render();\n    }\n}\n");
        $widget = static fn (string $body): string => "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends Base\n{\n{$body}\n}\n";
        $this->changeFile('app/Widgets/Widget.php', $widget("    public function label(): string { return 'one'; }"), $widget("    public function label(): string { return 'two'; }"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_parent_body_of_a_method_a_child_s_trait_declares_abstract_selects_the_test(): void
    {
        // Widget uses Shared, whose render() calls its own abstract label(); Base gives the body.
        $this->write('app/Widgets/Concerns/Shared.php', "<?php\nnamespace App\\Widgets\\Concerns;\n\ntrait Shared\n{\n    abstract public function label(): string;\n\n    public function render(): string { return \$this->label(); }\n}\n");
        $this->write('app/Widgets/Widget.php', "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends Base\n{\n    use Concerns\\Shared;\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Widgets\\Widget;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        return (new Widget())->render();\n    }\n}\n");
        $base = static fn (string $body): string => "<?php\nnamespace App\\Widgets;\n\nclass Base\n{\n{$body}\n}\n";
        $this->changeFile('app/Widgets/Base.php', $base("    public function label(): string { return 'one'; }"), $base("    public function label(): string { return 'two'; }"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_body_of_an_abstract_trait_method_called_on_the_parent_type_selects_the_test(): void
    {
        $this->write('app/Widgets/Concerns/Shared.php', "<?php\nnamespace App\\Widgets\\Concerns;\n\ntrait Shared\n{\n    abstract public function label(): string;\n}\n");
        $this->write('app/Widgets/Base.php', "<?php\nnamespace App\\Widgets;\n\nabstract class Base\n{\n    use Concerns\\Shared;\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Widgets\\Base;\nuse App\\Widgets\\Widget;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        return \$this->render(new Widget());\n    }\n\n    private function render(Base \$widget): string\n    {\n        return \$widget->label();\n    }\n}\n");
        $widget = static fn (string $body): string => "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends Base\n{\n{$body}\n}\n";
        $this->changeFile('app/Widgets/Widget.php', $widget("    public function label(): string { return 'one'; }"), $widget("    public function label(): string { return 'two'; }"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_private_body_of_an_abstract_trait_method_selects_the_test(): void
    {
        $this->write('app/Widgets/Concerns/Shared.php', "<?php\nnamespace App\\Widgets\\Concerns;\n\ntrait Shared\n{\n    abstract private function label(): string;\n\n    public function render(): string { return \$this->label(); }\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Widgets\\Widget;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        return (new Widget())->render();\n    }\n}\n");
        $widget = static fn (string $body): string => "<?php\nnamespace App\\Widgets;\n\nfinal class Widget\n{\n    use Concerns\\Shared;\n\n{$body}\n}\n";
        $this->changeFile('app/Widgets/Widget.php', $widget("    private function label(): string { return 'one'; }"), $widget("    private function label(): string { return 'two'; }"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_grandparent_body_of_a_method_a_parent_s_trait_declares_abstract_selects_the_test(): void
    {
        $this->write('app/Widgets/Concerns/Shared.php', "<?php\nnamespace App\\Widgets\\Concerns;\n\ntrait Shared\n{\n    abstract public function label(): string;\n}\n");
        $this->write('app/Widgets/Middle.php', "<?php\nnamespace App\\Widgets;\n\nclass Middle extends Base\n{\n    use Concerns\\Shared;\n}\n");
        $this->write('app/Widgets/Widget.php', "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends Middle\n{\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Widgets\\Widget;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        return (new Widget())->label();\n    }\n}\n");
        $base = static fn (string $body): string => "<?php\nnamespace App\\Widgets;\n\nclass Base\n{\n{$body}\n}\n";
        $this->changeFile('app/Widgets/Base.php', $base("    public function label(): string { return 'one'; }"), $base("    public function label(): string { return 'two'; }"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_body_of_an_abstract_trait_method_called_on_a_middle_type_selects_the_test(): void
    {
        $this->write('app/Widgets/Concerns/Shared.php', "<?php\nnamespace App\\Widgets\\Concerns;\n\ntrait Shared\n{\n    abstract public function label(): string;\n}\n");
        $this->write('app/Widgets/Base.php', "<?php\nnamespace App\\Widgets;\n\nabstract class Base\n{\n    use Concerns\\Shared;\n}\n");
        $this->write('app/Widgets/Middle.php', "<?php\nnamespace App\\Widgets;\n\nabstract class Middle extends Base\n{\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Widgets\\Middle;\nuse App\\Widgets\\Widget;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        return \$this->render(new Widget());\n    }\n\n    private function render(Middle \$widget): string\n    {\n        return \$widget->label();\n    }\n}\n");
        $widget = static fn (string $body): string => "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends Middle\n{\n{$body}\n}\n";
        $this->changeFile('app/Widgets/Widget.php', $widget("    public function label(): string { return 'one'; }"), $widget("    public function label(): string { return 'two'; }"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_method_a_middle_class_deletes_selects_the_test_of_a_sibling_that_ran_it(): void
    {
        $this->write('app/Widgets/Concerns/Shared.php', $this->shared('    abstract public function label(): string;'));
        $this->write('app/Widgets/Top.php', "<?php\nnamespace App\\Widgets;\n\nabstract class Top\n{\n    public function label(): string { return 'top'; }\n}\n");
        $this->write('app/Widgets/Base.php', "<?php\nnamespace App\\Widgets;\n\nabstract class Base extends Top\n{\n    use Concerns\\Shared;\n}\n");
        $this->write('app/Widgets/Widget.php', "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends Middle\n{\n    public function label(): string { return 'widget'; }\n}\n");
        $this->write('app/Widgets/Sibling.php', "<?php\nnamespace App\\Widgets;\n\nfinal class Sibling extends Middle\n{\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Widgets\\Sibling;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        \$sibling = new Sibling();\n\n        return \$sibling->other() . \$sibling->label();\n    }\n\n}\n");
        $this->deleteLine('app/Widgets/Middle.php', "<?php\nnamespace App\\Widgets;\n\nabstract class Middle extends Base\n{\n    public function other(): string { return 'other'; }\n    public function label(): string { return 'middle'; }\n}\n", 7);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_method_the_trait_user_deletes_selects_the_test_of_a_child_that_ran_it(): void
    {
        $this->write('app/Widgets/Concerns/Shared.php', $this->shared('    abstract public function label(): string;'));
        $this->write('app/Widgets/Top.php', "<?php\nnamespace App\\Widgets;\n\nabstract class Top\n{\n    public function label(): string { return 'top'; }\n}\n");
        $this->write('app/Widgets/Widget.php', "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends Base\n{\n    public function label(): string { return 'widget'; }\n}\n");
        $this->write('app/Widgets/Sibling.php', "<?php\nnamespace App\\Widgets;\n\nfinal class Sibling extends Base\n{\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Widgets\\Sibling;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        \$sibling = new Sibling();\n\n        return \$sibling->other() . \$sibling->label();\n    }\n\n}\n");
        $this->deleteLine('app/Widgets/Base.php', "<?php\nnamespace App\\Widgets;\n\nabstract class Base extends Top\n{\n    use Concerns\\Shared;\n    public function other(): string { return 'other'; }\n    public function label(): string { return 'base'; }\n}\n", 8);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_method_the_trait_user_deletes_with_no_override_below_selects_the_test(): void
    {
        $this->write('app/Widgets/Concerns/Shared.php', $this->shared('    abstract public function label(): string;'));
        $this->write('app/Widgets/Top.php', "<?php\nnamespace App\\Widgets;\n\nabstract class Top\n{\n    public function label(): string { return 'top'; }\n}\n");
        $this->write('app/Widgets/Sibling.php', "<?php\nnamespace App\\Widgets;\n\nfinal class Sibling extends Base\n{\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Widgets\\Sibling;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        \$sibling = new Sibling();\n\n        return \$sibling->other() . \$sibling->label();\n    }\n\n}\n");
        $this->deleteLine('app/Widgets/Base.php', "<?php\nnamespace App\\Widgets;\n\nabstract class Base extends Top\n{\n    use Concerns\\Shared;\n    public function other(): string { return 'other'; }\n    public function label(): string { return 'base'; }\n}\n", 8);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_abstract_trait_signature_selects_the_test_of_a_call_on_the_using_class(): void
    {
        $this->write('app/Widgets/Base.php', "<?php\nnamespace App\\Widgets;\n\nclass Base\n{\n    public function label(): string { return 'base'; }\n}\n");
        $this->write('app/Widgets/Widget.php', "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends Base\n{\n    use Concerns\\Shared;\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Widgets\\Widget;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        return (new Widget())->label();\n    }\n\n}\n");
        $this->changeFile('app/Widgets/Concerns/Shared.php', $this->shared('    abstract public function label(): string;'), $this->shared('    abstract public function label(int $x = 0): string;'));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_abstract_trait_signature_selects_the_test_of_a_call_on_the_parent_type(): void
    {
        $this->write('app/Widgets/Base.php', "<?php\nnamespace App\\Widgets;\n\nabstract class Base\n{\n    use Concerns\\Shared;\n}\n");
        $this->write('app/Widgets/Widget.php', "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends Base\n{\n    public function label(): string { return 'widget'; }\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Widgets\\Base;\nuse App\\Widgets\\Widget;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        return \$this->render(new Widget());\n    }\n\n    private function render(Base \$widget): string\n    {\n        return \$widget->label();\n    }\n\n}\n");
        $this->changeFile('app/Widgets/Concerns/Shared.php', $this->shared('    abstract public function label(): string;'), $this->shared('    abstract public function label(int $x = 0): string;'));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_abstract_trait_signature_selects_the_test_when_the_parent_is_a_vendor_class(): void
    {
        $this->write('app/Widgets/Widget.php', "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends \\Vendor\\Pkg\\Component\n{\n    use Concerns\\Shared;\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Widgets\\Widget;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        return (new Widget())->label();\n    }\n\n}\n");
        $this->changeFile('app/Widgets/Concerns/Shared.php', $this->shared('    abstract public function label(): string;'), $this->shared('    abstract public function label(int $x = 0): string;'));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_grandchild_body_of_an_abstract_trait_method_called_on_the_trait_user_selects_the_test(): void
    {
        $this->write('app/Widgets/Concerns/Shared.php', $this->shared('    abstract public function label(): string;'));
        $this->write('app/Widgets/Base.php', "<?php\nnamespace App\\Widgets;\n\nabstract class Base\n{\n    use Concerns\\Shared;\n}\n");
        $this->write('app/Widgets/Middle.php', "<?php\nnamespace App\\Widgets;\n\nabstract class Middle extends Base\n{\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', $this->renderingController('$widget->label()'));
        $widget = static fn (string $body): string => "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends Middle\n{\n{$body}\n}\n";
        $this->changeFile('app/Widgets/Widget.php', $widget("    public function label(): string { return 'one'; }"), $widget("    public function label(): string { return 'two'; }"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_child_trait_body_of_an_abstract_trait_method_called_on_the_trait_user_selects_the_test(): void
    {
        $this->write('app/Widgets/Concerns/Shared.php', $this->shared('    abstract public function label(): string;'));
        $this->write('app/Widgets/Base.php', "<?php\nnamespace App\\Widgets;\n\nabstract class Base\n{\n    use Concerns\\Shared;\n}\n");
        $this->write('app/Widgets/Widget.php', "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends Base\n{\n    use Concerns\\Labels;\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', $this->renderingController('$widget->label()'));
        $this->change($this->trait("    public function label(): string { return 'one'; }"), $this->trait("    public function label(): string { return 'two'; }"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_body_of_an_abstract_trait_method_called_in_another_case_selects_the_test(): void
    {
        $this->write('app/Widgets/Concerns/Shared.php', $this->shared('    abstract public function label(): string;'));
        $this->write('app/Widgets/Base.php', "<?php\nnamespace App\\Widgets;\n\nabstract class Base\n{\n    use Concerns\\Shared;\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', $this->renderingController('$widget->Label()'));
        $widget = static fn (string $body): string => "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends Base\n{\n{$body}\n}\n";
        $this->changeFile('app/Widgets/Widget.php', $widget("    public function label(): string { return 'one'; }"), $widget("    public function label(): string { return 'two'; }"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_body_of_an_abstract_trait_method_called_on_an_untyped_receiver_selects_the_test(): void
    {
        $this->write('app/Widgets/Concerns/Shared.php', $this->shared('    abstract public function label(): string;'));
        $this->write('app/Widgets/Base.php', "<?php\nnamespace App\\Widgets;\n\nabstract class Base\n{\n    use Concerns\\Shared;\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', $this->untypedController());
        $widget = static fn (string $body): string => "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends Base\n{\n{$body}\n}\n";
        $this->changeFile('app/Widgets/Widget.php', $widget("    public function label(): string { return 'one'; }"), $widget("    public function label(): string { return 'two'; }"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_override_called_on_an_untyped_receiver_selects_the_test(): void
    {
        $this->write('app/Http/Controllers/WidgetController.php', $this->untypedController());
        $widget = static fn (string $body): string => "<?php\nnamespace App\\Widgets;\n\nfinal class Widget extends Base\n{\n{$body}\n}\n";
        $this->changeFile('app/Widgets/Widget.php', $widget("    public function label(): string { return 'one'; }"), $widget("    public function label(): string { return 'two'; }"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    #[Test]
    public function a_trait_method_a_class_takes_by_alias_selects_the_test(): void
    {
        $this->write('app/Widgets/Widget.php', "<?php\nnamespace App\\Widgets;\n\nfinal class Widget\n{\n    use Concerns\\Labels { text as label; }\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Widgets\\Widget;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        return (new Widget())->label();\n    }\n}\n");
        $this->change($this->trait("    public function text(): string { return 'one'; }"), $this->trait("    public function text(): string { return 'two'; }"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/WidgetPageTest.php']], $this->select());
    }

    /** Base gets label() from Shared, whose render() calls it, and the action calls render() on a Widget. */
    private function sharedLabelOnBase(): void
    {
        $this->write('app/Widgets/Concerns/Shared.php', "<?php\nnamespace App\\Widgets\\Concerns;\n\ntrait Shared\n{\n    public function label(): string { return 'shared'; }\n\n    public function render(): string { return \$this->label(); }\n}\n");
        $this->write('app/Widgets/Base.php', "<?php\nnamespace App\\Widgets;\n\nclass Base\n{\n    use Concerns\\Shared;\n}\n");
        $this->write('app/Http/Controllers/WidgetController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Widgets\\Widget;\n\nfinal class WidgetController\n{\n    public function show(): string\n    {\n        return (new Widget())->render();\n    }\n}\n");
    }
}
