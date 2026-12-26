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
 * A test can build the URL it requests from literals and variables. Such a test is selected for the
 * routes that the URL can mean.
 */
final class BuiltUrlSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    private const array ROUTES = ['/api/v2/books', '/api/v2/books/{book}', '/api/v2/books/{book}/pages', '/api/v2/books/{book}/pages/{page?}', '/api/v2/books/archive', '/api/v2/authors', '/api/v2/authors/{author}', '/settings/billing', '/settings/profile', '/@{user}'];

    private const array NAMES = ['/api/v2/books' => 'books.index', '/api/v2/books/{book}' => 'books.show', '/api/v2/books/archive' => 'books.archive', '/settings/billing' => 'settings.billing', '/settings/profile' => 'settings.profile'];

    protected function setUp(): void
    {
        parent::setUp();

        // The last route fits many URLs by its parameters alone, and must not hide what they can mean.
        foreach ([...self::ROUTES, '/{category}/{slug}'] as $uri) {
            Route::get($uri, static fn (): string => $uri)->name(self::NAMES[$uri] ?? '');
        }
    }

    /** @return Iterator<string, array{0: string, 1: list<string>, 2?: string}> the code of the test, the routes it selects, and what its class declares */
    public static function urls(): Iterator
    {
        $show = '/api/v2/books/{book}';
        $pages = ['/api/v2/books', '/api/v2/books/{book}/pages', '/api/v2/books/{book}/pages/{page?}'];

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
        yield 'text that stands nowhere counts for every route' => ['$this->get("/settings/{$tab->value}")', ['/settings/billing', '/settings/profile']];
        yield 'a string that is no URL' => ['$this->assertSame("a /settings/{$tab} b", $text)', []];
        yield 'a file path of another directory' => ['$this->assertFileExists("{$dir}/covers/{$name}")', []];
        yield 'a URL of no route' => ['$this->get("/v3/books/{$id}")', []];
        yield 'no slash at the start' => ['$this->get("api/v2/books/{$id}")', [$show]];
        yield 'a constant that holds the path' => ['$this->get(self::URL . "/{$id}/pages")', $pages, "private const string URL = '/api/v2/books';"];
        yield 'a property that holds the path' => ['$this->get($this->url . "/{$id}/pages")', $pages, "private string \$url = '/api/v2/books';"];
        yield 'a variable that grows' => ['$url = "/api/v2/books"; $url .= "/{$id}/pages"; $this->get($url)', $pages];
        yield 'a variable with another value from the key of a loop' => ['$tab = "profile"; $this->get("/settings/{$tab}"); foreach (["billing" => 200] as $tab => $status) { $this->get("/settings/{$tab}"); }', ['/settings/billing', '/settings/profile']];
        yield 'a variable with another value from a list' => ['$tab = "profile"; $this->get("/settings/{$tab}"); [$tab, $status] = ["billing", 200]; $this->get("/settings/{$tab}")', ['/settings/billing', '/settings/profile']];
        yield 'a number in a segment is no ID' => ['$this->get(sprintf("/api/v%d/authors", $version))', ['/api/v2/authors']];
        yield 'a constant that holds one segment' => ['$this->get("/api/v2/" . self::RESOURCE . "/{$id}")', ['/api/v2/authors/{author}'], "private const string RESOURCE = 'authors';"];
        yield 'implode()' => ["\$this->get('/' . implode('/', ['api', 'v2', 'books', \$id]))", [$show]];
        yield 'url() with parameters' => ["\$this->get(url('/api/v2/books', [\$book, 'pages']))", ['/api/v2/books', '/api/v2/books/{book}/pages', '/api/v2/books/{book}/pages/{page?}']];
        yield 'url() with one parameter' => ["\$this->get(url('/api/v2/authors', \$author))", ['/api/v2/authors', '/api/v2/authors/{author}']];
        yield 'url() with no parameters' => ['$this->get(url("/api/v2/books/{$id}", null, true))', [$show]];
        yield 'url() with another named argument' => ['$this->get(url("/api/v2/books/{$id}", secure: true))', [$show]];
        yield 'url() with a named list' => ['$this->get(url(path: "/api/v2/books/{$id}", parameters: ["pages"]))', [$show, '/api/v2/books/{book}/pages', '/api/v2/books/{book}/pages/{page?}']];
        yield 'url() with a list that can be empty' => ['$this->get(url("/api/v2/books/{$id}", $rest))', [$show, '/api/v2/books/{book}/pages', '/api/v2/books/{book}/pages/{page?}']];
        yield 'url() with a list that adds another one' => ['$this->get(url("/api/v2/authors/{$id}", [...$rest]))', ['/api/v2/authors/{author}']];
        yield 'implode() with a list that adds another one' => ['$this->get("/" . implode("/", ["api", "v2", "authors", ...$rest]))', ['/api/v2/authors', '/api/v2/authors/{author}']];
        yield 'a method of the test that has the name route()' => ['$this->route("/api/v2/books/{$id}")', [$show]];
        yield 'a route name with a variable that stands in the test' => ["foreach (['show', 'index'] as \$action) { \$this->get(route(\"books.{\$action}\", \$book)); }", ['/api/v2/books', $show]];
        yield 'a route name whose variable stands nowhere' => ['$this->get(route("settings.{$tab->value}"))', ['/settings/billing', '/settings/profile']];
        yield 'a route name with a variable before the text' => ["\$this->get(route(\$prefix . '.archive'))", ['/api/v2/books/archive']];
        yield 'a route name in a string with dots' => ["\$name = 'books.show'; \$this->get(route(\"{\$group}.show\"))", [$show]];
        yield 'a route name in a variable' => ['$name = "books.{$action}"; $this->get(route($name, $book))', ['/api/v2/books', $show, '/api/v2/books/archive']];
        yield 'a route name after another named argument' => ['$this->get(route(parameters: $book, name: "settings.{$tab}"))', ['/settings/billing', '/settings/profile']];
        yield 'url() with a query in the path' => ['$this->get(url("/settings?tab=1", [$tab]))', ['/settings/billing', '/settings/profile']];
        yield 'implode() with named arguments' => ['$this->get(implode(separator: "/", array: ["api/v2/authors", $id]))', ['/api/v2/authors/{author}']];
        yield 'url() that adds the slash' => ['$this->get(url("settings", [$tab]))', ['/settings/billing', '/settings/profile']];
        yield 'a route name of no route' => ['$this->get(route("shelves.{$action}"))', []];
        yield 'text before a parameter' => ["\$this->get('/@' . \$user->name)", ['/@{user}']];
        yield 'a host with no scheme' => ['$this->get("{$tenant}.example.test/api/v2/books/{$id}")', [$show]];
        yield 'an id is never literal text' => ['$this->get("/api/v2/books/{$book->id}"); $x = "archive"', [$show]];
        yield 'a word that is no string says nothing' => ['$this->get("/settings/{$tab->value}")->assertSee($user->profile->name)', ['/settings/billing', '/settings/profile']];
    }

    /** @param  list<string>  $routes */
    #[DataProvider('urls')]
    #[Test]
    public function a_test_that_builds_a_url_is_selected_for_the_routes_it_can_mean(string $code, array $routes, string $declared = ''): void
    {
        $this->write('tests/Feature/BookPageTest.php', "<?php\nfinal class BookPageTest extends TestCase\n{\n    {$declared}\n    public function test_requests(): void\n    {\n        {$code};\n    }\n}\n");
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

    /** @return Iterator<string, array{0: array<string, string>, 1: array{exit: int, tests: list<string>}}> the files under tests/, and what a change behind `/settings/billing` selects */
    public static function supportFiles(): Iterator
    {
        $class = static fn (string $name, string $body, string $head = 'final class', string $parent = '\\Tests\\TestCase'): string => "<?php\nnamespace Tests\\Feature;\n\n{$head} {$name} extends {$parent}\n{\n    {$body}\n}\n";
        $test = static fn (string $name, string $code, string $parent = '\\Tests\\TestCase', string $use = ''): string => $class($name, "{$use}\n    public function test_it(): void { {$code}; }", parent: $parent);
        $helper = 'protected function open(string $tab) { return $this->get("/settings/{$tab}"); }';
        $guess = ['tests/Feature/TabsTest.php' => $test('TabsTest', '$this->get("/settings/{$this->tab()}")')];

        yield 'a trait names the route, and another test can mean it' => [
            ['tests/Support/OpensBilling.php' => "<?php\nnamespace Tests\\Support;\n\ntrait OpensBilling\n{\n    private function openBilling() { return \$this->get('/settings/billing'); }\n}\n", 'tests/Feature/InvoiceTest.php' => $test('InvoiceTest', '$this->openBilling()', use: 'use \\Tests\\Support\\OpensBilling;')] + $guess,
            ['exit' => 0, 'tests' => ['tests/Feature/InvoiceTest.php', 'tests/Feature/TabsTest.php']],
        ];
        yield 'a file with unknown users names the route, and another test can mean it' => [
            ['tests/Pest.php' => "<?php\nuses(Tests\\TestCase::class)->in('Feature');\nfunction openBilling() { return test()->get('/settings/billing'); }\n", 'tests/Feature/InvoiceTest.php' => "<?php\nit('a', fn () => openBilling());\n"] + $guess,
            ['exit' => 2, 'tests' => []],
        ];
        yield 'a file with unknown users builds the URL' => [
            ['tests/Support/Client.php' => "<?php\nnamespace Tests\\Support;\n\nfinal class Client\n{\n    public function open(string \$tab) { return test()->get(\"/settings/{\$tab}\"); }\n}\n", 'tests/Feature/InvoiceTest.php' => "<?php\nit('a', fn () => app('client')->open('billing'));\n"],
            ['exit' => 2, 'tests' => []],
        ];

        $tabs = static fn (string $body): string => "<?php\nnamespace Tests\\Feature;\n\nabstract class SettingsTestCase extends \\Tests\\TestCase\n{\n    {$body}\n}\n";
        $child = static fn (string $body): string => "<?php\nnamespace Tests\\Feature;\n\nfinal class InvoiceTest extends SettingsTestCase\n{\n    {$body}\n}\n";
        $selected = ['exit' => 0, 'tests' => ['tests/Feature/InvoiceTest.php']];

        yield 'a test that a base class declares' => [['tests/Feature/SettingsTestCase.php' => $tabs('public function test_it(): void { $this->get("/settings/{$this->tab()}"); }'), 'tests/Feature/InvoiceTest.php' => $child("protected function tab(): string { return 'billing'; }")], $selected];
        yield 'a hook that a package calls' => [['tests/Feature/SettingsTestCase.php' => $tabs('protected function afterRefreshingDatabase() { $this->get("/settings/{$this->tab()}"); }'), 'tests/Feature/InvoiceTest.php' => $child("protected function tab(): string { return 'billing'; }")], $selected];
        yield 'a property that the child gives another value' => [['tests/Feature/SettingsTestCase.php' => $tabs('protected string $tab = "profile"; protected function open() { return $this->get("/settings/{$this->tab}"); }'), 'tests/Feature/InvoiceTest.php' => $child("protected string \$tab = 'billing'; public function test_it(): void { \$this->open(); }")], $selected];
        yield 'a constant that the child gives another value' => [['tests/Feature/SettingsTestCase.php' => $tabs('const TAB = "profile"; protected function open() { return $this->get("/settings/" . static::TAB); }'), 'tests/Feature/InvoiceTest.php' => $child("const TAB = 'billing'; public function test_it(): void { \$this->open(); }")], $selected];

        foreach (['the base test case' => ['tests/TestCase.php', "<?php\nnamespace Tests;\n\nabstract class TestCase extends \\Illuminate\\Foundation\\Testing\\TestCase\n{\n    {$helper}\n}\n", '\\Tests\\TestCase'], 'a base class with the name of a test' => ['tests/Feature/SettingsTest.php', $class('SettingsTest', $helper, 'abstract class'), 'SettingsTest']] as $name => [$file, $source, $parent]) {
            yield $name => [
                [$file => $source, 'tests/Feature/InvoiceTest.php' => $test('InvoiceTest', "\$this->open('billing')", $parent), 'tests/Feature/ProfileTest.php' => $test('ProfileTest', "\$this->open('profile')", $parent), 'tests/Feature/SumTest.php' => $test('SumTest', '$this->assertSame(2, 1 + 1)', $parent)],
                ['exit' => 0, 'tests' => ['tests/Feature/InvoiceTest.php']],
            ];
        }
    }

    /**
     * @param  array<string, string>  $files
     * @param  array{exit: int, tests: list<string>}  $expected
     */
    #[DataProvider('supportFiles')]
    #[Test]
    public function a_support_file_that_requests_the_route_counts_for_the_tests_that_use_it(array $files, array $expected): void
    {
        $controller = "<?php\nnamespace App\\Http\\Controllers;\n\nfinal class BillingController\n{\n    public function index(): string\n    {\n        return 'billing';\n    }\n}\n";
        $this->write('routes/web.php', "<?php\nuse App\\Http\\Controllers\\BillingController;\nuse Illuminate\\Support\\Facades\\Route;\nRoute::get('/settings/billing', [BillingController::class, 'index']);\n");

        foreach ($files as $file => $source) {
            $this->write($file, $source);
        }

        $this->change(['app/Http/Controllers/BillingController.php' => [str_replace("'billing'", "'invoices'", $controller), $controller]]);
        $selected = $this->select();

        $this->assertSame($expected, ['exit' => $selected['exit'], 'tests' => $selected['exit'] === 0 ? $selected['tests'] : []]);
    }
}
