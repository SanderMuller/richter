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

    /** @return Iterator<string, array{0: string, 1: array<string, string>, 2: string, 3?: string}> namespace, classes, the object given to the package, the method it calls */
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
    }

    /** @param  array<string, string>  $files */
    #[DataProvider('shapes')]
    #[Test]
    public function a_change_to_the_method_a_package_calls_selects_the_tests_of_the_code_that_builds_the_object(string $namespace, array $files, string $object, string $method = 'handle'): void
    {
        foreach ($files as $name => $source) {
            $this->write("app/{$namespace}/{$name}.php", $source);
        }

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
        // One caller in the app calls the method itself, so the method is not without a caller.
        $this->write("app/{$namespace}/PreviewBook.php", <<<PHP
            <?php
            namespace App\\{$namespace};

            final class PreviewBook
            {
                public function execute(int \$book): mixed
                {
                    return ({$object})->{$method}(\$book, static fn (int \$step): int => \$step);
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
}
