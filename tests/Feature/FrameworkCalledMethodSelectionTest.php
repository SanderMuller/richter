<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A new method has no caller in the old code, unless Laravel or PHP looks for its name. Then the code
 * that already ran runs the new method, and the change selects the tests that an edit of the method
 * selects.
 */
final class FrameworkCalledMethodSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    private const string SHELF = "<?php\nnamespace App\\Shelves;\n\n";

    /** @return Iterator<string, array{string, string, string, array<string, string>, string}> the changed class, its head without the new method, the new method, other classes, what the tested code runs */
    public static function methods(): Iterator
    {
        yield 'the constructor' => ['ShelfLabel', "final class ShelfLabel\n{\n", 'public function __construct() { $this->open(); }', [], 'return new ShelfLabel()->open();'];
        yield 'a magic method' => ['ShelfText', "final class ShelfText\n{\n", 'public function __toString(): string { return "x"; }', [], 'return new ShelfText()->open();'];
        yield 'the render() of an exception' => ['ShelfIsFull', "final class ShelfIsFull extends \\RuntimeException\n{\n", 'public function render(): string { return "full"; }', [], 'throw new ShelfIsFull();'];
        yield 'the render() of an exception that throw_if() builds' => ['ShelfIsShut', "final class ShelfIsShut extends \\RuntimeException\n{\n", 'public function render(): string { return "shut"; }', [], 'throw_if(true, ShelfIsShut::class);'];
        yield 'the render() of an exception that throw_unless() gets by name' => ['ShelfIsLost', "final class ShelfIsLost extends \\RuntimeException\n{\n", 'public function render(): string { return "lost"; }', [], 'throw_unless(exception: ShelfIsLost::class, condition: false);'];
        yield 'the report() of an exception with an app parent' => ['ShelfIsGone', "final class ShelfIsGone extends ShelfException\n{\n", 'public function report(): void {}', ['ShelfException' => "abstract class ShelfException extends \\RuntimeException\n{\n}\n"], 'throw new ShelfIsGone();'];
        yield 'the middleware() of a job' => ['SortShelf', "final class SortShelf implements \\Illuminate\\Contracts\\Queue\\ShouldQueue\n{\n    use \\Illuminate\\Foundation\\Bus\\Dispatchable;\n\n    public function handle(): void {}\n\n", 'public function middleware(): array { return []; }', [], 'SortShelf::dispatch();'];
        yield 'the failed() of a job' => ['DustShelf', "final class DustShelf implements \\Illuminate\\Contracts\\Queue\\ShouldQueue\n{\n    public function handle(): void {}\n\n", 'public function failed(): void {}', [], 'dispatch(new DustShelf());'];
    }

    /** @param  array<string, string>  $classes */
    #[DataProvider('methods')]
    #[Test]
    public function a_new_method_that_laravel_calls_selects_the_tests_of_the_code_that_runs_it(string $class, string $head, string $method, array $classes, string $code): void
    {
        foreach ($classes as $name => $source) {
            $this->write("app/Shelves/{$name}.php", self::SHELF . $source);
        }

        $this->write('app/Shelves/UseShelf.php', self::SHELF . "final class UseShelf\n{\n    public function execute(): mixed\n    {\n        {$code}\n    }\n}\n");
        $this->write('tests/Feature/UseShelfTest.php', "<?php\nuse App\\Shelves\\UseShelf;\nit('uses a shelf', fn () => new UseShelf()->execute());\n");
        $this->write('tests/Feature/UnrelatedTest.php', "<?php\nit('adds', fn () => expect(1 + 1)->toBe(2));\n");
        $this->autoload('App\\Shelves\\', 'app/Shelves/');
        $base = self::SHELF . $head . "    public function open(): int\n    {\n        return 1;\n    }\n";

        $this->rewrite(["app/Shelves/{$class}.php" => [$base . "}\n", $base . "\n    {$method}\n}\n"]]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/UseShelfTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_new_handler_of_an_observer_selects_the_tests_of_the_code_that_saves_the_model(): void
    {
        $observer = "<?php\nnamespace App\\Observers;\n\nfinal class ShelfObserver\n{\n    public function deleted(): void\n    {\n    }\n";
        $this->write('app/Models/Shelf.php', "<?php\nnamespace App\\Models;\n\nuse App\\Observers\\ShelfObserver;\nuse Illuminate\\Database\\Eloquent\\Attributes\\ObservedBy;\nuse Illuminate\\Database\\Eloquent\\Model;\n\n#[ObservedBy(ShelfObserver::class)]\nfinal class Shelf extends Model\n{\n}\n");
        $this->write('app/Shelves/AddShelf.php', self::SHELF . "use App\\Models\\Shelf;\n\nfinal class AddShelf\n{\n    public function execute(): Shelf\n    {\n        return Shelf::create(['name' => 'a']);\n    }\n}\n");
        $this->write('tests/Feature/AddShelfTest.php', "<?php\nuse App\\Shelves\\AddShelf;\nit('adds a shelf', fn () => new AddShelf()->execute());\n");
        $this->autoload('App\\Models\\Shelf', 'app/Models/Shelf');
        $this->autoload('App\\Observers\\Shelf', 'app/Observers/Shelf');

        $this->rewrite(['app/Observers/ShelfObserver.php' => [$observer . "}\n", $observer . "\n    public function saved(): void\n    {\n    }\n}\n"]]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/AddShelfTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function new_rules_of_a_form_request_select_the_tests_of_its_route(): void
    {
        $request = "<?php\nnamespace App\\Http\\Requests;\n\nuse Illuminate\\Foundation\\Http\\FormRequest;\n\nfinal class StoreShelfRequest extends FormRequest\n{\n";
        $this->write('app/Http/Controllers/ShelfController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Http\\Requests\\StoreShelfRequest;\n\nfinal class ShelfController\n{\n    public function store(StoreShelfRequest \$request): string\n    {\n        return 'stored';\n    }\n}\n");
        $this->write('routes/web.php', "<?php\nuse App\\Http\\Controllers\\ShelfController;\nuse Illuminate\\Support\\Facades\\Route;\nRoute::post('/shelves', [ShelfController::class, 'store']);\n");
        $this->write('tests/Feature/StoreShelfTest.php', "<?php\nit('stores', fn () => \$this->post('/shelves')->assertOk());\n");

        $this->rewrite(['app/Http/Requests/StoreShelfRequest.php' => [$request . "}\n", $request . "    public function rules(): array\n    {\n        return ['name' => 'required'];\n    }\n}\n"]]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/StoreShelfTest.php'], 'reasons' => []], $this->select());
    }

    /** @return Iterator<string, array{0: string, 1: list<string>, 2?: string, 3?: string, 4?: string}> a column of the migration, the selected tests, the accessor, the type of the column, and the name of its argument */
    public static function columns(): Iterator
    {
        yield 'a column of a migration' => ['isbn', ['tests/Feature/FindShelfTest.php']];
        yield 'a new name' => ['title', []];
        yield 'the type column of a morph relation' => ['isbn', ['tests/Feature/FindShelfTest.php'], 'isbnType', 'nullableMorphs'];
        yield 'a morph relation with a named argument' => ['isbn', ['tests/Feature/FindShelfTest.php'], 'isbnType', 'morphs', 'name: '];
        yield 'a new name that ends as a morph column' => ['isbn', [], 'isbnType'];
    }

    /** @param  list<string>  $tests */
    #[DataProvider('columns')]
    #[Test]
    public function a_new_accessor_selects_the_tests_that_load_the_model_when_it_replaces_a_column(string $column, array $tests, string $accessor = 'isbn', string $type = 'string', string $argument = ''): void
    {
        $model = "<?php\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Casts\\Attribute;\nuse Illuminate\\Database\\Eloquent\\Model;\n\nfinal class Shelf extends Model\n{\n";
        $this->write('database/migrations/2026_01_01_000000_create_shelves.php', "<?php\nreturn new class { public function up(): void { Schema::create('shelves', fn (\$table) => \$table->{$type}({$argument}'{$column}')); } };\n");
        $this->write('app/Shelves/FindShelf.php', self::SHELF . "use App\\Models\\Shelf;\n\nfinal class FindShelf\n{\n    public function execute(): ?Shelf\n    {\n        return Shelf::find(1);\n    }\n}\n");
        $this->write('tests/Feature/FindShelfTest.php', "<?php\nuse App\\Shelves\\FindShelf;\nit('finds a shelf', fn () => new FindShelf()->execute());\n");
        $this->autoload('App\\Models\\Shelf', 'app/Models/Shelf');

        $this->rewrite(['app/Models/Shelf.php' => [$model . "}\n", $model . "    protected function {$accessor}(): Attribute\n    {\n        return Attribute::get(static fn (): string => 'x');\n    }\n}\n"]]);

        $this->assertSame(['exit' => 0, 'tests' => $tests, 'reasons' => []], $this->select());
    }
}
