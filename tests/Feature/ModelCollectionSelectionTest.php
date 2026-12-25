<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * Eloquent builds a model's custom collection and query builder for every list and every query of
 * the model, and no call site names either class. A change to one selects the tests of the code that
 * calls the changed method, or, where no code does, the tests of the model and of the relations that
 * load it. {@see CustomBuilderSelectionTest} covers a method that Eloquent calls.
 */
final class ModelCollectionSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    private const string NAMED_BUILDER = 'protected static string $builder = BookBuilder::class;';

    protected function setUp(): void
    {
        parent::setUp();

        $this->write('app/Models/Shelf.php', "<?php\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Model;\nuse Illuminate\\Database\\Eloquent\\Relations\\HasMany;\n\nfinal class Shelf extends Model\n{\n    public function books(): HasMany\n    {\n        return \$this->hasMany(Book::class);\n    }\n}\n");
        $this->write('app/Http/Controllers/ShelfController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\Shelf;\n\nfinal class ShelfController\n{\n    public function show(Shelf \$shelf): string\n    {\n        return implode(', ', \$shelf->books->titles());\n    }\n}\n");
        $this->write('routes/web.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/shelves/{shelf}', [\\App\\Http\\Controllers\\ShelfController::class, 'show'])->name('shelves.show');\n");
        Route::get('/shelves/{shelf}', static fn (): string => '')->name('shelves.show');
        $this->write('tests/Feature/ShelfPageTest.php', "<?php\nit('shows a shelf', fn () => \$this->get(route('shelves.show', 1))->assertOk());\n");
        $this->write('tests/Feature/BookTest.php', "<?php\nuse App\\Models\\Book;\nit('builds a book', fn () => expect(new Book())->toBeInstanceOf(Book::class));\n");
        $this->write('tests/Feature/OtherTest.php', "<?php\nit('runs', fn () => expect(true)->toBeTrue());\n");
        $this->autoload('App\\Models\\', 'app/Models/');
        $this->autoload('App\\Builders\\', 'app/Builders/');
        $this->autoload('App\\Collections\\', 'app/Collections/');
    }

    /** A book that names its collection in an attribute and its query builder in a property. */
    private function book(): void
    {
        $this->write('app/Models/Book.php', "<?php\nnamespace App\\Models;\n\nuse App\\Builders\\BookBuilder;\nuse App\\Collections\\BookCollection;\nuse Illuminate\\Database\\Eloquent\\Attributes\\CollectedBy;\nuse Illuminate\\Database\\Eloquent\\Model;\n\n#[CollectedBy(BookCollection::class)]\nfinal class Book extends Model\n{\n    protected static string \$builder = BookBuilder::class;\n}\n");
    }

    private function collection(string $key): string
    {
        return "<?php\nnamespace App\\Collections;\n\nuse Illuminate\\Database\\Eloquent\\Collection;\n\nfinal class BookCollection extends Collection\n{\n    /** @return list<string> */\n    public function titles(): array\n    {\n        return \$this->pluck('{$key}')->all();\n    }\n}\n";
    }

    /** @param  string  $table  the table the builder's override of the package `get()` reads */
    private function builder(string $column, string $table = 'books'): string
    {
        return "<?php\nnamespace App\\Builders;\n\nuse Illuminate\\Database\\Eloquent\\Builder;\n\nfinal class BookBuilder extends Builder\n{\n    public function whereShelved(): static\n    {\n        return \$this->whereNotNull('{$column}');\n    }\n\n    public function get(\$columns = ['*'])\n    {\n        return parent::get(\$columns)->each(fn () => '{$table}');\n    }\n}\n";
    }

    private function factory(string $model, string $definition): string
    {
        return "<?php\nnamespace Database\\Factories;\n\nuse App\\Models\\{$model};\nuse Illuminate\\Database\\Eloquent\\Factories\\Factory;\n\nfinal class {$model}Factory extends Factory\n{\n    protected \$model = {$model}::class;\n\n    public function definition(): array\n    {\n        return {$definition};\n    }\n}\n";
    }

    #[Test]
    public function a_changed_collection_method_selects_the_tests_of_the_code_that_calls_it_and_not_each_test_of_the_model(): void
    {
        $this->book();
        $this->write('app/Builders/BookBuilder.php', $this->builder('shelf_id'));
        $this->change(['app/Collections/BookCollection.php' => [$this->collection('title'), $this->collection('name')]]);

        $result = $this->select();

        $this->assertSame([], $result['reasons']);
        $this->assertSame(0, $result['exit']);
        $this->assertSame(['tests/Feature/ShelfPageTest.php'], $result['tests']);
    }

    #[Test]
    public function a_builder_that_a_parent_model_names_selects_the_tests_of_the_child_model(): void
    {
        $this->write('app/Models/BaseModel.php', "<?php\nnamespace App\\Models;\n\nuse App\\Builders\\BookBuilder;\nuse Illuminate\\Database\\Eloquent\\Model;\n\nabstract class BaseModel extends Model\n{\n    protected static string \$builder = BookBuilder::class;\n}\n");
        $this->write('app/Models/Book.php', "<?php\nnamespace App\\Models;\n\nfinal class Book extends BaseModel {}\n");
        $this->write('app/Collections/BookCollection.php', $this->collection('title'));
        $this->change(['app/Builders/BookBuilder.php' => [$this->builder('shelf_id'), $this->builder('shelved_at')]]);

        $result = $this->select();

        $this->assertSame([], $result['reasons']);
        $this->assertSame(0, $result['exit']);
        $this->assertEqualsCanonicalizing(['tests/Feature/BookTest.php', 'tests/Feature/ShelfPageTest.php'], $result['tests']);
    }

    /** @return Iterator<string, array{string}> */
    public static function builderCalls(): Iterator
    {
        yield 'on a query' => ['Book::query()->latest()->whereShelved()->count()'];
        yield 'on the model, which passes it to a query' => ['Book::whereShelved()->count()'];
    }

    #[Test]
    #[DataProvider('builderCalls')]
    public function a_changed_builder_method_selects_the_tests_of_the_code_that_calls_it(string $call): void
    {
        $this->book();
        $this->write('app/Collections/BookCollection.php', $this->collection('title'));
        $this->write('app/Http/Controllers/ShelvedController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\Book;\n\nfinal class ShelvedController\n{\n    public function index(): int\n    {\n        return {$call};\n    }\n}\n");
        $this->write('routes/web.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/shelves/{shelf}', [\\App\\Http\\Controllers\\ShelfController::class, 'show'])->name('shelves.show');\nRoute::get('/shelved', [\\App\\Http\\Controllers\\ShelvedController::class, 'index'])->name('books.shelved');\n");
        Route::get('/shelved', static fn (): string => '')->name('books.shelved');
        $this->write('tests/Feature/ShelvedPageTest.php', "<?php\nit('counts the shelved books', fn () => \$this->get(route('books.shelved'))->assertOk());\n");
        $this->change(['app/Builders/BookBuilder.php' => [$this->builder('shelf_id'), $this->builder('shelved_at')]]);

        $result = $this->select();

        $this->assertSame(0, $result['exit']);
        $this->assertContains('tests/Feature/ShelvedPageTest.php', $result['tests']);
        $this->assertNotContains('tests/Feature/OtherTest.php', $result['tests']);
    }

    /** @return Iterator<string, array{string}> */
    public static function builtBuilders(): Iterator
    {
        yield 'named in a property' => [self::NAMED_BUILDER];
        yield 'built in newEloquentBuilder()' => ["public function newEloquentBuilder(\$query): BookBuilder\n    {\n        return new BookBuilder(\$query);\n    }"];
        yield 'built in newEloquentBuilder() with no return type' => ["public function newEloquentBuilder(\$query)\n    {\n        return new BookBuilder(\$query);\n    }"];
    }

    #[Test]
    #[DataProvider('builtBuilders')]
    public function a_factory_runs_the_package_methods_that_the_builder_overrides(string $builder): void
    {
        $this->bookcase($builder);
        $this->change(['app/Builders/BookBuilder.php' => [$this->builder('shelf_id', 'old'), $this->builder('shelf_id', 'new')]]);

        $this->assertContains('tests/Feature/BookcaseTest.php', $this->select()['tests']);
    }

    #[Test]
    public function a_factory_does_not_run_the_methods_that_the_builder_adds(): void
    {
        $this->bookcase(self::NAMED_BUILDER);
        $this->write('tests/Feature/NovelTest.php', "<?php\nuse App\\Models\\Novel;\nit('builds a novel', fn () => expect(new Novel())->toBeInstanceOf(Novel::class));\n");
        $this->write('app/Http/Controllers/NovelController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\Novel;\n\nfinal class NovelController\n{\n    public function index(): int\n    {\n        return Novel::query()->whereShelved()->count();\n    }\n}\n");
        $this->write('routes/web.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/novels', [\\App\\Http\\Controllers\\NovelController::class, 'index'])->name('novels.index');\n");
        Route::get('/novels', static fn (): string => '')->name('novels.index');
        $this->write('tests/Feature/NovelPageTest.php', "<?php\nit('counts the shelved novels', fn () => \$this->get(route('novels.index'))->assertOk());\n");
        $this->change(['app/Builders/BookBuilder.php' => [$this->builder('shelf_id'), $this->builder('shelved_at')]]);

        $result = $this->select();

        $this->assertSame(0, $result['exit']);
        $this->assertSame(['tests/Feature/NovelPageTest.php'], $result['tests']);
    }

    /**
     * A bookcase whose factory creates a novel, and a test that builds a bookcase. The models are
     * not `Book` and `Shelf`, because a class loads once per process and the tests run in random order.
     */
    private function bookcase(string $builder): void
    {
        $this->write('app/Models/Novel.php', "<?php\nnamespace App\\Models;\n\nuse App\\Builders\\BookBuilder;\nuse Illuminate\\Database\\Eloquent\\Factories\\HasFactory;\nuse Illuminate\\Database\\Eloquent\\Model;\n\nfinal class Novel extends Model\n{\n    use HasFactory;\n\n    {$builder}\n}\n");
        $this->write('app/Models/Bookcase.php', "<?php\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Factories\\HasFactory;\nuse Illuminate\\Database\\Eloquent\\Model;\n\nfinal class Bookcase extends Model\n{\n    use HasFactory;\n}\n");
        $this->write('database/factories/NovelFactory.php', $this->factory('Novel', '[]'));
        $this->write('database/factories/BookcaseFactory.php', $this->factory('Bookcase', "['novel_id' => \\App\\Models\\Novel::factory()]"));
        $this->write('tests/Feature/BookcaseTest.php', "<?php\nuse App\\Models\\Bookcase;\nit('stores a bookcase', fn () => expect(Bookcase::factory()->create())->not->toBeNull());\n");
        $this->autoload('Database\\Factories\\', 'database/factories/');
    }

    #[Test]
    public function a_builder_whose_model_no_test_imports_and_no_relation_loads_runs_the_full_suite(): void
    {
        $this->book();
        $this->write('app/Models/Shelf.php', "<?php\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Model;\n\nfinal class Shelf extends Model {}\n");
        $this->write('app/Http/Controllers/ShelfController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\Shelf;\n\nfinal class ShelfController\n{\n    public function show(Shelf \$shelf): string\n    {\n        return (string) \$shelf->getKey();\n    }\n}\n");
        $this->write('tests/Feature/BookTest.php', "<?php\nit('builds nothing', fn () => expect(true)->toBeTrue());\n");
        $this->write('app/Collections/BookCollection.php', $this->collection('title'));
        $this->change(['app/Builders/BookBuilder.php' => [$this->builder('shelf_id'), $this->builder('shelved_at')]]);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('app/Builders/BookBuilder.php', implode("\n", $result['reasons']));
    }
}
