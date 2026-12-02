<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Changes\ChangedSymbols;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Tests\TestCase;

final class InheritedMethodOverrideTest extends TestCase
{
    private const string ROUTE_KEY = "    public function getRouteKeyName(): string\n    {\n        return 'slug';\n    }\n";

    private ?string $workingTree = null;

    protected function tearDown(): void
    {
        if ($this->workingTree !== null) {
            File::deleteDirectory($this->workingTree);
        }

        parent::tearDown();
    }

    #[Test]
    public function an_added_method_the_framework_parent_already_gives_is_a_modification(): void
    {
        $result = $this->addTo(' extends \\Illuminate\\Database\\Eloquent\\Model', '', self::ROUTE_KEY);

        $this->assertFalse($result->hasOnlyAdditiveOrCosmeticChanges());
        $this->assertSame([['getRouteKeyName', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function an_added_static_hook_the_framework_parent_already_gives_is_a_modification(): void
    {
        $booted = "    protected static function booted(): void\n    {\n    }\n";

        $result = $this->addTo(' extends \\Illuminate\\Database\\Eloquent\\Model', '', $booted);

        $this->assertSame([['booted', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function an_added_method_a_package_trait_already_gives_is_a_modification(): void
    {
        $when = "    public function when(\$value = null, ?callable \$callback = null, ?callable \$default = null): static\n    {\n        return \$this;\n    }\n";

        $result = $this->addTo('', "    use \\Illuminate\\Support\\Traits\\Conditionable;\n\n", $when);

        $this->assertSame([['when', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function an_added_method_with_a_new_name_stays_additive(): void
    {
        $label = "    public function label(): string\n    {\n        return 'a';\n    }\n";

        $result = $this->addTo(' extends \\Illuminate\\Database\\Eloquent\\Model', '', $label);

        $this->assertTrue($result->hasOnlyAdditiveOrCosmeticChanges());
    }

    #[Test]
    public function an_app_parent_that_does_not_load_answers_from_its_source(): void
    {
        $this->writeApp('Support/BaseRecord.php', "<?php\n\nnamespace App\\Support;\n\nclass BaseRecord extends Base\n{\n}\n");
        $this->writeApp('Support/Base.php', "<?php\n\nnamespace App\\Support;\n\nclass Base\n{\n    public function getRouteKeyName(): string\n    {\n        return 'id';\n    }\n}\n");

        $result = $this->addTo(' extends \\App\\Support\\BaseRecord', '', self::ROUTE_KEY);

        $this->assertSame([['getRouteKeyName', MemberChange::CHANGE_MODIFIED]], $this->changes($result), 'the grandparent declares it');
    }

    #[Test]
    public function a_private_method_of_the_same_name_in_the_parent_is_not_overridden(): void
    {
        $this->writeApp('Support/Base.php', "<?php\n\nnamespace App\\Support;\n\nclass Base\n{\n    private function getRouteKeyName(): string\n    {\n        return 'id';\n    }\n}\n");

        $result = $this->addTo(' extends \\App\\Support\\Base', '', self::ROUTE_KEY);

        $this->assertTrue($result->hasOnlyAdditiveOrCosmeticChanges());
    }

    #[Test]
    public function an_app_parent_the_source_does_not_declare_it_in_stays_additive(): void
    {
        $this->writeApp('Support/Base.php', "<?php\n\nnamespace App\\Support;\n\nclass Base\n{\n}\n");

        $result = $this->addTo(' extends \\App\\Support\\Base', '', self::ROUTE_KEY);

        $this->assertTrue($result->hasOnlyAdditiveOrCosmeticChanges());
    }

    #[Test]
    public function a_parent_that_neither_loads_nor_reads_counts_as_giving_the_method(): void
    {
        $this->useWorkingTree();

        $result = $this->addTo(' extends \\App\\Support\\Missing', '', self::ROUTE_KEY);

        $this->assertSame([['getRouteKeyName', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function a_method_in_a_new_file_is_never_an_override(): void
    {
        $head = $this->source(' extends \\Illuminate\\Database\\Eloquent\\Model', '', self::ROUTE_KEY);

        $result = ChangedSymbols::classifyFile('app/Models/Article.php', $head, null, ['added' => $this->lines($head, 1), 'removed' => []], isNew: true);

        $this->assertNotContains(['getRouteKeyName', MemberChange::CHANGE_MODIFIED], $this->changes($result));
    }

    private function addTo(string $extends, string $prefix, string $method): ChangedFileSymbols
    {
        $base = $this->source($extends, $prefix, '');
        $head = $this->source($extends, $prefix, $method);
        $methodStart = substr_count($base, "\n");

        return ChangedSymbols::classifyFile('app/Models/Article.php', $head, $base, ['added' => array_slice($this->lines($head, 1), $methodStart - 1, substr_count($method, "\n")), 'removed' => []]);
    }

    private function source(string $extends, string $prefix, string $method): string
    {
        return "<?php\n\nnamespace App\\Models;\n\nclass Article{$extends}\n{\n{$prefix}{$method}}\n";
    }

    /** @return list<array{line: int, text: string}> */
    private function lines(string $source, int $from): array
    {
        $lines = [];

        foreach (explode("\n", $source) as $index => $text) {
            if ($index + 1 >= $from) {
                $lines[] = ['line' => $index + 1, 'text' => $text];
            }
        }

        return $lines;
    }

    /** @return list<array{string, string}> */
    private function changes(ChangedFileSymbols $result): array
    {
        return array_map(static fn (MemberChange $member): array => [$member->name, $member->change], $result->members);
    }

    private function writeApp(string $relative, string $source): void
    {
        $path = $this->useWorkingTree() . '/app/' . $relative;
        File::ensureDirectoryExists(dirname($path));
        File::put($path, $source);
    }

    private function useWorkingTree(): string
    {
        if ($this->workingTree === null) {
            $this->workingTree = sys_get_temp_dir() . '/richter-override-' . bin2hex(random_bytes(8));
            mkdir($this->workingTree . '/app', recursive: true);

            $app = $this->app;
            $this->assertInstanceOf(Application::class, $app);
            $app->setBasePath($this->workingTree);
        }

        return $this->workingTree;
    }
}
