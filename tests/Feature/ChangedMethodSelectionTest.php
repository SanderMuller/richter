<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A change to a method that its class only names as a first-class callable (`$this->load(...)`).
 * The callable is a call, so the change reaches the route behind its caller and nothing else in the
 * file. A test that calls the method by name on an instance it did not import runs it too.
 */
final class ChangedMethodSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/ledgers', ['App\\Http\\Controllers\\LedgerController', 'show'])->name('ledgers.show');
        Route::get('/ledgers/summary', ['App\\Http\\Controllers\\LedgerSummaryController', 'show'])->name('ledgers.summary');
        $this->write('routes/web.php', "<?php\n\nuse App\\Http\\Controllers\\LedgerController;\nuse App\\Http\\Controllers\\LedgerSummaryController;\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/ledgers', [LedgerController::class, 'show'])->name('ledgers.show');\nRoute::get('/ledgers/summary', [LedgerSummaryController::class, 'show'])->name('ledgers.summary');\n");
        $this->write('app/Http/Controllers/LedgerController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Ledgers\\LedgerReport;\n\nfinal class LedgerController\n{\n    public function show(): array\n    {\n        return new LedgerReport()->cached();\n    }\n}\n");
        $this->write('app/Http/Controllers/LedgerSummaryController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Ledgers\\LedgerReport;\n\nfinal class LedgerSummaryController\n{\n    public function show(): string\n    {\n        return new LedgerReport()->summary();\n    }\n}\n");
        $this->write('tests/Feature/LedgerPageTest.php', "<?php\nit('shows the ledger', fn () => \$this->get('/ledgers')->assertOk());\n");
        $this->write('tests/Feature/LedgerSummaryTest.php', "<?php\nit('shows the summary', fn () => \$this->get('/ledgers/summary')->assertOk());\n");
        // It builds the report through a helper of its own, so it imports no class of the change.
        $this->write('tests/Feature/LedgerLoadTest.php', "<?php\nit('loads the totals', fn () => expect(\$this->makeReport()->load())->toHaveKey('total'));\n");

        $this->autoload('App\\Ledgers\\', 'app/Ledgers/');
    }

    #[Test]
    public function a_method_only_a_callable_names_selects_its_callers_tests_and_the_tests_that_call_it(): void
    {
        $this->changeLoad();

        // LedgerSummaryTest drives a sibling method of the same file, which no caller of the change reaches.
        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/LedgerLoadTest.php', 'tests/Feature/LedgerPageTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function explain_names_the_changed_method_the_test_calls(): void
    {
        $this->changeLoad();

        $output = $this->explain('tests/Feature/LedgerLoadTest.php');

        $this->assertStringContainsString('tests/Feature/LedgerLoadTest.php IS in the selection.', $output);
        $this->assertStringContainsString('  - it calls App\Ledgers\LedgerReport::load() by name (a changed method)', $output);
    }

    /** `load()` changes the total it returns. */
    private function changeLoad(): void
    {
        $report = static fn (int $total): string => "<?php\nnamespace App\\Ledgers;\n\nuse Closure;\n\nfinal class LedgerReport\n{\n    public function cached(): array\n    {\n        return \$this->remember(\$this->load(...));\n    }\n\n    public function load(): array\n    {\n        return ['total' => {$total}];\n    }\n\n    public function summary(): string\n    {\n        return 'summary';\n    }\n\n    private function remember(Closure \$load): array\n    {\n        return \$load();\n    }\n}\n";
        $this->change(['app/Ledgers/LedgerReport.php' => [$report(1), $report(2)]]);
    }
}
