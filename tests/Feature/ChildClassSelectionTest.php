<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * `CreditInvoice` extends `Invoice`, which extends `Entry`. A change to `Entry` runs in each of them,
 * and a test of a child names only the child. PHP loads each class once for all tests here, so a test
 * changes a value in a method and never the methods a class has.
 */
final class ChildClassSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    /** Each file holds `@name@` values, which are `old` at the base and `new` after the change. */
    private const array SOURCES = [
        'Entry' => <<<'PHP'
            <?php
            namespace App\Ledgers;

            use Illuminate\Database\Eloquent\Model;

            class Entry extends Model
            {
                use Stamps;

                protected static function booted(): void
                {
                    self::saved(fn () => Seal::press('@booted@'));
                }

                protected function casts(): array
                {
                    return ['@casts@' => 'integer'];
                }

                protected function serializeDate(\DateTimeInterface $date): string
                {
                    return '@serializeDate@';
                }

                public function ledgerLine(): string
                {
                    return '@ledgerLine@';
                }

                public function ribbonColour(): string
                {
                    return Ribbon::colour();
                }
            }
            PHP,
        'Stamps' => <<<'PHP'
            <?php
            namespace App\Ledgers;

            trait Stamps
            {
                protected static function bootStamps(): void
                {
                    $stamp = '@bootStamps@';
                }

                public function getMorphClass(): string
                {
                    return '@getMorphClass@';
                }
            }
            PHP,
        'Seal' => <<<'PHP'
            <?php
            namespace App\Ledgers;

            final class Seal
            {
                public static function press(string $text): string
                {
                    return $text . '@press@';
                }
            }
            PHP,
        'Ribbon' => <<<'PHP'
            <?php
            namespace App\Ledgers;

            final class Ribbon
            {
                public static function colour(): string
                {
                    return '@colour@';
                }
            }
            PHP,
        'EntryEvents' => <<<'PHP'
            <?php
            namespace App\Ledgers;

            final class EntryEvents
            {
                public function register(): void
                {
                    Entry::saved(fn () => Ribbon::colour());
                }
            }
            PHP,
        'Invoice' => <<<'PHP'
            <?php
            namespace App\Ledgers;

            class Invoice extends Entry
            {
                public function getRouteKeyName(): string
                {
                    return '@getRouteKeyName@';
                }
            }
            PHP,
        'CreditInvoice' => <<<'PHP'
            <?php
            namespace App\Ledgers;

            final class CreditInvoice extends Invoice
            {
            }
            PHP,
        // A method that no other method calls has no node in the graph, so this class calls both.
        'Archive' => <<<'PHP'
            <?php
            namespace App\Ledgers;

            final class Archive
            {
                public function receiptLine(): string
                {
                    return new Receipt()->ledgerLine();
                }

                public function entryLine(): string
                {
                    return new Entry()->ledgerLine();
                }
            }
            PHP,
        'Receipt' => <<<'PHP'
            <?php
            namespace App\Ledgers;

            use Illuminate\Database\Eloquent\Model;

            final class Receipt extends Model
            {
                public function ledgerLine(): string
                {
                    return 'receipt';
                }
            }
            PHP,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (array_keys(self::SOURCES) as $class) {
            $this->write("app/Ledgers/{$class}.php", $this->source($class));
        }

        foreach (['Entry', 'Invoice', 'CreditInvoice', 'Receipt'] as $model) {
            $this->writeTest("{$model}StoreTest", $model, "expect({$model}::query()->create())->not->toBeNull()");
        }

        $this->autoload('App\\Ledgers\\', 'app/Ledgers/');
        $this->autoload('Database\\Factories\\Ledgers\\', 'database/factories/Ledgers/');
    }

    /** @return Iterator<string, array{string, string}> */
    public static function membersThatRunWithoutTheirName(): Iterator
    {
        yield 'a boot hook of the parent' => ['Entry', 'booted'];
        yield 'the casts of the parent' => ['Entry', 'casts'];
        yield 'a method of the parent that the framework calls' => ['Entry', 'serializeDate'];
        yield 'a boot hook of a trait of the parent' => ['Stamps', 'bootStamps'];
        yield 'a method of a trait of the parent that the framework calls' => ['Stamps', 'getMorphClass'];
        yield 'a method that a boot hook of the parent calls' => ['Seal', 'press'];
    }

    #[Test]
    #[DataProvider('membersThatRunWithoutTheirName')]
    public function a_test_that_imports_only_a_child_is_selected(string $class, string $member): void
    {
        $this->changeMember($class, $member);

        $this->assertSelects('CreditInvoiceStoreTest', 'EntryStoreTest', 'InvoiceStoreTest');
    }

    #[Test]
    public function a_test_that_builds_only_a_child_through_its_factory_class_is_selected(): void
    {
        $this->write('database/factories/Ledgers/InvoiceFactory.php', <<<'PHP'
            <?php
            namespace Database\Factories\Ledgers;

            use App\Ledgers\Invoice;
            use Illuminate\Database\Eloquent\Factories\Factory;

            final class InvoiceFactory extends Factory
            {
                protected $model = Invoice::class;

                public function definition(): array
                {
                    return [];
                }
            }
            PHP);
        $this->write('tests/Feature/InvoiceFactoryTest.php', "<?php\nuse Database\\Factories\\Ledgers\\InvoiceFactory;\nit('works', fn () => expect(InvoiceFactory::new()->create())->not->toBeNull());\n");
        $this->changeMember('Entry', 'booted');

        $this->assertSelects('CreditInvoiceStoreTest', 'EntryStoreTest', 'InvoiceFactoryTest', 'InvoiceStoreTest');
    }

    #[Test]
    public function a_test_of_a_child_must_use_a_changed_method_that_only_runs_by_name(): void
    {
        // `Receipt` has a method of the same name, so the name alone selects nothing.
        $this->writeTest('InvoiceLineTest', 'Invoice', "expect(new Invoice()->ledgerLine())->toBe('new')");
        $this->writeTest('ReceiptLineTest', 'Receipt', "expect(new Receipt()->ledgerLine())->toBe('receipt')");
        $this->changeMember('Entry', 'ledgerLine');

        $this->assertSelects('InvoiceLineTest');
        $this->assertStringContainsString('  - it imports App\Ledgers\Invoice (it extends a class the change involves)', $this->explain('tests/Feature/InvoiceLineTest.php'));
        $this->assertStringContainsString('  - it imports or builds App\Ledgers\Invoice (it extends a class the change involves), but uses no member that changed or reaches the change: ledgerLine', $this->explain('tests/Feature/InvoiceStoreTest.php'));
    }

    #[Test]
    public function a_handler_that_another_class_registers_on_the_parent_does_not_count_for_a_child(): void
    {
        // Eloquent fires `saved` under the name of `Invoice`, so the handler on `Entry` does not run.
        $this->writeTest('InvoiceRibbonTest', 'Invoice', "expect(new Invoice()->ribbonColour())->toBe('new')");
        $this->changeMember('Ribbon', 'colour');

        $this->assertSelects('EntryStoreTest', 'InvoiceRibbonTest');
    }

    #[Test]
    public function a_test_that_imports_only_the_parent_is_not_selected_for_a_change_to_a_child(): void
    {
        $this->changeMember('Invoice', 'getRouteKeyName');

        $this->assertSelects('CreditInvoiceStoreTest', 'InvoiceStoreTest');
    }

    private function assertSelects(string ...$tests): void
    {
        $files = array_map(static fn (string $test): string => "tests/Feature/{$test}.php", array_values($tests));

        $this->assertSame(['exit' => 0, 'tests' => $files, 'reasons' => []], $this->select());
    }

    private function changeMember(string $class, string $member): void
    {
        $this->change(["app/Ledgers/{$class}.php" => [$this->source($class), $this->source($class, $member)]]);
    }

    private function source(string $class, string $changed = ''): string
    {
        return preg_replace('/@\w+@/', 'old', str_replace("@{$changed}@", 'new', self::SOURCES[$class])) . "\n";
    }

    private function writeTest(string $name, string $class, string $expectation): void
    {
        $this->write("tests/Feature/{$name}.php", "<?php\nuse App\\Ledgers\\{$class};\nit('works', fn () => {$expectation});\n");
    }
}
