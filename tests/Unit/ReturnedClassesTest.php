<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Iterator;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\RelationIndex;
use SanderMuller\Richter\Support\Types\ReturnedClasses;
use SanderMuller\Richter\Tests\TestCase;
use SanderMuller\Richter\Tracers\ClassHierarchyTracer;
use SanderMuller\Richter\Tracers\TypedCallTracer;

/**
 * The method under test is `App\Actions\MakeExport::make()`, declared to return the base `Export`,
 * which three classes extend. A narrower answer has to come from its body. `QueuedExport` and
 * `ThrottledExport` are the fixture project's, because a fluent queue call is checked on the loaded
 * class.
 */
final class ReturnedClassesTest extends TestCase
{
    private const string APP = <<<'PHP'
        <?php
        namespace App\Exports;

        abstract class Export {}
        final class CsvExport extends Export
        {
            public static function forRows(): self { return new self(); }
        }
        class PdfExport extends Export
        {
            public static function blank(): static { return new static(); }
        }
        final class LargePdfExport extends PdfExport {}

        namespace App\Jobs;

        final class QueuedExport {}
        final class ThrottledExport {}

        namespace App\Support;

        use App\Exports\CsvExport;
        use App\Exports\Export;
        use App\Exports\LargePdfExport;
        use App\Exports\PdfExport;

        enum Format
        {
            case Csv;
            case Pdf;

            public function export(): ?Export
            {
                return match ($this) {
                    self::Csv => new CsvExport(),
                    self::Pdf => throw new \RuntimeException(),
                };
            }

            public function declaredOnly(): PdfExport { return $this->anything(); }
        }

        interface Exporter
        {
            public function export(): Export;
        }

        final class CsvExporter implements Exporter
        {
            public function export(): Export { return new CsvExport(); }
        }

        final class LargeExporter implements Exporter
        {
            public function export(): Export { return new LargePdfExport(); }
        }

        trait MakesCsv
        {
            private function fromTrait(): Export { return new CsvExport(); }
            private function replaced(): Export { return new CsvExport(); }
            private function callsReplaced(): Export { return $this->kind(); }
            private function kind(): CsvExport { return new CsvExport(); }
            private function shared(): CsvExport { return new CsvExport(); }
        }

        trait MakesNestedPdf
        {
            private function shared(): LargePdfExport { return new LargePdfExport(); }
            private function nested(): Export { return new LargePdfExport(); }
        }

        trait MakesPdf
        {
            use MakesNestedPdf;
        }

        abstract class Maker
        {
            public static function next(): Export { return new LargePdfExport(); }
            protected function nested(): Export { return new CsvExport(); }
        }

        final class CsvMaker extends Maker
        {
            public static function next(): Export { return new CsvExport(); }
        }

        final class Exports
        {
            public static function make(string $class): Export { return new $class(); }
        }

        final class Settings
        {
            public Format $format;
            public ?CsvExport $export = null;
        }

        final class OtherSettings
        {
            public $format;
        }

        trait MakesLarge
        {
            public function export(): Export { return new LargePdfExport(); }
        }

        class BaseExporter
        {
            public function export(): Export { return new CsvExport(); }
        }

        final class TraitOverParent extends BaseExporter
        {
            use MakesLarge;
        }

        interface SealedExporter
        {
            public function export(): Export;
        }

        final class VendorBacked implements SealedExporter
        {
            use \Vendor\ExportsThings;
        }
        PHP;

