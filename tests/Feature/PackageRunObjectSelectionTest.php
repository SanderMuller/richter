<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * App code builds an object with `new` and gives it to a package, as in `->through([new CheckIsbn()])`.
 * The package then calls `handle()` or `__invoke()` on it. The class states no package type, so the
 * source shows no call. A change to that method selects the tests of the code that builds the object.
 */
final class PackageRunObjectSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    /** @return Iterator<string, array{0: string, 1: array<string, string>, 2: string, 3?: string, 4?: string}> namespace, classes, what the package gets, the method it calls, the object of the typed call */
    public static function shapes(): Iterator
    {
        $body = 'return $next($step + 1);';
        $method = static fn (string $name): string => "    public function {$name}(int \$step, \\Closure \$next): mixed\n    {\n        {$body}\n    }\n";
        $class = static fn (string $namespace, string $head, string $members): string => "<?php\nnamespace App\\{$namespace};\n\n{$head}\n{\n{$members}}\n";

        yield 'handle()' => ['RunHandle', ['CountStep' => $class('RunHandle', 'final class CountStep', $method('handle'))], 'new CountStep()'];
        yield '__invoke()' => ['RunInvoke', ['CountStep' => $class('RunInvoke', 'final class CountStep', $method('__invoke'))], 'new CountStep()', '__invoke'];
        yield 'handle() of an app parent' => ['RunParent', [
            'CountStep' => $class('RunParent', 'abstract class CountStep', $method('handle')),
            'CountBookStep' => $class('RunParent', 'final class CountBookStep extends CountStep', ''),
        ], 'new CountBookStep()'];
        yield 'handle() of a trait' => ['RunTrait', [
            'CountStep' => $class('RunTrait', 'trait CountStep', $method('handle')),
            'CountBookStep' => $class('RunTrait', 'final class CountBookStep', "    use CountStep;\n"),
        ], 'new CountBookStep()'];
        yield 'an object that a static method of its class builds' => ['RunNamed', [
            'CountStep' => $class('RunNamed', 'final class CountStep', "    public static function make(): self\n    {\n        return new self();\n    }\n\n" . $method('handle')),
        ], 'CountStep::make()'];

        yield 'an object that the container builds' => ['RunContainer', ['CountStep' => $class('RunContainer', 'final class CountStep', $method('handle'))], 'app(CountStep::class)'];
        yield 'an object that a package builds from the class name' => ['RunName', ['CountStep' => $class('RunName', 'final class CountStep', $method('handle'))], 'CountStep::class', 'handle', 'new CountStep()'];

        foreach (['new static()', 'app(static::class)'] as $built) {
            $make = "    public static function make(): static\n    {\n        return {$built};\n    }\n";
            $directory = $built === 'new static()' ? 'RunMade' : 'RunResolved';

            yield "an object that a static method of a trait gives with {$built}" => ["{$directory}Trait", [
                'CountStep' => $class("{$directory}Trait", 'final class CountStep', "    use Makes;\n\n" . $method('handle')),
                'Makes' => $class("{$directory}Trait", 'trait Makes', $make),
            ], 'CountStep::make()'];
            yield "an object that a static method of a parent gives with {$built}" => ["{$directory}Parent", [
                'CountStep' => $class("{$directory}Parent", 'final class CountStep extends Step', $method('handle')),
                'Step' => $class("{$directory}Parent", 'abstract class Step', $make),
            ], 'CountStep::make()'];
        }
    }

    /** @param  array<string, string>  $files */
    #[DataProvider('shapes')]
    #[Test]
    public function a_change_to_the_method_a_package_calls_selects_the_tests_of_the_code_that_builds_the_object(string $namespace, array $files, string $object, string $method = 'handle', ?string $receiver = null): void
    {
        foreach ($files as $name => $source) {
            $this->write("app/{$namespace}/{$name}.php", $source);
        }

        $receiver ??= $object;

        $this->write("app/{$namespace}/ImportBook.php", <<<PHP
            <?php
            namespace App\\{$namespace};

            use Illuminate\Support\Facades\Pipeline;

            final class ImportBook
            {
                public function execute(int \$book): mixed
                {
                    return Pipeline::send(\$book)->through([{$object}])->thenReturn();
                }
            }
            PHP);
        // With a typed call to the method, only the built object can select the import test: the change
        // no longer counts for the whole class.
        $this->write("app/{$namespace}/PreviewBook.php", <<<PHP
            <?php
            namespace App\\{$namespace};

            final class PreviewBook
            {
                public function execute(int \$book): mixed
                {
                    return ({$receiver})->{$method}(\$book, static fn (int \$step): int => \$step);
                }
            }
            PHP);
        $this->write("tests/Feature/{$namespace}PreviewTest.php", <<<PHP
            <?php
            use App\\{$namespace}\PreviewBook;
            it('previews a book', fn () => expect(new PreviewBook()->execute(1))->toBe(2));
            PHP);
        $this->write("tests/Feature/{$namespace}ImportTest.php", <<<PHP
            <?php
            use App\\{$namespace}\ImportBook;
            it('imports a book', fn () => expect(new ImportBook()->execute(1))->toBe(2));
            PHP);
        $this->write("tests/Feature/{$namespace}OtherTest.php", <<<'PHP'
            <?php
            it('adds', fn () => expect(1 + 1)->toBe(2));
            PHP);
        $this->autoload("App\\{$namespace}\\", "app/{$namespace}/");
        $changed = $files['CountStep'];

        $this->change(["app/{$namespace}/CountStep.php" => [str_replace('$step + 1', '$step', $changed), $changed]]);

        $this->assertSame(['exit' => 0, 'tests' => ["tests/Feature/{$namespace}ImportTest.php", "tests/Feature/{$namespace}PreviewTest.php"], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_change_to_a_package_method_that_an_app_parent_has_selects_the_tests_of_the_code_that_builds_the_child(): void
    {
        $label = <<<'PHP'
            <?php
            namespace App\RunLabels;

            use Illuminate\Contracts\Support\Htmlable;

            abstract class Label implements Htmlable
            {
                public function toHtml(): string
                {
                    return '<b>label</b>';
                }
            }
            PHP;
        $this->write('app/RunLabels/BookLabel.php', "<?php\nnamespace App\\RunLabels;\n\nfinal class BookLabel extends Label\n{\n}\n");

        foreach (['PrintLabel' => 'e(new BookLabel())', 'PreviewLabel' => 'new BookLabel()->toHtml()'] as $action => $expression) {
            $this->write("app/RunLabels/{$action}.php", "<?php\nnamespace App\\RunLabels;\n\nfinal class {$action}\n{\n    public function execute(): string\n    {\n        return {$expression};\n    }\n}\n");
            $this->write("tests/Feature/{$action}Test.php", "<?php\nuse App\\RunLabels\\{$action};\nit('runs', fn () => expect(new {$action}()->execute())->toContain('label'));\n");
        }

        $this->autoload('App\\RunLabels\\', 'app/RunLabels/');
        $this->change(['app/RunLabels/Label.php' => [str_replace('<b>label</b>', '<i>label</i>', $label), $label]]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/PreviewLabelTest.php', 'tests/Feature/PrintLabelTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_child_that_app_code_builds_does_not_hide_a_child_that_a_package_builds(): void
    {
        $base = <<<'PHP'
            <?php
            namespace App\RunResources;

            use Illuminate\Http\Resources\Json\JsonResource;

            abstract class BaseResource extends JsonResource
            {
                public function with($request): array
                {
                    return ['version' => 1];
                }
            }
            PHP;

        foreach (['Post' => 'new PostResource(null)', 'Comment' => 'CommentResource::collection([])'] as $name => $expression) {
            $this->write("app/RunResources/{$name}Resource.php", "<?php\nnamespace App\\RunResources;\n\nfinal class {$name}Resource extends BaseResource\n{\n}\n");
            $this->write("app/RunResources/Show{$name}.php", "<?php\nnamespace App\\RunResources;\n\nfinal class Show{$name}\n{\n    public function execute(): mixed\n    {\n        return {$expression};\n    }\n}\n");
            $this->write("tests/Feature/Show{$name}Test.php", "<?php\nuse App\\RunResources\\Show{$name};\nit('runs', fn () => expect(new Show{$name}()->execute())->not->toBeNull());\n");
        }

        $this->autoload('App\\RunResources\\', 'app/RunResources/');
        $this->change(['app/RunResources/BaseResource.php' => [str_replace('1]', '2]', $base), $base]]);

        $this->assertSame(2, $this->select()['exit']);
    }

    #[Test]
    public function a_caller_that_cannot_be_loaded_does_not_stop_the_selection(): void
    {
        $step = "<?php\nnamespace App\\RunBroken;\n\nfinal class CountStep\n{\n    public function handle(int \$step): int\n    {\n        return \$step + 1;\n    }\n}\n";
        $this->write('app/RunBroken/Report.php', "<?php\nnamespace App\\RunBroken;\n\nfinal class Report extends \\Missing\\Base\n{\n    public function total(): int\n    {\n        return new CountStep()->handle(1);\n    }\n}\n");
        $this->write('tests/Feature/ReportTest.php', "<?php\nuse App\\RunBroken\\Report;\nit('counts', fn () => expect(new Report()->total())->toBe(2));\n");
        $this->autoload('App\\RunBroken\\', 'app/RunBroken/');
        $this->change(['app/RunBroken/CountStep.php' => [str_replace('+ 1', '+ 2', $step), $step]]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/ReportTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_call_of_an_inherited_static_method_does_not_hide_an_object_that_a_package_builds(): void
    {
        $thing = <<<'PHP'
            <?php
            namespace App\RunThings;

            use Illuminate\Http\Resources\Json\JsonResource;

            final class Thing extends JsonResource
            {
                use Makes;

                public function toArray($request): array
                {
                    return ['version' => 1];
                }
            }
            PHP;
        $this->write('app/RunThings/Makes.php', "<?php\nnamespace App\\RunThings;\n\ntrait Makes\n{\n    public static function blank(): static\n    {\n        return new static(null);\n    }\n}\n");

        foreach (['Blank' => 'Thing::blank()', 'List' => 'Thing::collection([])'] as $name => $expression) {
            $this->write("app/RunThings/Show{$name}.php", "<?php\nnamespace App\\RunThings;\n\nfinal class Show{$name}\n{\n    public function execute(): mixed\n    {\n        return {$expression};\n    }\n}\n");
            $this->write("tests/Feature/Show{$name}Test.php", "<?php\nuse App\\RunThings\\Show{$name};\nit('runs', fn () => expect(new Show{$name}()->execute())->not->toBeNull());\n");
        }

        $this->autoload('App\\RunThings\\', 'app/RunThings/');
        $this->change(['app/RunThings/Thing.php' => [str_replace('1]', '2]', $thing), $thing]]);

        $this->assertSame(2, $this->select()['exit']);
    }

    #[Test]
    public function a_class_that_code_only_names_is_not_determinable_because_a_property_can_name_it_unseen(): void
    {
        $step = "<?php\nnamespace App\\RunNames;\n\nfinal class CountStep\n{\n    public function handle(int \$step): int\n    {\n        return \$step + 1;\n    }\n}\n";

        foreach (['Method' => ['', '[CountStep::class]'], 'Property' => ['private array $steps = [CountStep::class];', '$this->steps']] as $name => [$property, $steps]) {
            $this->write("app/RunNames/By{$name}.php", "<?php\nnamespace App\\RunNames;\n\nuse Illuminate\\Support\\Facades\\Pipeline;\n\nfinal class By{$name}\n{\n    {$property}\n\n    public function execute(): mixed\n    {\n        return Pipeline::send(1)->through({$steps})->thenReturn();\n    }\n}\n");
            $this->write("tests/Feature/By{$name}Test.php", "<?php\nuse App\\RunNames\\By{$name};\nit('runs', fn () => expect(new By{$name}()->execute())->toBe(2));\n");
        }

        $this->autoload('App\\RunNames\\', 'app/RunNames/');
        $this->change(['app/RunNames/CountStep.php' => [str_replace('+ 1', '+ 2', $step), $step]]);

        $this->assertSame(2, $this->select()['exit']);
    }

    #[Test]
    public function a_changed_class_that_only_names_another_one_is_not_determinable(): void
    {
        $registry = "<?php\nnamespace App\\RunRegistry;\n\nfinal class Registry\n{\n    public function steps(): array\n    {\n        return [CountStep::class, 1 + 1];\n    }\n}\n";
        $this->write('app/RunRegistry/CountStep.php', "<?php\nnamespace App\\RunRegistry;\n\nfinal class CountStep\n{\n    public function handle(int \$step): int\n    {\n        return \$step + 1;\n    }\n}\n");

        foreach (['Listed' => "app('registry')->steps()", 'Direct' => 'new CountStep()->handle(1)'] as $name => $expression) {
            $this->write("app/RunRegistry/{$name}.php", "<?php\nnamespace App\\RunRegistry;\n\nfinal class {$name}\n{\n    public function execute(): mixed\n    {\n        return {$expression};\n    }\n}\n");
            $this->write("tests/Feature/{$name}Test.php", "<?php\nuse App\\RunRegistry\\{$name};\nit('runs', fn () => expect(new {$name}()->execute())->not->toBeNull());\n");
        }

        $this->autoload('App\\RunRegistry\\', 'app/RunRegistry/');
        $this->change(['app/RunRegistry/Registry.php' => [str_replace('1 + 1', '1 + 2', $registry), $registry]]);

        $this->assertSame(2, $this->select()['exit']);
    }

    /** @return Iterator<string, array{0: string, 1: list<string>}> the code that names the class, and the tests it adds */
    public static function namedInLists(): Iterator
    {
        yield 'a list for a package' => ['Pipeline::send(1)->through([CountStep::class])->thenReturn()', ['tests/Feature/NameStepTest.php']];
        yield 'a callable names its method' => ["is_callable([CountStep::class, 'label'])", []];
        yield 'a list with a string after the class' => ["Pipeline::send(1)->through([CountStep::class, 'trim', CountStep::class])->thenReturn()", ['tests/Feature/NameStepTest.php']];
        yield 'two classes, one of them in a string' => ["Pipeline::send(1)->through([CountStep::class, 'NextStep'])->thenReturn()", ['tests/Feature/NameStepTest.php']];
        yield 'a class that is only a key' => ['[CountStep::class => 1]', []];
    }

    /** @param  list<string>  $added */
    #[DataProvider('namedInLists')]
    #[Test]
    public function a_list_of_classes_counts_when_a_package_can_run_them(string $code, array $added): void
    {
        $step = "<?php\nnamespace App\\RunLists;\n\nfinal class CountStep\n{\n    public function handle(int \$step): int\n    {\n        return \$step + 1;\n    }\n\n    public static function label(): string\n    {\n        return 'count';\n    }\n}\n";

        foreach (['Name' => $code, 'Run' => 'new CountStep()->handle(1)'] as $name => $expression) {
            $this->write("app/RunLists/{$name}Step.php", "<?php\nnamespace App\\RunLists;\n\nuse Illuminate\\Support\\Facades\\Pipeline;\n\nfinal class {$name}Step\n{\n    public function execute(): mixed\n    {\n        return {$expression};\n    }\n}\n");
            $this->write("tests/Feature/{$name}StepTest.php", "<?php\nuse App\\RunLists\\{$name}Step;\nit('runs', fn () => expect(new {$name}Step()->execute())->not->toBeNull());\n");
        }

        $this->autoload('App\\RunLists\\', 'app/RunLists/');
        $this->change(['app/RunLists/CountStep.php' => [str_replace('+ 1', '+ 2', $step), $step]]);

        $this->assertSame(['exit' => 0, 'tests' => [...$added, 'tests/Feature/RunStepTest.php'], 'reasons' => []], $this->select());
    }
}
