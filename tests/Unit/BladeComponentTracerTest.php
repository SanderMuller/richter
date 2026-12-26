<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;
use SanderMuller\Richter\Tracers\BladeComponentTracer;

final class BladeComponentTracerTest extends TestCase
{
    use SelectsForWrittenCode;

    /** @return Iterator<string, array{string, list<string>}> */
    public static function views(): Iterator
    {
        yield 'a tag' => ['<x-shelf-label />', ['ShelfLabel']];
        yield 'the long form of a tag' => ['<x:shelf-label />', ['ShelfLabel']];
        yield 'a component named at runtime' => ['<x-dynamic-component :component="$name" />', ['ShelfRibbon', 'ShelfLabel']];
        yield 'a component named at runtime, with other attributes first' => ["<x-dynamic-component\n    class=\"a\"\n    :component=\"\$name\"\n/>", ['ShelfRibbon', 'ShelfLabel']];
        yield 'a dynamic component with a stated name' => ['<x-dynamic-component component="shelf-label" />', ['ShelfLabel']];
        yield 'a comment' => ['{{-- <x-shelf-label /> --}}', []];
        yield 'a component that is only a view' => ['<x-shelf-row />', []];
        yield 'a prefix that nothing registers' => ['<x-shelves::shelf-label />', []];
        yield 'a slot' => ['<x-slot:shelf-label>a</x-slot>', []];
    }

    /** @param  list<string>  $components */
    #[DataProvider('views')]
    #[Test]
    public function a_view_links_to_the_class_components_it_can_render(string $view, array $components): void
    {
        foreach (['ShelfLabel', 'ShelfRibbon'] as $name) {
            $this->write("app/View/Components/{$name}.php", "<?php\nnamespace App\\View\\Components;\n\nfinal class {$name} extends \\Illuminate\\View\\Component\n{\n    public function render(): string\n    {\n        return 'a';\n    }\n}\n");
        }

        $this->write('app/View/Components/ShelfOptions.php', "<?php\nnamespace App\\View\\Components;\n\nfinal class ShelfOptions\n{\n}\n");
        $this->write('resources/views/shelves.blade.php', $view);
        $this->autoload('App\View\Components\\', 'app/View/Components/');

        $edges = array_filter(new BladeComponentTracer()->trace(base_path()), static fn (array $edge): bool => $edge['source'] === 'view::blade__shelves');

        $this->assertEqualsCanonicalizing(array_map(static fn (string $name): array => ['source' => 'view::blade__shelves', 'target' => "App\\View\\Components\\{$name}", 'type' => 'view-uses-class'], $components), array_values($edges));
    }
}