    /** @return Iterator<string, array{string, list<string>}> */
    public static function followedBodies(): Iterator
    {
        yield 'new' => ['return new CsvExport();', ['CsvExport']];
        yield 'new static, which can build a subclass' => ['return PdfExport::blank();', ['PdfExport', 'LargePdfExport']];
        yield 'a trait method that replaces the one of the parent' => ['return (new \App\Support\TraitOverParent())->export();', ['LargePdfExport']];
        yield 'an interface whose method has a body out of sight' => ['if ($this->large) { return $this->backed->export(); } return new CsvExport();', ['CsvExport', 'PdfExport', 'LargePdfExport']];
        yield 'new of a class that has a subclass' => ['return new PdfExport();', ['PdfExport']];
        yield 'two returns' => ['if ($this->large) { return new LargePdfExport(); } return new CsvExport();', ['LargePdfExport', 'CsvExport']];
        yield 'a null and a throw add nothing' => ['if ($this->large) { return null; } return $this->format ? new CsvExport() : throw new \RuntimeException();', ['CsvExport']];
        yield 'match arms' => ['return match (true) { $this->large => new LargePdfExport(), default => new CsvExport() };', ['LargePdfExport', 'CsvExport']];
        yield 'coalesce' => ['return $this->settings->export ?? new LargePdfExport();', ['CsvExport', 'LargePdfExport']];
        yield "a return in a closure is the closure's" => ['$this->each(function () { return new LargePdfExport(); }); return new CsvExport();', ['CsvExport']];
        yield 'a local' => ['$export = new CsvExport(); $export->rows = []; return $export;', ['CsvExport']];
        yield 'a local with two values' => ['$export = null; if ($this->large) { $export = new LargePdfExport(); } else { $export = new CsvExport(); } return $export;', ['LargePdfExport', 'CsvExport']];
        yield 'a parameter gives every class under its type' => ['return $given;', ['PdfExport', 'LargePdfExport']];
        yield 'an own method' => ['return $this->csv();', ['CsvExport']];
        yield 'a trait method' => ['return $this->fromTrait();', ['CsvExport']];
        yield 'a static method of an abstract class, which its subclass replaces' => ['return Maker::next();', ['CsvExport', 'LargePdfExport']];
        yield 'a method of a trait in a trait, which the parent has too' => ['return $this->nested();', ['LargePdfExport']];
        yield 'a trait method that the class replaces with an untyped one' => ['return $this->replaced();', ['CsvExport', 'PdfExport', 'LargePdfExport']];
        yield 'a trait that calls a method the class replaces' => ['return $this->callsReplaced();', ['CsvExport', 'PdfExport', 'LargePdfExport']];
        yield 'a method that two traits have' => ['return $this->shared();', ['LargePdfExport']];
        yield 'a named constructor' => ['return CsvExport::forRows();', ['CsvExport']];
        yield 'an enum case' => ['return Format::Csv->export();', ['CsvExport']];
        yield 'a typed property of a typed property' => ['return $this->settings->format->export();', ['CsvExport']];
        yield 'a local that holds the receiver' => ['$settings = $this->settings; return $settings->format->export();', ['CsvExport']];
        yield 'an interface gives what each implementation returns' => ['return $this->exporter->export();', ['CsvExport', 'LargePdfExport']];
        yield 'a method of the app with the name of a container method' => ['return Exports::make(CsvExport::class);', ['CsvExport', 'PdfExport', 'LargePdfExport']];
        yield 'an object from the container' => ['return app(CsvExporter::class)->export();', ['CsvExport']];
        yield 'a called method that cannot be followed gives its own declared type' => ['return $this->settings->format->declaredOnly();', ['PdfExport', 'LargePdfExport']];
        yield 'a method that calls itself' => ['if ($this->large) { return $this->make($given); } return new CsvExport();', ['CsvExport']];
        yield 'a local that is written from itself' => ['$export = new CsvExport(); $export = $export ?? new LargePdfExport(); return $export;', ['CsvExport', 'LargePdfExport']];
    }

    /** @param  list<string>  $expected */
    #[Test]
    #[DataProvider('followedBodies')]
    public function the_classes_come_from_the_return_statements(string $body, array $expected): void
    {
        $this->assertEqualsCanonicalizing(
            array_map(static fn (string $class): string => "App\\Exports\\{$class}", $expected),
            $this->returnedBy($body),
        );
    }

