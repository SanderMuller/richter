<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A deleted class reaches no test when the diff removed its last use and nothing names it now.
 * A class that something can still find without its name keeps the selection undetermined.
 */
final class DeletedClassSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    /** An invoice page whose controller changes one line, and a class file that the diff deletes. */
    private function invoices(string $deleted, string $declaration, string $call, string $imports = '', bool $baseline = false): void
    {
        $this->write('routes/web.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/invoices', [\\App\\Http\\Controllers\\InvoiceController::class, 'index'])->name('invoices.index');\n");
        Route::get('/invoices', static fn (): string => '')->name('invoices.index');
        $this->write('tests/Feature/InvoicePageTest.php', "<?php\nit('lists invoices', fn () => \$this->get(route('invoices.index'))->assertOk());\n");
        $this->write('tests/Feature/UnrelatedTest.php', "<?php\nit('runs', fn () => expect(true)->toBeTrue());\n");

        $controller = static fn (string $body): string => "<?php\nnamespace App\\Http\\Controllers;\n\nfinal class InvoiceController\n{\n    public function index(): mixed\n    {\n        return {$body};\n    }\n}\n";
        $namespace = substr($deleted, 0, (int) strrpos($deleted, '\\'));

        $this->rewrite([
            'app/Http/Controllers/InvoiceController.php' => [$controller($call), $controller("'none'")],
            'app/' . str_replace(['App\\', '\\'], ['', '/'], $deleted) . '.php' => ["<?php\nnamespace {$namespace};\n{$imports}\n{$declaration}\n", null],
            // A baseline entry names the file, not code that used the class.
            ...$baseline ? ['phpstan-baseline.neon' => ["parameters:\n\tignoreErrors:\n\t\t-\n\t\t\tpath: app/" . str_replace(['App\\', '\\'], ['', '/'], $deleted) . ".php\n", "parameters:\n\tignoreErrors:\n"]] : [],
        ]);
    }

    #[Test]
    public function a_deleted_class_whose_last_use_the_diff_removed_reaches_no_test(): void
    {
        $formatter = "final class InvoiceFormatter\n{\n    public function format(string \$value): string\n    {\n        return trim(\$value);\n    }\n}";
        $this->invoices('App\\Support\\InvoiceFormatter', $formatter, "new \\App\\Support\\InvoiceFormatter()->format('x')");

        $result = $this->select();

        $this->assertSame(0, $result['exit'], implode("\n", $result['reasons']));
        $this->assertSame(['tests/Feature/InvoicePageTest.php'], $result['tests']);
    }

    #[Test]
    public function a_deleted_json_resource_whose_last_use_the_diff_removed_reaches_no_test(): void
    {
        // A collection of the same name in another directory does not find the resource.
        $this->write('app/Support/InvoiceSummaryCollection.php', "<?php\nnamespace App\\Support;\n\nfinal class InvoiceSummaryCollection\n{\n}\n");
        $resource = "final class InvoiceSummaryResource extends JsonResource\n{\n    public function toArray(\$request): array\n    {\n        return ['id' => 1];\n    }\n}";
        $this->invoices('App\\Http\\Resources\\InvoiceSummaryResource', $resource, '\\App\\Http\\Resources\\InvoiceSummaryResource::make(null)', "\nuse Illuminate\\Http\\Resources\\Json\\JsonResource;\n");

        $result = $this->select();

        $this->assertSame(0, $result['exit'], implode("\n", $result['reasons']));
        $this->assertSame(['tests/Feature/InvoicePageTest.php'], $result['tests']);
    }

    #[Test]
    public function a_deleted_class_that_a_file_still_names_keeps_the_selection_undetermined(): void
    {
        $this->write('app/Support/InvoiceExport.php', "<?php\nnamespace App\\Support;\n\n// Formats like InvoiceFormatter did.\nfinal class InvoiceExport\n{\n}\n");
        $this->invoices('App\\Support\\InvoiceFormatter', "final class InvoiceFormatter\n{\n}", 'new \\App\\Support\\InvoiceFormatter()');

        $this->assertUndetermined();
    }

    #[Test]
    public function a_deleted_class_whose_last_use_lies_outside_the_diff_paths_keeps_the_selection_undetermined(): void
    {
        $this->write('app/Support/InvoiceTotals.php', "<?php\nnamespace App\\Support;\n\nfinal class InvoiceTotals\n{\n}\n");
        $this->invoices('App\\Support\\InvoiceFormatter', "final class InvoiceFormatter\n{\n}", '\\App\\Support\\InvoiceFormatter::class');

        $this->assertUndetermined(['--diff-path' => ['app/Support']]);
    }

    #[Test]
    public function a_deleted_class_that_no_removed_php_line_named_keeps_the_selection_undetermined(): void
    {
        $this->invoices('App\\Support\\InvoiceFormatter', "final class InvoiceFormatter\n{\n}", "'old'", baseline: true);

        $this->assertUndetermined();
    }

    /** @return Iterator<string, array{0: string, 1: string, 2?: string}> */
    public static function foundWithoutTheirName(): Iterator
    {
        yield 'a possible listener' => ['App\\Support\\InvoiceMailer', "final class InvoiceMailer\n{\n    public function handle(\\App\\Events\\InvoicePaid \$event): void\n    {\n    }\n}"];
        yield 'a policy' => ['App\\Support\\InvoicePolicy', "final class InvoicePolicy\n{\n}"];
        yield 'a class with an attribute' => ['App\\Support\\InvoiceFormatter', "#[\\Illuminate\\Container\\Attributes\\Singleton]\nfinal class InvoiceFormatter\n{\n}"];
        yield 'a subclass of a framework type' => ['App\\Support\\InvoiceCommand', "final class InvoiceCommand extends Command\n{\n}", "\nuse Illuminate\\Console\\Command;\n"];
        yield 'a resource that a model finds by its name' => ['App\\Http\\Resources\\InvoiceResource', "final class InvoiceResource extends JsonResource\n{\n}", "\nuse Illuminate\\Http\\Resources\\Json\\JsonResource;\n"];
        yield 'a resource that a collection finds by its name' => ['App\\Http\\Resources\\InvoiceLineResource', "final class InvoiceLineResource extends JsonResource\n{\n}", "\nuse Illuminate\\Http\\Resources\\Json\\JsonResource;\n"];
        yield 'a resource collection that a model finds by its name' => ['App\\Http\\Resources\\InvoiceResourceCollection', "final class InvoiceResourceCollection extends ResourceCollection\n{\n}", "\nuse Illuminate\\Http\\Resources\\Json\\ResourceCollection;\n"];
        yield 'a resource that a resource collection finds by its name' => ['App\\Http\\Resources\\InvoiceNoteResource', "final class InvoiceNoteResource extends JsonResource\n{\n}", "\nuse Illuminate\\Http\\Resources\\Json\\JsonResource;\n"];
        yield 'a possible feature' => ['App\\Support\\InvoiceBeta', "final class InvoiceBeta\n{\n    public function resolve(mixed \$scope): bool\n    {\n        return false;\n    }\n}"];
    }

    #[Test]
    #[DataProvider('foundWithoutTheirName')]
    public function a_deleted_class_the_framework_can_find_without_its_name_keeps_the_selection_undetermined(string $class, string $declaration, string $imports = ''): void
    {
        $this->write('app/Models/Invoice.php', "<?php\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Model;\n\nfinal class Invoice extends Model\n{\n}\n");
        foreach (['InvoiceLineCollection', 'InvoiceNoteResourceCollection'] as $collection) {
            $this->write("app/Http/Resources/{$collection}.php", "<?php\nnamespace App\\Http\\Resources;\n\nuse Illuminate\\Http\\Resources\\Json\\ResourceCollection;\n\nfinal class {$collection} extends ResourceCollection\n{\n}\n");
        }

        $this->invoices($class, $declaration, "\\{$class}::class", $imports);

        $this->assertUndetermined();
    }

    /** @param  array<string, mixed>  $options */
    private function assertUndetermined(array $options = []): void
    {
        $result = $this->select($options);

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('the diff deletes file(s) whose class code or a package can still use', implode("\n", $result['reasons']));
    }
}
