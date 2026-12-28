<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A view runs app code that no PHP file calls: it builds an object, resolves a class, or renders a
 * class component. A change to that code selects the tests that open a page with the view.
 */
final class BladeClassUseSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    private const string RULE = 'app/Shelves/ShelfRule.php';

    /** @return Iterator<string, array{0: string, 1: array<string, string>}> the view, and its classes; the last one changes */
    public static function views(): Iterator
    {
        $service = ['app/Shelves/ShelfPrinter.php' => self::declared('final class ShelfPrinter')];
        $enum = ['app/Shelves/ShelfSize.php' => self::declared('enum ShelfSize: string', "    case Small = 'small';\n\n")];
        $sorts = ['app/Shelves/SortShelves.php' => "final class SortShelves\n{\n    public function execute(): mixed\n    {\n        return \\App\\Shelves\\ShelfSize::Small;\n    }\n}\n"];
        $rule = [self::RULE => self::declared('final class ShelfRule')];

        yield 'an object in a variable' => ['@php($printer = new \App\Shelves\ShelfPrinter(1)) {{ $printer->label() }}', $service];
        yield 'an object with a method call' => ["{{ (new App\\Shelves\\ShelfPrinter(')'))->label() }}", $service];
        yield 'an object with an imported name' => ["@use('App\\Shelves\\ShelfPrinter') {{ new ShelfPrinter()->label() }}", $service];
        yield 'a class from the container' => ['{{ app(\App\Shelves\ShelfPrinter::class)->label() }}', $service];
        yield 'an injected class' => ["@inject('printer', 'App\\Shelves\\ShelfPrinter') {{ \$printer->label() }}", $service];
        yield 'a method of an enum case' => ['{{ \App\Shelves\ShelfSize::Small->label() }}', $enum];
        yield 'an enum that a component gets by name' => ['<x-select :enum="\App\Shelves\ShelfSize::class" />', $sorts + $enum];
        yield 'a class component' => ['<x-shelf-label :shelf="$shelf" />', self::viewComponent('View/Components/ShelfLabel') + $rule];
        yield 'a class component in a directory' => ['<x-shelves.label>a</x-shelves.label>', self::viewComponent('View/Components/Shelves/Label') + $rule];
        yield 'a class component with the name of its directory' => ['<x-shelves.card />', self::viewComponent('View/Components/Shelves/Card/Card') + $rule];
        yield 'a class component that inherits the method' => ['<x-shelf-badge />', ['app/View/Components/ShelfBadge.php' => "final class ShelfBadge extends Badge\n{\n}\n"] + self::viewComponent('View/Components/Badge', 'abstract') + $rule];
        yield 'a class component with an alias' => ['<x-shelf-tag />', self::viewComponent('Shelves/ShelfTag') + $rule];
        yield 'a class component with a prefix' => ['<x-shelves::tag />', self::viewComponent('Shelves/Tag') + $rule];
    }

    /** @return Iterator<string, array{string, array<string, string>, list<string>, string}> the view, its classes, the selected tests and the reason */
    public static function classesThatAPackageCanBuild(): Iterator
    {
        // A test or a mail can render the same component from a string.
        yield 'a class component' => ['<x-shelf-note />', self::viewComponent('View/Components/ShelfNote', body: 'true'), ['tests/Feature/ShelfPageTest.php'], 'can build a changed class'];
        yield 'an object' => ['@json(new \App\Shelves\ShelfResource(1))', ['app/Shelves/ShelfResource.php' => self::declared('final class ShelfResource extends \Illuminate\Http\Resources\Json\JsonResource')], ['tests/Feature/ShelfPageTest.php'], 'can build a changed class'];
        // As in PHP, a name that is the only sign of a class does not place it.
        yield 'a name' => ['<x-table :of="\App\Shelves\ShelfRow::class" />', ['app/Shelves/ShelfRow.php' => self::declared('final class ShelfRow extends \Illuminate\Http\Resources\Json\JsonResource')], [], 'could not be placed'];
    }

    /** @param  array<string, string>  $classes */
    #[DataProvider('views')]
    #[Test]
    public function a_change_to_code_that_a_view_runs_selects_the_tests_of_its_page(string $view, array $classes): void
    {
        $this->changeBehind($view, $classes);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/ShelfPageTest.php'], 'reasons' => []], $this->select());
    }

    /**
     * @param  array<string, string>  $classes
     * @param  list<string>  $tests
     */
    #[DataProvider('classesThatAPackageCanBuild')]
    #[Test]
    public function a_view_does_not_settle_where_a_class_runs_that_a_package_can_build(string $view, array $classes, array $tests, string $reason): void
    {
        $this->changeBehind($view, $classes);
        $selection = $this->select();

        $this->assertSame(['exit' => 2, 'tests' => $tests], array_diff_key($selection, ['reasons' => true]));
        $this->assertStringContainsString($reason, implode('', $selection['reasons']));
    }

    /** A mail, a package or a test can render a view that richter sees nobody render. */
    #[Test]
    public function a_class_that_only_an_unreached_view_uses_is_not_placed(): void
    {
        $this->write('resources/views/mail/shelf.blade.php', '{{ app(\App\Shelves\ShelfStamp::class)->label() }}');
        $this->changeBehind('{{ app(\App\Shelves\ShelfStamp::class)->label() }}', ['app/Shelves/ShelfStamp.php' => self::declared('final class ShelfStamp')]);

        $this->assertSame(['exit' => 2, 'tests' => ['tests/Feature/ShelfPageTest.php'], 'reasons' => ['changed file(s) could not be placed in the graph (UNRESOLVED): app/Shelves/ShelfStamp.php']], $this->select());
    }

    /** `Route::view()` renders the view from a framework controller, with no app code between them. */
    #[Test]
    public function a_view_that_a_route_renders_directly_is_reached(): void
    {
        $view = '{{ app(\App\Shelves\ShelfLedger::class)->label() }}';
        $this->write('resources/views/ledger/shelf-list.blade.php', $view);
        $this->write('tests/Feature/ShelfLedgerPageTest.php', "<?php\nit('shows the ledger', fn () => \$this->get('/shelf-ledger')->assertOk());\n");
        $this->write('routes/ledger.php', "<?php\nuse Illuminate\\Support\\Facades\\Route;\nRoute::view('/shelf-ledger', 'ledger.shelf-list');\n");
        Route::group([], base_path('routes/ledger.php'));
        $this->changeBehind($view, ['app/Shelves/ShelfLedger.php' => self::declared('final class ShelfLedger')]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/ShelfLedgerPageTest.php', 'tests/Feature/ShelfPageTest.php'], 'reasons' => []], $this->select());
    }

    /** @return Iterator<string, array{string, string}> the view, and the interface of the enum */
    public static function enumViews(): Iterator
    {
        yield 'a method of a case' => ['{{ \App\Shelves\ShelfMood::Good->label() }}', ''];
        yield 'the name of the enum' => ['<x-select :enum="\App\Shelves\ShelfTone::class" />', ''];
        yield 'an enum with an interface of a package' => ['{{ \App\Shelves\ShelfHue::Good->label() }}', ' implements \JsonSerializable'];
    }

    /** `$case->label()` has no type, so only the uses of the whole enum lead to the code that calls it. */
    #[DataProvider('enumViews')]
    #[Test]
    public function a_view_does_not_hide_an_untyped_call_of_the_same_method(string $view, string $interface): void
    {
        $this->assertSame(1, preg_match('/Shelves.(\w+)::/', $view, $match));
        $enum = $match[1];
        $this->write('app/Shelves/ListShelves.php', "<?php\nnamespace App\\Shelves;\n\nfinal class ListShelves\n{\n    public function execute(): array\n    {\n        return array_map(fn (\$case) => \$case->label(), {$enum}::cases());\n    }\n}\n");
        $this->write('tests/Feature/ListShelvesTest.php', "<?php\nuse App\\Shelves\\ListShelves;\nit('lists', fn () => new ListShelves()->execute());\n");
        $this->changeBehind($view, ["app/Shelves/{$enum}.php" => str_replace('static function label', 'function label', self::declared("enum {$enum}{$interface}", "    case Good;\n\n    public function jsonSerialize(): mixed\n    {\n        return 1;\n    }\n\n"))]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/ListShelvesTest.php', 'tests/Feature/ShelfPageTest.php'], 'reasons' => []], $this->select());
    }

    private static function declared(string $head, string $members = '', string $method = 'label', string $body = 'true'): string
    {
        return "{$head}\n{\n{$members}    public static function {$method}(): bool\n    {\n        return {$body};\n    }\n}\n";
    }

    /** @return array<string, string> */
    private static function viewComponent(string $path, string $modifier = 'final', string $body = '\App\Shelves\ShelfRule::label()'): array
    {
        $render = "    public function render(): string\n    {\n        return 'a';\n    }\n\n";
        $class = self::declared("{$modifier} class " . basename($path) . ' extends \Illuminate\View\Component', $render, 'shouldRender', $body);

        return ["app/{$path}.php" => str_replace('static function', 'function', $class)];
    }

    /** @param  array<string, string>  $classes */
    private function changeBehind(string $view, array $classes): void
    {
        Blade::component('App\Shelves\ShelfTag', 'shelf-tag');
        Blade::componentNamespace('App\Shelves', 'shelves');
        $this->write('app/Http/Controllers/ShelfController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nfinal class ShelfController\n{\n    public function index(): mixed\n    {\n        return view('shelves');\n    }\n}\n");
        $this->write('routes/web.php', "<?php\nuse App\\Http\\Controllers\\ShelfController;\nuse Illuminate\\Support\\Facades\\Route;\nRoute::get('/shelves', [ShelfController::class, 'index']);\n");
        $this->write('resources/views/shelves.blade.php', $view);
        $this->write('tests/Feature/ShelfPageTest.php', "<?php\nit('lists shelves', fn () => \$this->get('/shelves')->assertOk());\n");
        $this->write('tests/Feature/UnrelatedTest.php', "<?php\nit('adds', fn () => expect(1 + 1)->toBe(2));\n");

        foreach ($classes as $file => $body) {
            $source = "<?php\nnamespace " . str_replace(['app/', '/'], ['App/', '\\'], dirname($file)) . ";\n\n{$body}";
            $this->write($file, $source);
            $changed = [$file => [$source, str_replace('return true;', 'return false;', $source)]];
        }

        $this->autoload('App\Shelves\\', 'app/Shelves/');
        $this->autoload('App\View\Components\\', 'app/View/Components/');
        $this->change($changed ?? []);
    }
}
