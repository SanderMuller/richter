<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Analysis\TestReferenceIndex;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A test can build the URL it requests from literals and variables, so the URL stands nowhere in the
 * test as one string. Such a test is selected for the routes that the URL can mean.
 */
final class BuiltUrlSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    private const array ROUTES = ['/api/v2/books', '/api/v2/books/{book}', '/api/v2/books/{book}/pages', '/api/v2/books/{book}/pages/{page?}', '/api/v2/books/archive', '/api/v2/authors', '/api/v2/authors/{author}', '/settings/billing', '/settings/profile'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::ROUTES as $uri) {
            Route::get($uri, static fn (): string => $uri);
        }
    }

    /** @return Iterator<string, array{0: string, 1: list<string>}> the code of the test, and the routes it selects */
    public static function urls(): Iterator
    {
        $show = '/api/v2/books/{book}';

        yield 'a variable in a string' => ['$this->get("/api/v2/books/{$book->id}")', [$show]];
        yield 'a plain variable in a string' => ['$this->get("/api/v2/books/$id")', [$show]];
        yield 'a concatenation' => ["\$this->get('/api/v2/books/' . \$book->id)", [$show]];
        yield 'a concatenation of three parts' => ["\$this->get('/api/v2/books/' . \$book->id . '/pages')", ['/api/v2/books/{book}/pages', '/api/v2/books/{book}/pages/{page?}']];
        yield 'a parameter that can be left out' => ["\$this->get('/api/v2/books/' . \$book->id . '/pages/' . \$page)", ['/api/v2/books/{book}/pages/{page?}']];
        yield 'sprintf()' => ["\$this->get(sprintf('/api/v2/books/%d/pages', \$id))", ['/api/v2/books/{book}/pages', '/api/v2/books/{book}/pages/{page?}']];
        yield 'a query' => ["\$this->get('/api/v2/books?filter=' . urlencode('a b'))", ['/api/v2/books']];
        yield 'a query after a variable' => ['$this->get("/api/v2/books/{$id}?include=author")', [$show]];
        yield 'a host from the config' => ["\$this->get('https://' . config('app.hosts.api') . \"/api/v2/books/{\$book->id}\")", [$show]];
        yield 'a base URL' => ["\$this->get(config('app.url') . '/api/v2/books/' . \$book->id)", [$show]];
        yield 'a base path that stands in the test' => ["\$base = '/api/v2';\n\$this->get(\$base . \"/books/{\$book->id}\")", [$show]];
        yield 'a base path that stands nowhere' => ["\$this->get(config('api.base') . '/authors/' . \$id)", ['/api/v2/authors/{author}']];
        yield 'text that stands in the test' => ["foreach (['authors', 'books'] as \$path) { \$this->get(\"/api/v2/{\$path}\"); }", ['/api/v2/books', $show, '/api/v2/authors', '/api/v2/authors/{author}']];
        yield 'text of more than one segment' => ['$url = fn (string $path): string => "/api/v2/{$path}"; $this->get($url("books/{$id}"))', ['/api/v2/books', $show]];
        yield 'text that another route explains' => ["\$this->get('/api/v2/authors/' . \$id)", ['/api/v2/authors/{author}']];
        yield 'text that stands nowhere counts for every route' => ['$this->get("/settings/{$tab->value}")', ['/settings/billing', '/settings/profile']];
        yield 'a string that is no URL' => ['$this->assertSame("a /settings/{$tab} b", $text)', []];
        yield 'a file path of another directory' => ['$this->assertFileExists("{$dir}/covers/{$name}")', []];
        yield 'a URL of no route' => ['$this->get("/v3/books/{$id}")', []];
    }

    /** @param  list<string>  $routes */
    #[DataProvider('urls')]
    #[Test]
    public function a_test_that_builds_a_url_is_selected_for_the_routes_it_can_mean(string $code, array $routes): void
    {
        $this->write('tests/Feature/BookPageTest.php', "<?php\nit('requests', function (): void {\n    {$code};\n});\n");
        $index = TestReferenceIndex::fromTests(base_path('tests'), base_path());

        $selected = array_values(array_filter(self::ROUTES, static fn (string $uri): bool => $index->testsSelecting("route::GET::{$uri}") === ['tests/Feature/BookPageTest.php']));

        $this->assertSame($routes, $selected);
    }

    #[Test]
    public function the_report_does_not_grade_a_route_by_a_built_url(): void
    {
        $this->write('tests/Feature/BookPageTest.php', "<?php\nit('requests', fn () => \$this->get('/api/v2/books/' . \$id));\n");

        $this->assertFalse(TestReferenceIndex::fromTests(base_path('tests'), base_path())->hasReference('route::GET::/api/v2/books/{book}'));
    }

    #[Test]
    public function a_controller_change_selects_the_tests_that_give_a_helper_the_path(): void
    {
        $controller = <<<'PHP'
            <?php
            namespace App\Http\Controllers;

            final class AuthorListController
            {
                public function index(): string
                {
                    return 'authors';
                }
            }
            PHP;
        $this->write('routes/web.php', "<?php\nuse App\\Http\\Controllers\\AuthorListController;\nuse Illuminate\\Support\\Facades\\Route;\nRoute::get('/api/v2/authors', [AuthorListController::class, 'index']);\n");
        $this->write('tests/Support/CallsTheApi.php', "<?php\nnamespace Tests\\Support;\n\ntrait CallsTheApi\n{\n    private function url(string \$path): string\n    {\n        return 'https://' . config('app.hosts.api') . \"/api/v2/{\$path}\";\n    }\n}\n");

        foreach (['Author' => 'authors', 'Book' => 'books'] as $name => $path) {
            $this->write("tests/Feature/{$name}ApiTest.php", "<?php\nnamespace Tests\\Feature;\n\nuse Tests\\Support\\CallsTheApi;\n\nfinal class {$name}ApiTest extends \\Tests\\TestCase\n{\n    use CallsTheApi;\n\n    public function test_list(): void\n    {\n        \$this->getJson(\$this->url('{$path}'))->assertOk();\n    }\n}\n");
        }

        $this->change(['app/Http/Controllers/AuthorListController.php' => [str_replace("'authors'", "'writers'", $controller), $controller]]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/AuthorApiTest.php'], 'reasons' => []], $this->select());
    }
}
