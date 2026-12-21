<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Changes\DeletedClass;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

final class DeletedClassTest extends TestCase
{
    use SelectsForWrittenCode;

    /**
     * Whether the deleted class reads with no members, when a controller lost the line that built it.
     *
     * @param  array<string, string>  $sources  class => base source
     */
    private function settles(string $class, array $sources, string $head = 'HEAD'): bool
    {
        $file = 'app/' . str_replace(['App\\', '\\'], ['', '/'], $class) . '.php';
        $changed = [new ChangedFileSymbols($file, $class, [new MemberChange('', MemberChange::KIND_CLASS, MemberChange::CHANGE_REMOVED, resolvable: false)], cosmeticOnly: false)];
        $hunks = [
            $file => ['added' => [], 'removed' => [['line' => 1, 'text' => '<?php']], 'oldPath' => $file, 'isNew' => false],
            'app/Http/Controllers/LedgerController.php' => ['added' => [], 'removed' => [['line' => 9, 'text' => "        return new \\{$class}();"]], 'oldPath' => 'app/Http/Controllers/LedgerController.php', 'isNew' => false],
        ];
        $classSource = static fn (string $name, bool $base): ?string => $base ? $sources[$name] ?? null : null;

        return DeletedClass::settle($changed, $hunks, $head, $classSource)[0]->members === [];
    }

    #[Test]
    public function only_a_diff_of_the_working_tree_settles_a_deleted_class(): void
    {
        $sources = ['App\\Support\\LedgerRounding' => "<?php\nnamespace App\\Support;\n\nfinal class LedgerRounding\n{\n}\n"];

        $this->assertFalse($this->settles('App\\Support\\LedgerRounding', $sources, 'feature'));
        $this->assertTrue($this->settles('App\\Support\\LedgerRounding', $sources));
    }

    /** @return Iterator<string, array{string, array<string, string>}> */
    public static function reachableWithoutTheirName(): Iterator
    {
        yield 'a file that also declares a function' => ['App\\Support\\LedgerTotals', ['App\\Support\\LedgerTotals' => "<?php\nnamespace App\\Support;\n\nfunction ledger_total(): int\n{\n    return 1;\n}\n\nfinal class LedgerTotals\n{\n}\n"]];
        yield 'a file with two classes' => ['App\\Support\\LedgerTotals', ['App\\Support\\LedgerTotals' => "<?php\nnamespace App\\Support;\n\nfinal class LedgerTotals\n{\n}\n\nfinal class LedgerLines\n{\n}\n"]];
        yield 'an app ancestor that extends a framework type' => ['App\\Support\\LedgerCommand', [
            'App\\Support\\LedgerCommand' => "<?php\nnamespace App\\Support;\n\nfinal class LedgerCommand extends \\App\\Console\\BaseCommand\n{\n}\n",
            'App\\Console\\BaseCommand' => "<?php\nnamespace App\\Console;\n\nabstract class BaseCommand extends \\Illuminate\\Console\\Command\n{\n}\n",
        ]];
        yield 'an app ancestor that cannot be read' => ['App\\Support\\LedgerCommand', ['App\\Support\\LedgerCommand' => "<?php\nnamespace App\\Support;\n\nfinal class LedgerCommand extends \\App\\Console\\BaseCommand\n{\n}\n"]];
        yield 'an invokable listener' => ['App\\Support\\LedgerMailer', ['App\\Support\\LedgerMailer' => "<?php\nnamespace App\\Support;\n\nfinal class LedgerMailer\n{\n    public function __invoke(\\App\\Events\\LedgerClosed \$event): void\n    {\n    }\n}\n"]];
        yield 'a listener with a named handle method' => ['App\\Support\\LedgerMailer', ['App\\Support\\LedgerMailer' => "<?php\nnamespace App\\Support;\n\nfinal class LedgerMailer\n{\n    public function handleLedgerClosed(\\App\\Events\\LedgerClosed \$event): void\n    {\n    }\n}\n"]];
        yield 'an attribute on a method' => ['App\\Support\\LedgerRoutes', ['App\\Support\\LedgerRoutes' => "<?php\nnamespace App\\Support;\n\nfinal class LedgerRoutes\n{\n    #[\\Vendor\\Routing\\Get('/ledger')]\n    public function show(): void\n    {\n    }\n}\n"]];
    }

