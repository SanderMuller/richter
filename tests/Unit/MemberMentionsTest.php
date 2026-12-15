<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Illuminate\Support\Facades\File;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Analysis\TestReferenceIndex;
use SanderMuller\Richter\Tests\TestCase;

/** Which tests use a member name. The files are on disk, because their source is read on demand. */
final class MemberMentionsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/richter-mentions-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    /** @return Iterator<string, array{string, bool}> */
    public static function sources(): Iterator
    {
        yield 'a call' => ['$counter->sell();', true];
        yield 'a static call' => ['Counter::sell();', true];
        yield 'a property read' => ['$counter->sell;', true];
        yield 'a string' => ['$mock->shouldReceive("sell");', true];
        yield 'a word in a string' => ['$post->load("sell.lines");', true];
        yield 'the second name' => ['$counter->refund();', true];
        yield 'a call by a dynamic name' => ['$counter->$method();', true];
        yield 'a call by an expression' => ['$counter->{$method}();', true];
        yield 'a static call by a dynamic name' => ['Counter::$method();', true];
        yield 'a static call by an expression' => ['Counter::{$method}();', true];
        yield 'another method' => ['$counter->open();', false];
        yield 'a longer name' => ['$counter->sellAll(); $counter->resell();', false];
        yield 'a variable of the name' => ['$sell = 1;', false];
        yield 'another case' => ['$counter->Sell();', false];
        yield 'a dynamic property read' => ['$counter->$property;', false];
    }

    #[Test]
    #[DataProvider('sources')]
    public function a_test_counts_when_it_writes_one_of_the_names(string $body, bool $counts): void
    {
        $this->assertSame($counts ? ['tests/CounterTest.php'] : [], $this->mentioning(['tests/CounterTest.php' => "<?php {$body}"]));
    }

    #[Test]
    public function a_support_file_counts_for_the_tests_that_use_it(): void
    {
        $found = $this->mentioning([
            'tests/Support/SellsTickets.php' => "<?php\nnamespace Tests\\Support;\ntrait SellsTickets\n{\n    protected function go(\$counter): void { \$counter->sell(); }\n}\n",
            'tests/KioskTestCase.php' => "<?php\nnamespace Tests;\nabstract class KioskTestCase\n{\n    use Support\\SellsTickets;\n}\n",
            'tests/CounterTest.php' => "<?php\nnamespace Tests;\nclass CounterTest extends KioskTestCase { function test() { \$this->go(1); } }\n",
            'tests/OtherTest.php' => "<?php\nnamespace Tests;\nclass OtherTest { }\n",
        ]);

        $this->assertSame(['tests/CounterTest.php'], $found);
    }

    #[Test]
    public function an_abstract_base_class_named_as_a_test_counts_for_the_tests_that_extend_it(): void
    {
        $found = $this->mentioning([
            'tests/DeskTest.php' => "<?php\nnamespace Tests;\nabstract class DeskTest { function go(\$counter) { \$counter->sell(); } }\n",
            'tests/CounterTest.php' => "<?php\nnamespace Tests;\nclass CounterTest extends DeskTest { }\n",
            'tests/OtherTest.php' => "<?php\nnamespace Tests;\nclass OtherTest { }\n",
        ]);

        $this->assertSame(['tests/CounterTest.php', 'tests/DeskTest.php'], $found);
    }

    #[Test]
    public function a_test_that_another_test_extends_counts_for_it(): void
    {
        $found = $this->mentioning([
            'tests/DeskTest.php' => "<?php\nnamespace Tests;\nclass DeskTest { function go() { \$this->counter()->sell(); } }\n",
            'tests/CounterTest.php' => "<?php\nnamespace Tests;\nfinal class CounterTest extends DeskTest { }\n",
            'tests/KioskTest.php' => "<?php\nnamespace Tests\\Kiosks;\nuse Tests\\DeskTest as Base;\nclass KioskTest extends Base { }\n",
            'tests/OtherTest.php' => "<?php\nnamespace Tests;\nclass OtherTest { }\n",
        ]);

        $this->assertSame(['tests/CounterTest.php', 'tests/DeskTest.php', 'tests/KioskTest.php'], $found);
    }

    #[Test]
    public function a_support_file_whose_users_cannot_be_listed_makes_every_test_count(): void
    {
        $found = $this->mentioning([
            'tests/Pest.php' => "<?php\nuses(Tests\\KioskTestCase::class)->in('Feature');\n",
            'tests/KioskTestCase.php' => "<?php\nnamespace Tests;\nabstract class KioskTestCase { function go(\$counter) { \$counter->sell(); } }\n",
            'tests/OtherTest.php' => "<?php\nit('opens', fn () => true);\n",
        ]);

        $this->assertSame(['tests/OtherTest.php'], $found);
    }

    #[Test]
    public function a_test_that_cannot_be_read_counts(): void
    {
        $index = new TestReferenceIndex($this->root);
        $index->addSource('<?php $counter->open();', 'tests/GoneTest.php');

        $this->assertSame(['tests/GoneTest.php'], $index->testsMentioning(['tests/GoneTest.php'], ['sell']));
    }

    /**
     * @param  array<string, string>  $files
     * @return list<string> the runnable files that use `sell` or `refund`
     */
    private function mentioning(array $files): array
    {
        foreach ($files as $file => $source) {
            File::ensureDirectoryExists(dirname("{$this->root}/{$file}"));
            File::put("{$this->root}/{$file}", $source);
        }

        $found = TestReferenceIndex::fromTests("{$this->root}/tests", $this->root)
            ->testsMentioning(TestReferenceIndex::runnableOnly(array_keys($files)), ['sell', 'refund']);
        sort($found);

        return $found;
    }
}
