<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A service provider gives an app class to a package, which runs it where no app code calls it. A
 * unit test of the class shows one way it runs, so it does not make the selection complete.
 */
final class GivenToPackageSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    protected function setUp(): void
    {
        parent::setUp();
        // The tracers draw `new` and static-call edges only to a class they can load, as in a running app.
        $this->autoload('App\\Shelf\\', 'app/Shelf/');
        $this->autoload('App\\Livewire\\Shelf\\', 'app/Livewire/Shelf/');
    }

    private function provider(string $line, string $file = 'app/Providers/ShelfServiceProvider.php'): void
    {
        $namespace = str_replace('/', '\\', ucfirst(dirname($file)));
        $class = basename($file, '.php');
        $this->write($file, "<?php\nnamespace {$namespace};\n\nuse App\\Shelf\\LabelWriter;\nuse Illuminate\\Support\\ServiceProvider;\n\nfinal class {$class} extends ServiceProvider\n{\n    public function boot(): void\n    {\n        {$line}\n    }\n}\n");
    }

    /** PHP keeps the first `LabelWriter` that it loads, so each version states the package type. */
    private function writer(string $label, string $signature = 'final class LabelWriter implements \\Illuminate\\Contracts\\Support\\Responsable', string $namespace = 'App\\Shelf'): string
    {
        return "<?php\nnamespace {$namespace};\n\n{$signature}\n{\n    public function toResponse(\$request): string\n    {\n        return '{$label}';\n    }\n}\n";
    }

    /** @param  array<string, array{0: string, 1: string}>|null  $changes */
    private function assertWithdrawn(?array $changes = null): void
    {
        $changes ??= ['app/Shelf/LabelWriter.php' => [$this->writer('old'), $this->writer('new')]];
        $this->write('tests/Unit/LabelWriterTest.php', "<?php\nuse App\\Shelf\\LabelWriter;\nit('writes', fn () => expect(new LabelWriter()->toResponse(null))->toBe('new'));\n");
        $this->change($changes);

        $result = $this->select();

        $this->assertSame(['tests/Unit/LabelWriterTest.php'], $result['tests']);
        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('gives', implode("\n", $result['reasons']));
        $this->assertStringContainsString((string) array_key_first($changes), implode("\n", $result['reasons']));
    }

    #[Test]
    #[DataProvider('gifts')]
    public function a_unit_test_of_a_class_that_a_package_gets_does_not_complete_the_selection(string $line, string $file = 'app/Providers/ShelfServiceProvider.php'): void
    {
        $this->provider($line, $file);

        $this->assertWithdrawn();
    }

    /** @return iterable<string, array{0: string, 1?: string}> */
    public static function gifts(): iterable
    {
        yield 'by name' => ['\\Acme\\Labels\\Labels::writeUsing(LabelWriter::class);'];
        yield 'as an object' => ["\\Acme\\Labels\\Labels::listen('print', new LabelWriter());"];
        yield 'as a mixin' => ['\\Illuminate\\Http\\Request::mixin(new LabelWriter());'];
        yield 'in a list' => ["\\Acme\\Labels\\Labels::writers(['shelf' => [LabelWriter::class]]);"];
        yield 'further in a chain' => ['\\Acme\\Labels\\Labels::configure()->withWriters([LabelWriter::class]);'];
        yield 'to an object' => ['$labels = \\Acme\\Labels\\Labels::instance(); $labels->use(writer: LabelWriter::class);'];
        yield 'as the binding of a package type' => ['$this->app->bind(\\Acme\\Labels\\Writer::class, LabelWriter::class);'];
        yield 'as the binding of a name' => ["\$this->app->singleton('labels.writer', LabelWriter::class);"];
        yield 'as the result of an arrow function' => ['$this->app->bind(\\Acme\\Labels\\Writer::class, fn (): LabelWriter => new LabelWriter());'];
        yield 'as the result of a closure' => ['\\Acme\\Labels\\Labels::extend(\'shelf\', function (): LabelWriter { return new LabelWriter(); });'];
        yield 'for a package type that one class needs' => ['$this->app->when(\\App\\Shelf\\Shelf::class)->needs(\\Acme\\Labels\\Writer::class)->give(LabelWriter::class);'];
        yield 'as a string' => ["\$this->app->singleton('labels.writer', 'App\\\\Shelf\\\\LabelWriter');"];
        yield 'as a binding with named arguments' => ['$this->app->bind(concrete: LabelWriter::class, abstract: \\Acme\\Labels\\Writer::class);'];
        yield 'as a closure that names the package type' => ['$this->app->singleton(function (): \\Acme\\Labels\\Writer { return new LabelWriter(); });'];
        yield 'in a callback of the provider' => ["\$this->callAfterResolving('view', fn (): string => new LabelWriter()->toResponse(null));"];
        yield 'in a condition of a schedule' => ['\\Illuminate\\Support\\Facades\\Schedule::call(fn (): int => 1)->when(fn (): string => new LabelWriter()->toResponse(null));'];
        yield 'to an optional object' => ['$labels = \\Acme\\Labels\\Labels::instance(); $labels?->use(LabelWriter::class);'];
        yield 'through a method that the container also has' => ['\\Acme\\Labels\\Labels::make(LabelWriter::class); \\Acme\\Labels\\Labels::extend(LabelWriter::class);'];
        yield 'as a tag' => ["\$this->app->tag([LabelWriter::class], 'writers');"];
        yield 'as a listener' => ["\\Illuminate\\Support\\Facades\\Event::listen('printed', [LabelWriter::class, 'toResponse']);"];
        yield 'as a listener with named arguments' => ["\\Illuminate\\Support\\Facades\\Event::listen(listener: LabelWriter::class, events: 'printed');"];
        yield 'in a callback of the container' => ['$this->app->resolving(\\Acme\\Labels\\Labels::class, function ($labels): void { $labels->use(new LabelWriter()); }); $this->app->afterResolving(\\Acme\\Labels\\Labels::class, fn (): string => new LabelWriter()->toResponse(null));'];
        yield 'as a middleware alias' => ["\$this->app['router']->aliasMiddleware('label', LabelWriter::class);"];
        yield 'as a Blade directive' => ["\\Illuminate\\Support\\Facades\\Blade::directive('label', [LabelWriter::class, 'toResponse']);"];
        yield 'through the container' => ['$this->app->bind(\\Acme\\Labels\\Writer::class, fn ($app) => $app->make(LabelWriter::class));'];
        yield 'in a package object' => ['\\Acme\\Labels\\Labels::use(new \\Acme\\Labels\\Cached(new LabelWriter()));'];
        yield 'from a named constructor' => ['\\Acme\\Labels\\Labels::use([LabelWriter::plain()]);'];
        yield 'in the code of a closure' => ['\\Acme\\Labels\\Labels::printUsing(function ($request): string { return app(LabelWriter::class)->toResponse($request); });'];
        yield 'from a provider in another folder' => ['\\Acme\\Labels\\Labels::writeUsing(LabelWriter::class);', 'app/Shelf/Boot.php'];
    }

    #[Test]
    public function a_class_in_a_livewire_folder_that_a_package_gets_is_not_an_entry_point(): void
    {
        $this->provider("\\Livewire\\Livewire::listen('request', new \\App\\Livewire\\Shelf\\LabelHook());");
        $hook = fn (string $label): string => $this->writer($label, 'final class LabelHook', 'App\\Livewire\\Shelf');
        $this->write('tests/Unit/LabelHookTest.php', "<?php\nuse App\\Livewire\\Shelf\\LabelHook;\nit('writes', fn () => expect(new LabelHook()->toResponse(null))->toBe('new'));\n");
        $this->change(['app/Livewire/Shelf/LabelHook.php' => [$hook('old'), $hook('new')]]);

        $result = $this->select();

        $this->assertSame(['tests/Unit/LabelHookTest.php'], $result['tests']);
        $this->assertSame(2, $result['exit']);
    }

    #[Test]
    public function code_that_only_a_class_from_a_package_calls_withdraws_the_selection(): void
    {
        $this->provider('\\Acme\\Labels\\Labels::writeUsing(LabelWriter::class);');
        $this->write('app/Shelf/LabelWriter.php', "<?php\nnamespace App\\Shelf;\n\nfinal class LabelWriter implements \\Illuminate\\Contracts\\Support\\Responsable\n{\n    public function toResponse(\$request): string\n    {\n        return new LabelText()->text();\n    }\n}\n");
        $text = static fn (string $text): string => "<?php\nnamespace App\\Shelf;\n\nfinal class LabelText\n{\n    public function text(): string\n    {\n        return '{$text}';\n    }\n}\n";

        $this->assertWithdrawn(['app/Shelf/LabelText.php' => [$text('old'), $text('new')]]);
    }

    #[Test]
    public function the_parent_of_a_class_that_a_package_gets_withdraws_the_selection(): void
    {
        $this->provider('\\Acme\\Labels\\Labels::writeUsing(LabelWriter::class);');
        $this->write('app/Shelf/LabelWriter.php', "<?php\nnamespace App\\Shelf;\n\nfinal class LabelWriter extends TextWriter\n{\n}\n");
        $parent = fn (string $label): string => $this->writer($label, 'abstract class TextWriter implements \\Illuminate\\Contracts\\Support\\Responsable');
        $this->write('tests/Unit/TextWriterTest.php', "<?php\nuse App\\Shelf\\TextWriter;\nit('writes', fn () => expect((new class extends TextWriter {})->toResponse(null))->toBe('new'));\n");
        $this->change(['app/Shelf/TextWriter.php' => [$parent('old'), $parent('new')]]);

        $result = $this->select();

        $this->assertSame(['tests/Unit/TextWriterTest.php'], $result['tests']);
        $this->assertSame(['a service provider gives a package a class that runs the change, so the tests that run it cannot be found: app/Shelf/TextWriter.php (through App\\Shelf\\LabelWriter)'], $result['reasons']);
    }

    #[Test]
    public function code_behind_the_parent_of_a_class_that_a_package_gets_withdraws_the_selection(): void
    {
        $this->provider('\\Acme\\Labels\\Labels::writeUsing(LabelWriter::class);');
        $this->write('app/Shelf/LabelWriter.php', "<?php\nnamespace App\\Shelf;\n\nfinal class LabelWriter extends TextWriter\n{\n}\n");
        $this->write('app/Shelf/TextWriter.php', "<?php\nnamespace App\\Shelf;\n\nabstract class TextWriter implements \\Illuminate\\Contracts\\Support\\Responsable\n{\n    public function toResponse(\$request): string\n    {\n        return new LabelText()->text();\n    }\n}\n");
        $text = static fn (string $text): string => "<?php\nnamespace App\\Shelf;\n\nfinal class LabelText\n{\n    public function text(): string\n    {\n        return '{$text}';\n    }\n}\n";
        $this->write('tests/Unit/LabelTextTest.php', "<?php\nuse App\\Shelf\\LabelText;\nit('writes', fn () => expect(new LabelText()->text())->toBe('new'));\n");
        $this->change(['app/Shelf/LabelText.php' => [$text('old'), $text('new')]]);

        $this->assertSame(2, $this->select()['exit']);
    }

    #[Test]
    public function code_in_a_livewire_folder_that_a_given_class_calls_is_not_an_entry_point(): void
    {
        $this->provider("\\Livewire\\Livewire::listen('request', new LabelWriter());");
        $this->write('app/Shelf/LabelWriter.php', "<?php\nnamespace App\\Shelf;\n\nfinal class LabelWriter implements \\Illuminate\\Contracts\\Support\\Responsable\n{\n    public function toResponse(\$request): string\n    {\n        return new \\App\\Livewire\\Shelf\\HookText()->text();\n    }\n}\n");
        $text = static fn (string $text): string => "<?php\nnamespace App\\Livewire\\Shelf;\n\nfinal class HookText\n{\n    public function text(): string\n    {\n        return '{$text}';\n    }\n}\n";
        $this->write('tests/Unit/HookTextTest.php', "<?php\nuse App\\Livewire\\Shelf\\HookText;\nit('writes', fn () => expect(new HookText()->text())->toBe('new'));\n");
        $this->change(['app/Livewire/Shelf/HookText.php' => [$text('old'), $text('new')]]);

        $this->assertSame(2, $this->select()['exit']);
    }

    #[Test]
    public function a_plain_class_in_a_livewire_folder_on_the_way_is_not_an_entry_point(): void
    {
        $this->provider("\\Livewire\\Livewire::listen('request', new LabelWriter());");
        $this->write('app/Shelf/LabelWriter.php', "<?php\nnamespace App\\Shelf;\n\nfinal class LabelWriter implements \\Illuminate\\Contracts\\Support\\Responsable\n{\n    public function toResponse(\$request): string\n    {\n        return new \\App\\Livewire\\Shelf\\Formatter()->format();\n    }\n}\n");
        $this->write('app/Livewire/Shelf/Formatter.php', "<?php\nnamespace App\\Livewire\\Shelf;\n\nfinal class Formatter\n{\n    public function format(): string\n    {\n        return new \\App\\Shelf\\LabelText()->text();\n    }\n}\n");
        $text = static fn (string $text): string => "<?php\nnamespace App\\Shelf;\n\nfinal class LabelText\n{\n    public function text(): string\n    {\n        return '{$text}';\n    }\n}\n";
        $this->write('tests/Unit/LabelTextTest.php', "<?php\nuse App\\Shelf\\LabelText;\nit('writes', fn () => expect(new LabelText()->text())->toBe('new'));\n");
        $this->change(['app/Shelf/LabelText.php' => [$text('old'), $text('new')]]);

        $this->assertSame(2, $this->select()['exit']);
    }

    #[Test]
    public function a_class_that_is_no_service_provider_gives_nothing_away(): void
    {
        $this->write('app/Shelf/PriceProvider.php', "<?php\nnamespace App\\Shelf;\n\nfinal class PriceProvider extends BasePriceProvider\n{\n    public function prices(\\Acme\\Prices\\Client \$client): void\n    {\n        \$client->send(new LabelWriter());\n    }\n}\n");
        $this->write('app/Shelf/BasePriceProvider.php', "<?php\nnamespace App\\Shelf;\n\nabstract class BasePriceProvider\n{\n}\n");
        $this->write('tests/Unit/LabelWriterTest.php', "<?php\nuse App\\Shelf\\LabelWriter;\nit('writes', fn () => expect(new LabelWriter()->toResponse(null))->toBe('new'));\n");
        $this->change(['app/Shelf/LabelWriter.php' => [$this->writer('old'), $this->writer('new')]]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Unit/LabelWriterTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    #[DataProvider('followed')]
    public function a_registration_that_gives_nothing_to_a_package_keeps_the_selection(string $line): void
    {
        $this->provider($line);
        $this->write('app/Shelf/Writer.php', "<?php\nnamespace App\\Shelf;\n\ninterface Writer\n{\n    public function toResponse(\$request): string;\n}\n");
        $this->write('tests/Unit/LabelWriterTest.php', "<?php\nuse App\\Shelf\\LabelWriter;\nit('writes', fn () => expect(new LabelWriter()->toResponse(null))->toBe('new'));\n");
        $this->change(['app/Shelf/LabelWriter.php' => [
            $this->writer('old', 'final class LabelWriter implements \\Illuminate\\Contracts\\Support\\Responsable, Writer'),
            $this->writer('new', 'final class LabelWriter implements \\Illuminate\\Contracts\\Support\\Responsable, Writer'),
        ]]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Unit/LabelWriterTest.php'], 'reasons' => []], $this->select());
    }

    /** @return iterable<string, array{0: string}> */
    public static function followed(): iterable
    {
        yield 'a binding of an app interface' => ['$this->app->bind(\\App\\Shelf\\Writer::class, LabelWriter::class);'];
        yield 'a binding of the class itself' => ['$this->app->singleton(LabelWriter::class);'];
        yield 'a binding of the class with only a closure' => ['$this->app->singleton(fn (): LabelWriter => new LabelWriter());'];
        yield 'a binding of the class with a closure' => ['$this->app->singleton(LabelWriter::class, fn (): LabelWriter => new LabelWriter());'];
        yield 'an app interface that one class needs' => ['$this->app->when(\\App\\Shelf\\Shelf::class)->needs(\\App\\Shelf\\Writer::class)->give(LabelWriter::class);'];
        yield 'a binding with named arguments' => ['$this->app->bind(concrete: LabelWriter::class, abstract: \\App\\Shelf\\Writer::class);'];
        yield 'a call of its own code' => ['$this->print(new LabelWriter()); \\App\\Shelf\\Printer::use(LabelWriter::class); (new \\App\\Shelf\\Printer())->use(LabelWriter::class);'];
        yield 'an event that a listener gets' => ["\\Illuminate\\Support\\Facades\\Event::listen(LabelWriter::class, fn (): string => 'printed');"];
        yield 'a known limit: a call of an app object from the container' => ['app(\\App\\Shelf\\Printer::class)->use(new LabelWriter()); $this->app->make(\\App\\Shelf\\Printer::class)->use(new LabelWriter());'];
        yield 'callables that nothing calls' => ['$use = \\Acme\\Labels\\Labels::use(...); $needs = $this->app->when(LabelWriter::class)->needs(...)->give(...);'];
        yield 'a call inside the class' => ['$this->app->make(LabelWriter::class)->toResponse(null);'];
    }

    #[Test]
    public function a_provider_that_extends_an_app_class_with_any_name_counts(): void
    {
        $this->write('app/Shelf/Module.php', "<?php\nnamespace App\\Shelf;\n\nabstract class Module extends \\Illuminate\\Support\\ServiceProvider\n{\n}\n");
        $this->write('app/Shelf/Boot.php', "<?php\nnamespace App\\Shelf;\n\nfinal class Boot extends Module\n{\n    public function boot(): void\n    {\n        \\Acme\\Labels\\Labels::writeUsing(LabelWriter::class);\n    }\n}\n");

        $this->assertWithdrawn();
    }

    #[Test]
    public function a_binding_property_of_a_package_type_withdraws_the_selection(): void
    {
        $this->write('app/Providers/ShelfServiceProvider.php', "<?php\nnamespace App\\Providers;\n\nfinal class ShelfServiceProvider extends \\Illuminate\\Support\\ServiceProvider\n{\n    public array \$bindings = [\\Acme\\Labels\\Writer::class => \\App\\Shelf\\LabelWriter::class];\n}\n");

        $this->assertWithdrawn();
    }

    #[Test]
    public function a_given_class_that_does_not_load_keeps_an_unrelated_selection(): void
    {
        $this->provider('\\Acme\\Labels\\Labels::writeUsing(\\App\\Shelf\\OptionalWriter::class);');
        $this->write('app/Shelf/OptionalWriter.php', "<?php\nnamespace App\\Shelf;\n\nfinal class OptionalWriter extends \\Acme\\Missing\\Writer\n{\n}\n");
        $this->write('tests/Unit/LabelWriterTest.php', "<?php\nuse App\\Shelf\\LabelWriter;\nit('writes', fn () => expect(new LabelWriter()->toResponse(null))->toBe('new'));\n");
        $this->change(['app/Shelf/LabelWriter.php' => [$this->writer('old'), $this->writer('new')]]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Unit/LabelWriterTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_route_that_reaches_the_class_keeps_the_selection(): void
    {
        $this->provider('\\Acme\\Labels\\Labels::writeUsing(LabelWriter::class);');
        $this->write('app/Http/Controllers/LabelController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Shelf\\LabelWriter;\n\nfinal class LabelController\n{\n    public function show(LabelWriter \$writer): string\n    {\n        return \$writer->toResponse(null);\n    }\n}\n");
        $this->write('routes/web.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/label', [\\App\\Http\\Controllers\\LabelController::class, 'show'])->name('label.show');\n");
        Route::get('/label', static fn (): string => '')->name('label.show');
        $this->write('tests/Feature/LabelPageTest.php', "<?php\nit('shows a label', fn () => \$this->get(route('label.show'))->assertSee('new'));\n");
        $this->change(['app/Shelf/LabelWriter.php' => [$this->writer('old'), $this->writer('new')]]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/LabelPageTest.php'], 'reasons' => []], $this->select());
    }
}
