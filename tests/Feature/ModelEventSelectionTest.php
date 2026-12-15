<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A service provider registers a handler on a model's `saved` event. A test that saves the model
 * runs the handler, so a change to the code the handler calls selects the tests that import the
 * model. The provider registers in a loop over model classes, so the subclass counts as well.
 */
final class ModelEventSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    protected function setUp(): void
    {
        parent::setUp();

        $this->write('app/Shelves/Book.php', <<<'PHP'
            <?php
            namespace App\Shelves;

            use Illuminate\Database\Eloquent\Model;

            class Book extends Model
            {
            }
            PHP);
        $this->write('app/Shelves/RareBook.php', <<<'PHP'
            <?php
            namespace App\Shelves;

            final class RareBook extends Book
            {
            }
            PHP);
        $this->write('app/Providers/ShelfServiceProvider.php', <<<'PHP'
            <?php
            namespace App\Providers;

            use App\Shelves\Book;
            use App\Shelves\RareBook;
            use App\Shelves\ShelfCache;
            use Illuminate\Support\ServiceProvider;

            final class ShelfServiceProvider extends ServiceProvider
            {
                public function boot(): void
                {
                    foreach ([Book::class, RareBook::class] as $model) {
                        $model::saved(function (Book $book): void {
                            ShelfCache::forget($book);
                        });
                    }
                }
            }
            PHP);
        $this->write('tests/Feature/BookTest.php', <<<'PHP'
            <?php
            use App\Shelves\Book;
            it('saves a book', fn () => expect(Book::query()->create())->not->toBeNull());
            PHP);
        $this->write('tests/Feature/RareBookTest.php', <<<'PHP'
            <?php
            use App\Shelves\RareBook;
            it('saves a rare book', fn () => expect(RareBook::query()->create())->not->toBeNull());
            PHP);
        $this->write('tests/Feature/ShelfPageTest.php', <<<'PHP'
            <?php
            it('shows the shelf', fn () => $this->get('/shelf')->assertOk());
            PHP);

        $this->autoload('App\\Shelves\\', 'app/Shelves/');
    }

    #[Test]
    public function a_change_a_model_event_handler_calls_selects_the_tests_that_import_the_model(): void
    {
        $this->changeForget();

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/BookTest.php', 'tests/Feature/RareBookTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_test_that_only_runs_an_action_that_saves_the_model_is_selected_too(): void
    {
        // The test names neither the model nor its factory, and the action saves through a local.
        $this->write('app/Shelves/ImportBook.php', <<<'PHP'
            <?php
            namespace App\Shelves;

            final class ImportBook
            {
                public function execute(): void
                {
                    $book = Book::make()->forceFill(['title' => 'a']);
                    $book->saveOrFail();
                }
            }
            PHP);
        $this->write('tests/Feature/ImportBookTest.php', <<<'PHP'
            <?php
            use App\Shelves\ImportBook;
            it('imports a book', fn () => expect(new ImportBook()->execute())->toBeNull());
            PHP);
        $this->changeForget();

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/BookTest.php', 'tests/Feature/ImportBookTest.php', 'tests/Feature/RareBookTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_test_that_builds_the_model_through_the_factory_of_another_model_is_selected(): void
    {
        $this->write('app/Racks/Volume.php', <<<'PHP'
            <?php
            namespace App\Racks;

            use Illuminate\Database\Eloquent\Factories\HasFactory;
            use Illuminate\Database\Eloquent\Model;

            class Volume extends Model
            {
                use HasFactory;
            }
            PHP);
        $this->write('app/Racks/Rack.php', <<<'PHP'
            <?php
            namespace App\Racks;

            use Illuminate\Database\Eloquent\Factories\HasFactory;
            use Illuminate\Database\Eloquent\Model;

            class Rack extends Model
            {
                use HasFactory;
            }
            PHP);
        $this->write('database/factories/Racks/VolumeFactory.php', <<<'PHP'
            <?php
            namespace Database\Factories\Racks;

            use App\Racks\Volume;
            use Illuminate\Database\Eloquent\Factories\Factory;

            class VolumeFactory extends Factory
            {
                protected $model = Volume::class;
                public function definition(): array { return []; }
            }
            PHP);
        $this->write('database/factories/Racks/RackFactory.php', <<<'PHP'
            <?php
            namespace Database\Factories\Racks;

            use App\Racks\Rack;
            use App\Racks\Volume;
            use Illuminate\Database\Eloquent\Factories\Factory;

            class RackFactory extends Factory
            {
                protected $model = Rack::class;
                public function definition(): array { return ['volume_id' => Volume::factory()]; }
            }
            PHP);
        $this->write('app/Providers/ShelfServiceProvider.php', <<<'PHP'
            <?php
            namespace App\Providers;

            use App\Racks\Volume;
            use App\Shelves\ShelfCache;

            final class ShelfServiceProvider
            {
                public function boot(): void
                {
                    Volume::saved(fn () => ShelfCache::forget());
                }
            }
            PHP);
        $this->write('tests/Feature/RackTest.php', <<<'PHP'
            <?php
            use App\Racks\Rack;
            it('builds a rack', fn () => expect(Rack::factory()->create())->not->toBeNull());
            PHP);
        $this->autoload('App\\Racks\\', 'app/Racks/');
        $this->autoload('Database\\Factories\\Racks\\', 'database/factories/Racks/');
        $this->changeForget();
        $this->assertContains('tests/Feature/RackTest.php', $this->select()['tests']);
    }

    #[Test]
    public function a_write_through_the_parent_type_runs_the_handler_of_a_subclass(): void
    {
        $this->write('app/Providers/ShelfServiceProvider.php', <<<'PHP'
            <?php
            namespace App\Providers;

            use App\Shelves\RareBook;
            use App\Shelves\ShelfCache;

            final class ShelfServiceProvider
            {
                public function boot(): void
                {
                    RareBook::saved(fn () => ShelfCache::forget());
                }
            }
            PHP);
        $this->write('app/Shelves/SaveBook.php', <<<'PHP'
            <?php
            namespace App\Shelves;

            final class SaveBook
            {
                public function execute(Book $book): void
                {
                    $book->save();
                }
            }
            PHP);
        $this->write('tests/Feature/SaveBookTest.php', <<<'PHP'
            <?php
            use App\Shelves\SaveBook;
            it('saves', fn () => expect(new SaveBook()->execute(aBook()))->toBeNull());
            PHP);
        $this->changeForget();
        $this->assertContains('tests/Feature/SaveBookTest.php', $this->select()['tests']);
    }

    #[Test]
    public function a_test_of_an_action_that_creates_the_model_is_selected(): void
    {
        $this->write('app/Shelves/CreateBook.php', <<<'PHP'
            <?php
            namespace App\Shelves;

            final class CreateBook
            {
                public function execute(): void
                {
                    Book::create(['title' => 'a']);
                }
            }
            PHP);
        $this->write('tests/Feature/CreateBookTest.php', <<<'PHP'
            <?php
            use App\Shelves\CreateBook;
            it('creates a book', fn () => expect(new CreateBook()->execute())->toBeNull());
            PHP);
        $this->changeForget();
        $this->assertContains('tests/Feature/CreateBookTest.php', $this->select()['tests']);
    }

    #[Test]
    public function a_model_with_a_handler_keeps_its_tests_when_a_method_of_it_reaches_the_change_too(): void
    {
        $this->write('app/Shelves/Book.php', <<<'PHP'
            <?php
            namespace App\Shelves;

            use Illuminate\Database\Eloquent\Model;

            class Book extends Model
            {
                public function flushShelf(): void
                {
                    ShelfCache::forget($this);
                }
            }
            PHP);
        $this->changeForget();
        $this->assertSame(['tests/Feature/BookTest.php', 'tests/Feature/RareBookTest.php'], $this->select()['tests']);
    }

    /** @return Iterator<string, array{string}> */
    public static function instanceHandlers(): Iterator
    {
        yield 'a call on this' => ['fn (Book $book) => $this->forgetShelf($book)'];
        yield 'a callable of this' => ['$this->forgetShelf(...)'];
    }

    #[Test]
    #[DataProvider('instanceHandlers')]
    public function a_handler_that_calls_the_registering_class_is_followed(string $handler): void
    {
        $this->write('app/Shelves/ShelfEvents.php', "<?php\nnamespace App\\Shelves;\n\nfinal class ShelfEvents\n{\n    public function wire(): void\n    {\n        Book::saved({$handler});\n    }\n\n    public function forgetShelf(Book \$book): void\n    {\n        ShelfCache::forget(\$book);\n    }\n}\n");
        $this->write('app/Providers/ShelfServiceProvider.php', <<<'PHP'
            <?php
            namespace App\Providers;

            final class ShelfServiceProvider
            {
            }
            PHP);
        $this->changeForget();
        $this->assertSame(['tests/Feature/BookTest.php'], $this->select()['tests']);
    }

    #[Test]
    public function explain_names_the_model_as_a_caller_of_the_change(): void
    {
        $this->changeForget();

        $this->assertStringContainsString('  - it imports App\Shelves\RareBook (a caller of the change)', $this->explain('tests/Feature/RareBookTest.php'));
    }

    /** `forget()` changes the cache key it drops. */
    private function changeForget(): void
    {
        $cache = static fn (string $key): string => "<?php\nnamespace App\\Shelves;\n\nfinal class ShelfCache\n{\n    public static function forget(Book \$book): void\n    {\n        cache()->forget('{$key}');\n    }\n}\n";
        $this->change(['app/Shelves/ShelfCache.php' => [$cache('shelf'), $cache('shelf.books')]]);
    }
}
