<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SanderMuller\Richter\Analysis\ClassReferences;

final class ClassReferencesTest extends TestCase
{
    #[Test]
    public function it_reads_the_class_names_in_new_instanceof_and_static_access(): void
    {
        $source = <<<'PHP'
            <?php
            namespace Tests\Feature;
            $a = new Built();
            $b = NEW Upper();
            $c = Spaced ::class;
            $d = $value instanceof \Tests\Support\Checked;
            $e = Sub\Called::make();
            $f = new namespace\Relative();
            PHP;

        $this->assertSame(['Built', 'Upper', 'Spaced', '\Tests\Support\Checked', 'Sub\Called', '\Tests\Feature\Relative'], ClassReferences::in($source, 'Tests\\Feature\\'));
    }

    #[Test]
    public function it_reads_the_class_names_in_declarations_types_and_attributes(): void
    {
        $source = <<<'PHP'
            <?php
            namespace Tests\Feature;

            use Tests\Support\Imported;
            use Tests\Support\{Grouped, Listed};

            #[Marked]
            final class ExampleTest extends Base implements Contract, Second
            {
                use Helper;

                private Typed $typed;

                public function run(Param $param, ?Nullable $nullable, Either|Other $either, Spread ...$rest): Returned
                {
                    try {
                        $built = new class extends Parented implements Implemented {};
                    } catch (Caught $e) {
                    }

                    return helper(named: $param, other: fn (Arrowed $value) => $value);
                }
            }
            PHP;

        $this->assertSame(['Marked', 'Base', 'Contract', 'Second', 'Typed', 'Param', 'Nullable', 'Either', 'Other', 'Spread', 'Returned', 'Parented', 'Implemented', 'Caught', 'Arrowed'], ClassReferences::in($source, 'Tests\\Feature\\'));
    }

    #[Test]
    public function a_name_in_a_comment_a_string_on_a_property_or_of_the_class_itself_is_no_class_reference(): void
    {
        $source = <<<'PHP'
            <?php
            // A new Commented() is built elsewhere, see Commented::make().
            /** @see new Documented() */
            $a = 'a new Quoted() and Quoted::class';
            $b = <<<TXT
            new Embedded()
            TXT;
            $c = $this->handler::run();
            $d = $value?->other::CONSTANT;
            $e = $class::make();
            $f = static::make() . self::NAME . parent::name() . new self() . new parent();
            $g = new class {};
            $h = array_map(fn (int $count): ?string => null, items: [true, false]);
            $i = function () use ($a) {};
            enum Status: string
            {
                case Active = 'active';
            }
            PHP;

        $this->assertSame([], ClassReferences::in($source, ''));
    }
}
