<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Illuminate\Support\Facades\File;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Analysis\UntracedUses;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Tests\TestCase;

/** Whether a source file uses `total()` where the graph shows no call to a method of that name. */
final class UntracedUsesTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/richter-uses-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    /** @return Iterator<string, array{string, string}> */
    public static function untracedUses(): Iterator
    {
        yield 'a call on an untyped value' => ['app/Reports/Daily.php', '<?php function daily($till) { return $till->total(); }'];
        yield 'a nullsafe call' => ['app/Reports/Daily.php', '<?php function daily($till) { return $till?->total(); }'];
        yield 'a first-class callable' => ['app/Reports/Daily.php', '<?php function daily($till) { return $till->total(...); }'];
        yield 'a static call' => ['routes/web.php', '<?php Route::get("/", fn () => Till::total());'];
        yield 'a callable array' => ['app/Reports/Daily.php', "<?php return [\$till, 'total'];"];
        yield 'a callable string' => ['config/reports.php', "<?php return ['daily' => 'App\\\\Tills\\\\Till::total'];"];
        yield 'a Blade view' => ['resources/views/till/show.blade.php', '<p>{{ $till->total() }}</p>'];
        yield 'a factory' => ['database/factories/TillFactory.php', '<?php return $till->total();'];
        yield 'a callable string with an at sign' => ['app/Reports/Daily.php', "<?php Event::listen('x', 'App\\\\Tills\\\\Till@total');"];
        yield 'a name in double quotes' => ['app/Reports/Daily.php', '<?php return [$till, "total"];'];
    }

    #[Test]
    #[DataProvider('untracedUses')]
    public function a_use_without_an_edge_is_found(string $file, string $source): void
    {
        $this->assertTrue($this->uses([$file => $source], []));
    }

    /** @return Iterator<string, array{string, string, list<array{source: string, target: string, type: string}>}> */
    public static function explainedUses(): Iterator
    {
        $call = static fn (string $source, string $target = 'App\Tills\Till::total', string $type = 'instance-call'): array => [['source' => $source, 'target' => $target, 'type' => $type]];

        yield 'a call the graph shows' => ['app/Reports/Daily.php', self::daily('$till->total()'), $call('App\Reports\Daily::run')];
        yield 'a call to the method of another class' => ['app/Reports/Daily.php', self::daily('$cart->total()'), $call('App\Reports\Daily::run', 'App\Carts\Cart::total')];
        yield 'a call in a view the graph shows' => ['resources/views/till/show.blade.php', '{{ $till->total() }}', $call('view::blade__till.show')];
        yield 'a comment' => ['app/Reports/Daily.php', "<?php\n/** {@see Till::total()} */\n// \$till->total()\nreturn 1;", []];
        yield 'a test' => ['tests/Unit/TillTest.php', '<?php return $till->total();', []];
        yield 'a property' => ['app/Reports/Daily.php', '<?php return $till->total + $total;', []];
        yield 'a longer name' => ['app/Reports/Daily.php', "<?php return \$till->totals() . 'subtotal';", []];
    }

    /** @param  list<array{source: string, target: string, type: string}>  $edges */
    #[Test]
    #[DataProvider('explainedUses')]
    public function a_use_with_an_edge_and_a_mention_that_runs_nothing_are_not_found(string $file, string $source, array $edges): void
    {
        $this->assertFalse($this->uses([$file => $source], $edges));
    }

    #[Test]
    public function a_call_the_graph_shows_does_not_explain_a_call_in_another_method(): void
    {
        $edges = [['source' => 'App\Reports\Daily::run', 'target' => 'App\Carts\Cart::total', 'type' => 'instance-call']];

        $this->assertFalse($this->uses(['app/Reports/Daily.php' => self::daily('$cart->total()', '1')], $edges));
        $this->assertFalse($this->uses(['app/Reports/Daily.php' => self::daily("['total' => \$cart->total()]", '1')], $edges));
        $this->assertTrue($this->uses(['app/Reports/Daily.php' => self::daily('$cart->total()', '$till->total()')], $edges));
        $this->assertTrue($this->uses(['app/Reports/Daily.php' => self::daily('$cart->total()', "array_map([\$till, 'total'], \$rows)")], $edges));
    }

    #[Test]
    public function a_use_in_another_autoload_root_is_found(): void
    {
        $composer = '{"autoload":{"psr-4":{"App\\\\":"app/","Modules\\\\":"modules/"}}}';

        $this->assertTrue($this->uses(['composer.json' => $composer, 'modules/Daily.php' => '<?php return $till->total();'], []));
    }

    #[Test]
    public function a_method_that_passes_the_call_on_to_one_of_the_same_name_is_explained(): void
    {
        $edges = [
            ['source' => 'App\Reports\Daily::total', 'target' => 'App\Carts\Cart::total', 'type' => 'instance-call'],
            ['source' => 'App\Reports\Weekly::run', 'target' => 'App\Reports\Daily::total', 'type' => 'instance-call'],
        ];
        $source = "<?php\nnamespace App\\Reports;\nfinal class Daily { public function total() { return \$this->cart->total(); } }";

        $this->assertFalse($this->uses(['app/Reports/Daily.php' => $source], $edges));
    }

    /** @return Iterator<string, array{string, bool}> */
    public static function usesOfAName(): Iterator
    {
        yield 'a call on a value' => ['$till->total()', true];
        yield 'a nullsafe call' => ['$till?->total()', true];
        yield 'a callable array' => ["array_map([\$till, 'total'], \$rows)", true];
        yield 'a static call, which names its class' => ['\Vendor\Till::total()', false];
        yield 'a word' => ["\$kind === 'total'", false];
    }

    #[Test]
    #[DataProvider('usesOfAName')]
    public function only_a_call_on_a_value_counts_as_an_untraced_call(string $use, bool $isCall): void
    {
        $this->assertTrue($this->uses(['app/Reports/Daily.php' => self::daily($use)], []));
        $this->assertSame($isCall, $this->index([])->hasCallOf('total'));
    }

    #[Test]
    public function an_edge_that_only_says_where_a_member_lives_explains_no_use(): void
    {
        $edges = [['source' => 'App\Reports\Daily', 'target' => 'App\Reports\Daily::total', 'type' => 'declares']];

        $this->assertTrue($this->uses(['app/Reports/Daily.php' => self::daily('$till->total()')], $edges));
    }

    private static function daily(string $run, string $other = '0'): string
    {
        return "<?php\nnamespace App\\Reports;\n\nfinal class Daily\n{\n    public function run()\n    {\n        return {$run};\n    }\n\n    public function other() { return {$other}; }\n}\n";
    }

    /**
     * @param  array<string, string>  $files
     * @param  list<array{source: string, target: string, type: string}>  $edges
     */
    private function uses(array $files, array $edges): bool
    {
        foreach ($files as $file => $source) {
            File::ensureDirectoryExists(dirname("{$this->root}/{$file}"));
            File::put("{$this->root}/{$file}", $source);
        }

        return $this->index($edges)->hasUseOf('total');
    }

    /** @param  list<array{source: string, target: string, type: string}>  $edges */
    private function index(array $edges): UntracedUses
    {
        return new UntracedUses(new CodeGraph($edges, hasUnparseableFiles: false), $this->root);
    }
}
