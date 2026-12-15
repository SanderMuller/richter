<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A package trait observes the model it is used on, and calls back a method that the app overrides
 * (`describeStamp()`). No app code calls that method. A test that creates the model runs it, also
 * when the model is created by the factory of another model, and then names neither the model nor the
 * method.
 */
final class PackageCallbackSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    private const string STAMPED = <<<'PHP'
        <?php
        namespace App\Wharves;

        use Wharfage\Stamped;

        trait WithStamps
        {
            use Stamped;

            public function describeStamp(): string
            {
                return '@describeStamp@';
            }

            public function stampColour(): string
            {
                return '@stampColour@';
            }
        }
        PHP;

    protected function setUp(): void
    {
        parent::setUp();

        $this->write('packages/wharfage/Stamped.php', <<<'PHP'
            <?php
            namespace Wharfage;

            trait Stamped
            {
                public static function bootStamped(): void
                {
                    static::created(fn (self $model) => $model->describeStamp());
                }

                public function describeStamp(): string
                {
                    return '';
                }
            }
            PHP);
        $this->write('packages/wharfage/Coloured.php', <<<'PHP'
            <?php
            namespace Wharfage;

            trait Coloured
            {
                public function hullColour(): string
                {
                    return '';
                }
            }
            PHP);
        $this->write('app/Wharves/Barge.php', $this->barge('old'));
        // A changed method that nothing calls counts for its whole file, so these two have a caller.
        $this->write('app/Wharves/Harbour.php', "<?php\nnamespace App\\Wharves;\n\nfinal class Harbour\n{\n    public function paint(): string\n    {\n        return new Barge()->hullColour() . new Barge()->stampColour();\n    }\n}\n");
        $this->writeModel('Crate', "['barge_id' => Barge::factory()]");
        $this->writeModel('Label', "['crate_id' => Crate::factory()]");
        $this->writeModel('Crane', '[]');
        $this->writeFactory('Barge', '[]');

        $this->writeTest('BargeTest', 'Barge', 'Barge::factory()->create()');
        $this->writeTest('CrateTest', 'Crate', 'Crate::factory()->create()');
        $this->writeTest('LabelTest', 'Label', 'Label::factory()->create()');
        $this->writeTest('CraneTest', 'Crane', 'Crane::factory()->create()');

        $this->autoload('App\\Wharves\\', 'app/Wharves/');
        $this->autoload('Wharfage\\', 'packages/wharfage/');
        $this->autoload('Database\\Factories\\Wharves\\', 'database/factories/Wharves/');
    }

    #[Test]
    public function a_change_to_a_method_a_booted_package_trait_calls_selects_the_tests_that_create_the_model(): void
    {
        $this->changeStamps('describeStamp');

        $selection = $this->select();

        $this->assertSame(0, $selection['exit']);
        $this->assertSame(['tests/Feature/BargeTest.php', 'tests/Feature/CrateTest.php', 'tests/Feature/LabelTest.php'], $selection['tests']);
    }

    #[Test]
    public function a_test_that_only_runs_an_action_that_saves_the_model_is_selected(): void
    {
        $this->write('app/Wharves/LaunchBarge.php', <<<'PHP'
            <?php
            namespace App\Wharves;

            final class LaunchBarge
            {
                public function execute(): void
                {
                    $barge = Barge::make(['name' => 'a']);
                    $barge->saveOrFail();
                }

                public function draft(): Barge
                {
                    return Barge::make(['name' => 'a']);
                }
            }
            PHP);
        $this->writeTest('LaunchBargeTest', 'LaunchBarge', 'new LaunchBarge()->execute()');
        $this->writeTest('DraftBargeTest', 'LaunchBarge', 'new LaunchBarge()->draft()');
        $this->changeStamps('describeStamp');

        $this->assertSame(['tests/Feature/BargeTest.php', 'tests/Feature/CrateTest.php', 'tests/Feature/LabelTest.php', 'tests/Feature/LaunchBargeTest.php'], $this->select()['tests']);
    }

    #[Test]
    public function a_method_of_the_same_trait_that_the_package_does_not_declare_is_no_callback(): void
    {
        $this->changeStamps('stampColour');

        $this->assertNotContains('tests/Feature/CrateTest.php', $this->select()['tests']);
    }

    #[Test]
    public function a_package_trait_that_does_not_boot_with_the_model_calls_nothing_back(): void
    {
        $this->write('app/Wharves/WithStamps.php', $this->stamps());
        $this->change(['app/Wharves/Barge.php' => [$this->barge('old'), $this->barge('new')]]);

        $this->assertNotContains('tests/Feature/CrateTest.php', $this->select()['tests']);
    }

    private function changeStamps(string $method): void
    {
        $this->change(['app/Wharves/WithStamps.php' => [$this->stamps(), $this->stamps($method)]]);
    }

    private function stamps(string $changed = ''): string
    {
        return preg_replace('/@\w+@/', 'old', str_replace("@{$changed}@", 'new', self::STAMPED)) . "\n";
    }

    private function barge(string $colour): string
    {
        return "<?php\nnamespace App\\Wharves;\n\nuse Illuminate\\Database\\Eloquent\\Factories\\HasFactory;\nuse Illuminate\\Database\\Eloquent\\Model;\nuse Wharfage\\Coloured;\n\nfinal class Barge extends Model\n{\n    use Coloured;\n    use HasFactory;\n    use WithStamps;\n\n    public function hullColour(): string\n    {\n        return '{$colour}';\n    }\n}\n";
    }

    private function writeModel(string $name, string $definition): void
    {
        $this->write("app/Wharves/{$name}.php", "<?php\nnamespace App\\Wharves;\n\nuse Illuminate\\Database\\Eloquent\\Factories\\HasFactory;\nuse Illuminate\\Database\\Eloquent\\Model;\n\nfinal class {$name} extends Model\n{\n    use HasFactory;\n}\n");
        $this->writeFactory($name, $definition);
    }

    private function writeFactory(string $name, string $definition): void
    {
        $this->write("database/factories/Wharves/{$name}Factory.php", "<?php\nnamespace Database\\Factories\\Wharves;\n\nuse App\\Wharves\\Barge;\nuse App\\Wharves\\Crate;\nuse App\\Wharves\\{$name} as Built;\nuse Illuminate\\Database\\Eloquent\\Factories\\Factory;\n\nfinal class {$name}Factory extends Factory\n{\n    protected \$model = Built::class;\n\n    public function definition(): array\n    {\n        return {$definition};\n    }\n}\n");
    }

    private function writeTest(string $name, string $class, string $use): void
    {
        $this->write("tests/Feature/{$name}.php", "<?php\nuse App\\Wharves\\{$class};\nit('works', fn () => expect({$use})->not->toBeNull());\n");
    }
}