    /** @param  array<string, string>  $sources */
    #[Test]
    #[DataProvider('reachableWithoutTheirName')]
    public function a_deleted_class_that_code_can_reach_without_its_name_keeps_its_members(string $class, array $sources): void
    {
        $this->assertFalse($this->settles($class, $sources));
    }

    #[Test]
    public function a_resource_whose_app_base_extends_json_resource_is_found_by_its_model(): void
    {
        $sources = [
            'App\\Http\\Resources\\LedgerResource' => "<?php\nnamespace App\\Http\\Resources;\n\nfinal class LedgerResource extends BaseResource\n{\n}\n",
            'App\\Http\\Resources\\BaseResource' => "<?php\nnamespace App\\Http\\Resources;\n\nabstract class BaseResource extends \\Illuminate\\Http\\Resources\\Json\\JsonResource\n{\n}\n",
        ];
        $this->assertTrue($this->settles('App\\Http\\Resources\\LedgerResource', $sources));

        $this->write('app/Models/Ledger.php', "<?php\nnamespace App\\Models;\n\nfinal class Ledger extends \\Illuminate\\Database\\Eloquent\\Model\n{\n}\n");

        $this->assertFalse($this->settles('App\\Http\\Resources\\LedgerResource', $sources));
    }

    #[Test]
    public function a_resource_in_a_sub_namespace_is_found_by_the_model_in_the_same_sub_namespace(): void
    {
        $resource = 'App\\Http\\Resources\\Billing\\LedgerResource';
        $sources = [$resource => "<?php\nnamespace App\\Http\\Resources\\Billing;\n\nfinal class LedgerResource extends \\Illuminate\\Http\\Resources\\Json\\JsonResource\n{\n}\n"];
        $this->assertTrue($this->settles($resource, $sources));

        $this->write('app/Models/Billing/Ledger.php', "<?php\nnamespace App\\Models\\Billing;\n\nfinal class Ledger extends \\Illuminate\\Database\\Eloquent\\Model\n{\n}\n");

        $this->assertFalse($this->settles($resource, $sources));
    }

    #[Test]
    public function a_resource_is_found_by_a_model_that_loads_from_outside_the_app_directory(): void
    {
        $resource = 'App\\Http\\Resources\\MappedLedgerResource';
        $sources = [$resource => "<?php\nnamespace App\\Http\\Resources;\n\nfinal class MappedLedgerResource extends \\Illuminate\\Http\\Resources\\Json\\JsonResource\n{\n}\n"];
        $this->write('domain/Models/MappedLedger.php', "<?php\nnamespace App\\Models;\n\nfinal class MappedLedger extends \\Illuminate\\Database\\Eloquent\\Model\n{\n}\n");
        $this->autoload('App\\Models\\', 'domain/Models/');

        $this->assertFalse($this->settles($resource, $sources));
    }

    #[Test]
    public function a_resource_is_found_by_a_collection_that_loads_from_another_directory(): void
    {
        $resource = 'App\\Http\\Resources\\JournalResource';
        $sources = [$resource => "<?php\nnamespace App\\Http\\Resources;\n\nfinal class JournalResource extends \\Illuminate\\Http\\Resources\\Json\\JsonResource\n{\n}\n"];
        $this->write('domain/Resources/JournalCollection.php', "<?php\nnamespace App\\Http\\Resources;\n\nfinal class JournalCollection extends \\Illuminate\\Http\\Resources\\Json\\ResourceCollection\n{\n}\n");
        $this->autoload('App\\Http\\Resources\\', 'domain/Resources/');

        $this->assertFalse($this->settles($resource, $sources));
    }
}
