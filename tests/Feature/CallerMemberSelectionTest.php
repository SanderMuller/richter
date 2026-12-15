<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * `Till::total()` changes, and one method of `Counter` calls it. Every test here imports `Counter`.
 * Only the ones that use that method, or another reached method, run the change.
 */
final class CallerMemberSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    protected function setUp(): void
    {
        parent::setUp();

        $this->write('app/Tills/Counter.php', <<<'PHP'
            <?php
            namespace App\Tills;

            final class Counter
            {
                public Drawer $drawer;

                public function sellTicket(): int
                {
                    return Till::total();
                }

                public function label(): string
                {
                    return 'counter';
                }
            }
            PHP);
        $this->write('app/Tills/Drawer.php', <<<'PHP'
            <?php
            namespace App\Tills;

            final class Drawer
            {
                public function settleDrawer(): int
                {
                    return Till::total();
                }
            }
            PHP);
        $this->write('tests/Support/SellsTickets.php', <<<'PHP'
            <?php
            namespace Tests\Support;

            trait SellsTickets
            {
                protected function sell(object $counter): int
                {
                    return $counter->sellTicket();
                }
            }
            PHP);
        $this->writeTest('CounterSaleTest', 'expect(new Counter()->sellTicket())->toBe(1)');
        $this->writeTest('CounterLabelTest', "expect(new Counter()->label())->toBe('counter')");
        $this->writeTest('CounterDrawerTest', 'expect(new Counter()->drawer->settleDrawer())->toBe(1)');
        $this->writeTest('CounterSupportTest', 'expect($this->sell(new Counter()))->toBe(1)', "uses(Tests\\Support\\SellsTickets::class);\n");

        $this->autoload('App\\Tills\\', 'app/Tills/');
    }

    #[Test]
    public function a_test_that_imports_a_caller_is_selected_when_it_uses_a_reached_member(): void
    {
        $this->changeTotal();

        $this->assertSame(
            ['exit' => 0, 'tests' => ['tests/Feature/CounterDrawerTest.php', 'tests/Feature/CounterSaleTest.php', 'tests/Feature/CounterSupportTest.php'], 'reasons' => []],
            $this->select(),
        );
    }

    #[Test]
    public function every_import_of_a_caller_counts_when_the_selection_is_not_determinable(): void
    {
        // A file that does not parse can hold another way to the change.
        $this->write('app/Tills/Broken.php', <<<'PHP'
            <?php
            namespace App\Tills;

            final class Broken {
            PHP);
        $this->changeTotal();

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertContains('tests/Feature/CounterLabelTest.php', $result['tests']);
    }

    #[Test]
    public function a_test_that_uses_a_support_file_that_calls_a_reached_method_of_another_class_is_selected(): void
    {
        $this->write('tests/Support/SettlesDrawers.php', <<<'PHP'
            <?php
            namespace Tests\Support;

            trait SettlesDrawers
            {
                protected function settle(object $drawer): int
                {
                    return $drawer->settleDrawer();
                }
            }
            PHP);
        $this->writeTest('CounterSettleTest', 'expect($this->settle(new Counter()->drawer))->toBe(1)', "uses(Tests\\Support\\SettlesDrawers::class);\n");
        $this->changeTotal();
        $this->assertContains('tests/Feature/CounterSettleTest.php', $this->select()['tests']);
    }

    #[Test]
    public function explain_names_the_members_the_test_does_not_use(): void
    {
        $this->changeTotal();

        $output = $this->explain('tests/Feature/CounterLabelTest.php');

        $this->assertStringContainsString('tests/Feature/CounterLabelTest.php is NOT in the selection.', $output);
        $this->assertStringContainsString('  - it imports or builds App\Tills\Counter (a caller of the change), but uses no member that reaches the change: sellTicket', $output);

        $document = json_decode($this->explain('tests/Feature/CounterLabelTest.php', ['--json' => true]), associative: true);

        $this->assertIsArray($document);
        $this->assertSame('import-not-used', $document['notSelected'] ?? null);
        $this->assertSame([['class' => 'App\Tills\Counter', 'origin' => 'caller', 'members' => ['sellTicket']]], $document['unusedImports'] ?? null);
    }

    private function writeTest(string $name, string $expectation, string $head = ''): void
    {
        $this->write("tests/Feature/{$name}.php", "<?php\nuse App\\Tills\\Counter;\n{$head}it('works', fn () => {$expectation});\n");
    }

    /** `Till::total()` changes the number it returns. */
    private function changeTotal(): void
    {
        $till = static fn (int $total): string => "<?php\nnamespace App\\Tills;\n\nfinal class Till\n{\n    public static function total(): int\n    {\n        return {$total};\n    }\n}\n";
        $this->change(['app/Tills/Till.php' => [$till(0), $till(1)]]);
    }
}
