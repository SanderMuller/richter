<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/** `Invoice::summary()` changes. Every test here imports `Invoice`, and one of them runs the change. */
final class ChangedMemberSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    protected function setUp(): void
    {
        parent::setUp();

        $this->writeTest('InvoiceSummaryTest', "expect(new Invoice()->summary())->toBe('new')");
        $this->writeTest('InvoiceNumberTest', 'expect(new Invoice()->number())->toBe(1)');

        // A class that no other class uses has no node in the graph, so this one uses it.
        $this->write('app/Invoices/Mailer.php', "<?php\nnamespace App\\Invoices;\n\nfinal class Mailer\n{\n    public function subject(): string\n    {\n        return new Invoice()->summary();\n    }\n}\n");

        $this->autoload('App\\Invoices\\', 'app/Invoices/');
    }

    #[Test]
    public function a_test_that_imports_a_changed_class_is_selected_when_it_uses_the_changed_method(): void
    {
        $this->changeSummary();

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/InvoiceSummaryTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function every_import_counts_when_a_view_calls_the_changed_method_unseen(): void
    {
        $this->changeSummary();
        $this->write('resources/views/invoice-summary.blade.php', '<p>{{ $invoice->summary() }}</p>');

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/InvoiceNumberTest.php', 'tests/Feature/InvoiceSummaryTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function explain_says_that_the_test_uses_no_changed_member(): void
    {
        $this->changeSummary();

        $this->assertStringContainsString('  - it imports or builds App\Invoices\Invoice (a changed class), but uses no member that changed or reaches the change: summary', $this->explain('tests/Feature/InvoiceNumberTest.php'));
    }

    private function writeTest(string $name, string $expectation): void
    {
        $this->write("tests/Feature/{$name}.php", "<?php\nuse App\\Invoices\\Invoice;\nit('works', fn () => {$expectation});\n");
    }

    private function changeSummary(): void
    {
        $invoice = static fn (string $summary): string => "<?php\nnamespace App\\Invoices;\n\nfinal class Invoice\n{\n    public function summary(): string\n    {\n        return '{$summary}';\n    }\n\n    public function number(): int\n    {\n        return 1;\n    }\n}\n";
        $this->change(['app/Invoices/Invoice.php' => [$invoice('old'), $invoice('new')]]);
    }
}
