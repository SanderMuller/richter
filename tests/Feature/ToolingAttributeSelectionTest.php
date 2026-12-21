<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * An attribute that only a tool reads selects the tests that run the tool, as
 * `richter.tests.tooling_attributes` lists them, and leaves the class it sits on unchanged.
 */
final class ToolingAttributeSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    private const string TYPE_SCRIPT = 'Spatie\\TypeScriptTransformer\\Attributes\\TypeScript';

    /**
     * An order page that reads a status enum, a unit test that imports the enum, a test that runs the
     * type generator, and the enum gaining an attribute.
     */
    private function orders(string $attribute): void
    {
        $this->ordersBetween('', "\nuse {$attribute};\n\n#[" . substr((string) strrchr('\\' . $attribute, '\\'), 1) . ']');
    }

    /**
     * The order page, with the code above the enum declaration changed from `$base` to `$head`, and
     * its body from `$baseBody` to `$headBody`.
     */
    private function ordersBetween(string $base, string $head, string $baseBody = "case Open = 'open';", string $headBody = "case Open = 'open';"): void
    {
        $this->write('routes/web.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/orders', [\\App\\Http\\Controllers\\OrderController::class, 'index'])->name('orders.index');\n");
        Route::get('/orders', static fn (): string => '')->name('orders.index');
        $this->write('app/Http/Controllers/OrderController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Enums\\OrderState;\n\nfinal class OrderController\n{\n    public function index(): string\n    {\n        return OrderState::Open->value;\n    }\n}\n");
        $this->write('tests/Feature/OrderPageTest.php', "<?php\nit('lists orders', fn () => \$this->get(route('orders.index'))->assertOk());\n");
        $this->write('tests/Unit/OrderStateTest.php', "<?php\nuse App\\Enums\\OrderState;\nit('has a value', fn () => expect(OrderState::Open->value)->toBe('open'));\n");
        $this->write('tests/Feature/Types/TypeScriptExportTest.php', "<?php\nit('generates the types', fn () => \$this->artisan('typescript:transform')->assertOk());\n");

        $enum = static fn (string $head, string $body): string => "<?php\nnamespace App\\Enums;\n{$head}\nenum OrderState: string\n{\n    {$body}\n}\n";
        $this->rewrite(['app/Enums/OrderState.php' => [$enum($base, $baseBody), $enum($head, $headBody)]]);
    }

    #[Test]
    public function a_listed_attribute_selects_only_the_tests_that_run_its_tool(): void
    {
        config()->set('richter.tests.tooling_attributes', [self::TYPE_SCRIPT => ['tests/Feature/Types/*']]);
        $this->orders(self::TYPE_SCRIPT);

        $result = $this->select();

        $this->assertSame(0, $result['exit'], implode("\n", $result['reasons']));
        $this->assertSame(['tests/Feature/Types/TypeScriptExportTest.php'], $result['tests']);
        $this->assertStringContainsString('tests.tooling_attributes', $this->explain('tests/Feature/Types/TypeScriptExportTest.php'));
    }

    #[Test]
    public function a_listed_attribute_beside_a_removed_method_still_selects_the_tests_that_import_the_class(): void
    {
        config()->set('richter.tests.tooling_attributes', [self::TYPE_SCRIPT => ['tests/Feature/Types/*']]);
        $label = "case Open = 'open';\n\n    public function label(): string\n    {\n        return 'Open';\n    }";
        $this->ordersBetween('', "\nuse " . self::TYPE_SCRIPT . ";\n\n#[TypeScript]", $label);

        $result = $this->select();

        $this->assertSame(0, $result['exit'], implode("\n", $result['reasons']));
        $this->assertContains('tests/Unit/OrderStateTest.php', $result['tests']);
        $this->assertContains('tests/Feature/Types/TypeScriptExportTest.php', $result['tests']);
    }

    #[Test]
    public function a_changed_argument_of_a_multi_line_listed_attribute_selects_only_the_tests_that_run_its_tool(): void
    {
        config()->set('richter.tests.tooling_attributes', [self::TYPE_SCRIPT => ['tests/Feature/Types/*']]);
        $group = static fn (string $name): string => "\nuse " . self::TYPE_SCRIPT . ";\n\n#[TypeScript(\n    name: '{$name}',\n)]";
        $this->ordersBetween($group('OrderState'), $group('State'));

        $result = $this->select();

        $this->assertSame(0, $result['exit'], implode("\n", $result['reasons']));
        $this->assertSame(['tests/Feature/Types/TypeScriptExportTest.php'], $result['tests']);
    }

    #[Test]
    public function a_listed_attribute_whose_globs_match_no_test_withdraws_the_selection(): void
    {
        config()->set('richter.tests.tooling_attributes', [self::TYPE_SCRIPT => ['tests/Unit/Types/*']]);
        $this->orders(self::TYPE_SCRIPT);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('tests.tooling_attributes whose globs match no runnable test: app/Enums/OrderState.php (`' . self::TYPE_SCRIPT . '`)', implode("\n", $result['reasons']));
    }

    #[Test]
    public function a_listed_attribute_whose_tests_the_runner_cannot_execute_withdraws_the_selection(): void
    {
        config()->set('richter.tests.tooling_attributes', [self::TYPE_SCRIPT => ['tests/Feature/Types/*']]);
        config()->set('richter.tests.unrunnable_paths', ['tests/Feature/Types/*']);
        $this->orders(self::TYPE_SCRIPT);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('tests.tooling_attributes whose globs match no runnable test', implode("\n", $result['reasons']));
    }

    #[Test]
    public function an_attribute_the_list_does_not_name_withdraws_the_selection(): void
    {
        config()->set('richter.tests.tooling_attributes', [self::TYPE_SCRIPT => ['tests/Feature/Types/*']]);
        $this->orders('App\\Attributes\\Audited');

        $this->assertSame(2, $this->select()['exit']);
    }
}