    /** @return Iterator<string, array{string}> */
    public static function openBodies(): Iterator
    {
        yield 'a value of no known type' => ['return $this->untyped;'];
        yield 'one return of no known type' => ['if ($this->large) { return $this->untyped; } return new CsvExport();'];
        yield 'one match arm of no known type' => ['return match (true) { $this->large => $this->untyped, default => new CsvExport() };'];
        yield 'a union with a type outside the app' => ['return $this->either;'];
        yield 'a documented union with a type outside the app' => ['return $this->documented;'];
        yield 'a local that extract() can write' => ['$export = new CsvExport(); extract($this->untyped); return $export;'];
        yield 'a local that an included file can write' => ['$export = new CsvExport(); require $this->untyped; return $export;'];
        yield 'a local that a dynamic variable can write' => ['$export = new CsvExport(); $name = "export"; $$name = $this->untyped; return $export;'];
        yield 'an item of a list of a union with a type outside the app' => ['return $this->documentedList[0];'];
        yield 'a trait method under another name' => ['return $this->renamed();'];
        yield 'a dynamic class' => ['return new $this->untyped();'];
        yield 'an anonymous class' => ['return new class extends PdfExport {};'];
        yield 'a function call' => ['return tap(new CsvExport(), fn () => null);'];
        yield 'a vendor receiver' => ['return $this->vendor->export();'];
        yield 'a receiver with one unknown value' => ['$exporter = new CsvExporter(); if ($this->large) { $exporter = $this->untyped; } return $exporter->export();'];
        yield 'a receiver with one unknown arm' => ['return ($this->large ? $this->untyped : new CsvExporter())->export();'];
        yield 'a local with one unknown value' => ['$export = new CsvExport(); if ($this->large) { $export = $this->untyped; } return $export;'];
        yield 'a local that a destructuring writes' => ['$export = new CsvExport(); [$export] = $this->untyped; return $export;'];
        yield 'a local that a nested destructuring writes' => ['$export = new CsvExport(); foreach ($this->untyped as [[$export]]) {} return $export;'];
        yield 'a local that a loop key writes' => ['$export = new CsvExport(); foreach ($this->untyped as $export => $row) {} return $export;'];
        yield 'a local that has a reference' => ['$export = new CsvExport(); $other = &$export; $other = $this->untyped; return $export;'];
        yield 'a local that a closure writes' => ['$export = new CsvExport(); $this->each(function () use (&$export) { $export = $this->untyped; }); return $export;'];
        yield 'a local with a coalescing assignment' => ['$export = null; $export ??= $this->untyped; return $export;'];
        yield 'a static local' => ['static $export; $export = new CsvExport(); return $export;'];
        yield 'a variable nothing binds' => ['return $export;'];
        yield 'only null' => ['return null;'];
        yield 'one return of a function call' => ['if ($this->large) { return config("x"); } return new CsvExport();'];
        yield 'one match arm of a function call' => ['return match (true) { $this->large => config("x"), default => new CsvExport() };'];
        yield 'a local with the value of a function call' => ['$export = new CsvExport(); if ($this->large) { $export = config("x"); } return $export;'];
        yield 'a coalescing assignment after a known value' => ['$export = $this->large ? new CsvExport() : null; $export ??= $this->untyped; return $export;'];
        yield 'a local that becomes a reference' => ['$export = new CsvExport(); if ($this->large) { $export = &$this->untyped; } return $export;'];
        yield 'a property of a choice with one unknown arm' => ['return ($this->large ? $this->untyped : $this->settings)->export;'];
        yield 'a local that a loop over a function call writes' => ['$export = new CsvExport(); foreach (config("x") as $export) {} return $export;'];
        yield 'a global' => ['global $export; if ($this->large) { $export = new CsvExport(); } return $export;'];
        yield 'a receiver with one arm of a function call' => ['return ($this->large ? config("x") : new CsvExporter())->export();'];
        yield 'a receiver with the value of a function call' => ['$exporter = new CsvExporter(); if ($this->large) { $exporter = config("x"); } return $exporter->export();'];
        yield 'a receiver of two types, one of which has an untyped property' => ['return $this->eitherSettings->format->export();'];
        yield 'one return of an item of a list' => ['if ($this->large) { return $this->queued->first(); } return new CsvExport();'];
    }

    #[Test]
    #[DataProvider('openBodies')]
    public function a_body_that_does_not_say_gives_no_answer(string $body): void
    {
        $this->assertNull($this->returnedBy($body));
    }

    #[Test]
    public function a_subclass_that_overrides_the_method_adds_what_it_returns(): void
    {
        $overriding = <<<'PHP'
            <?php
            namespace App\Actions;

            final class MakeLargeExport extends MakeExport
            {
                public function make(\App\Exports\PdfExport $given): ?\App\Exports\Export { return new \App\Exports\LargePdfExport(); }
            }
            PHP;

        $this->assertEqualsCanonicalizing(
            ['App\Exports\CsvExport', 'App\Exports\LargePdfExport'],
            $this->returnedBy('return new CsvExport();', $overriding),
        );
    }

