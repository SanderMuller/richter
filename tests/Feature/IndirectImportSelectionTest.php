<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * Two tests run a changed model without importing it. One builds it through a factory class that
 * inherits the model from its parent factory. One uses a support trait that imports the model.
 */
final class IndirectImportSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    protected function setUp(): void
    {
        parent::setUp();

        $this->write('app/Stockrooms/Shelf.php', "<?php\nnamespace App\\Stockrooms;\n\nfinal class Shelf\n{\n    public static function label(): string\n    {\n        return Book::shelfName();\n    }\n}\n");
        $this->write('database/factories/Stockrooms/ShelfItemFactory.php', "<?php\nnamespace Database\\Factories\\Stockrooms;\n\nuse App\\Stockrooms\\Book;\nuse Illuminate\\Database\\Eloquent\\Factories\\Factory;\n\nclass ShelfItemFactory extends Factory\n{\n    protected \$model = Book::class;\n\n    public function definition(): array\n    {\n        return [];\n    }\n}\n");
        $this->write('database/factories/Stockrooms/PaperbackFactory.php', "<?php\nnamespace Database\\Factories\\Stockrooms;\n\nfinal class PaperbackFactory extends ShelfItemFactory\n{\n}\n");
        $this->write('tests/Support/StocksShelves.php', "<?php\nnamespace Tests\\Support;\n\nuse App\\Stockrooms\\Book;\n\ntrait StocksShelves\n{\n    protected function stock(): Book\n    {\n        return Book::query()->create();\n    }\n}\n");
        $this->write('tests/Feature/PaperbackTest.php', "<?php\nuse Database\\Factories\\Stockrooms\\PaperbackFactory;\nit('stores a paperback', fn () => expect(PaperbackFactory::new()->create())->not->toBeNull());\n");
        $this->write('tests/Feature/StockedShelfTest.php', "<?php\nuses(Tests\\Support\\StocksShelves::class);\nit('stocks the shelf', fn () => expect(\$this->stock())->not->toBeNull());\n");
        $this->write('tests/Feature/ShelfPageTest.php', "<?php\nit('shows the shelf', fn () => \$this->get('/shelf')->assertOk());\n");

        $this->autoload('App\\Stockrooms\\', 'app/Stockrooms/');
        $this->autoload('Database\\Factories\\Stockrooms\\', 'database/factories/Stockrooms/');
    }

    #[Test]
    public function a_test_that_builds_the_model_through_a_factory_or_a_support_trait_is_selected(): void
    {
        $this->changeShelfName();

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/PaperbackTest.php', 'tests/Feature/StockedShelfTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function explain_names_the_factory_and_the_support_file(): void
    {
        $this->changeShelfName();

        $this->assertStringContainsString('  - it builds App\Stockrooms\Book through a factory class (a changed class)', $this->explain('tests/Feature/PaperbackTest.php'));
        $this->assertStringContainsString('  - it uses tests/Support/StocksShelves.php, which imports App\Stockrooms\Book (a changed class)', $this->explain('tests/Feature/StockedShelfTest.php'));
    }

    /** `Book::shelfName()` changes the name it returns. Its attribute makes every import of `Book` count, whatever a test calls. */
    private function changeShelfName(): void
    {
        $book = static fn (string $shelf): string => "<?php\nnamespace App\\Stockrooms;\n\nuse Illuminate\\Database\\Eloquent\\Model;\n\nclass Book extends Model\n{\n    #[Listed]\n    public static function shelfName(): string\n    {\n        return '{$shelf}';\n    }\n}\n";
        $this->change(['app/Stockrooms/Book.php' => [$book('old'), $book('new')]]);
    }
}