    #[Test]
    public function a_queue_setting_the_framework_gives_keeps_the_job_and_one_the_app_declares_does_not(): void
    {
        $this->assertSame(['App\Jobs\QueuedExport'], $this->returnedBy('return (new \App\Jobs\QueuedExport())->onQueue("low")->delay(5);'));
        $this->assertSame(['App\Jobs\QueuedExport'], $this->returnedBy('$job = new \App\Jobs\QueuedExport(); $job = $job->onQueue("low"); return $job;'));
        $this->assertNull($this->returnedBy('return (new \App\Jobs\ThrottledExport())->delay(5);'));
    }

    /** Each local reads the one before it twice. Without a memo this takes 2^40 steps. */
    #[Test]
    public function a_long_chain_of_locals_is_read_once(): void
    {
        $body = '$x0 = $this;';

        foreach (range(1, 40) as $i) {
            $from = '$x' . ($i - 1);
            $body .= " \$x{$i} = \$flag ? {$from}->same() : {$from}->same();";
        }

        $this->assertSame(['App\Exports\CsvExport'], $this->returnedBy("{$body} return \$x40->csv();"));
    }

    #[Test]
    public function a_method_nothing_declares_gives_no_answer(): void
    {
        $this->assertNull($this->reader('return new CsvExport();')->of('App\Actions\MakeExport', 'missing'));
        $this->assertNull($this->reader('return new CsvExport();')->of('App\Actions\Missing', 'make'));
    }

    /** @return list<string>|null */
    private function returnedBy(string $body, string ...$sources): ?array
    {
        return $this->reader($body, ...$sources)->of('App\Actions\MakeExport', 'make');
    }

    private function reader(string $body, string ...$sources): ReturnedClasses
    {
        $tracer = new TypedCallTracer();
        $hierarchy = new ClassHierarchyTracer();
        $relations = new RelationIndex();
        $action = <<<PHP
            <?php
            namespace App\\Actions;

            use App\\Exports\\CsvExport;
            use App\\Exports\\Export;
            use App\\Exports\\LargePdfExport;
            use App\\Exports\\PdfExport;
            use App\\Support\\CsvExporter;
            use App\\Support\\Exporter;
            use App\\Support\\Exports;
            use App\\Support\\Format;
            use App\\Support\\Maker;
            use App\\Support\\MakesCsv;
            use App\\Support\\MakesPdf;
            use App\\Support\\Settings;

            class MakeExport extends Maker
            {
                use MakesPdf, MakesCsv {
                    MakesPdf::shared insteadof MakesCsv;
                    MakesCsv::fromTrait as renamed;
                }

                public \$untyped;
                private PdfExport|\\Vendor\\Exporter \$either;
                /** @var PdfExport|\\Vendor\\Exporter|null */
                private \$documented;
                /** @var list<PdfExport|\\Vendor\\Exporter> */
                private array \$documentedList;
                private \\Vendor\\Exporter \$vendor;
                private Exporter \$exporter;
                private Settings \$settings;
                private Settings|\App\Support\OtherSettings \$eitherSettings;
                private \App\Support\VendorBacked \$backed;
                /** @var \Illuminate\Support\Collection<int, PdfExport> */
                private \$queued;

                public function make(PdfExport \$given): ?Export { {$body} }
                private function csv(): Export { return new CsvExport(); }
                private function replaced() { return new LargePdfExport(); }
                private function kind(): PdfExport { return new PdfExport(); }
                private function same(): static { return \$this; }
            }
            PHP;

        foreach ([self::APP, $action, ...$sources] as $source) {
            $ast = AppFiles::parseResolved($source);
            $this->assertNotNull($ast);
            $classLikes = array_values(new NodeFinder()->findInstanceOf($ast, ClassLike::class));
            $hierarchy->collect($classLikes);
            $relations->collect($classLikes);
            $tracer->collect($classLikes, array_values(new NodeFinder()->findInstanceOf($ast, Use_::class)));
        }

        return $tracer->returnedClasses($relations, $hierarchy);
    }
}
