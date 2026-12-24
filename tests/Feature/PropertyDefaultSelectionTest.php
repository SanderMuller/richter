<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * An enum case is renamed, and a model default follows it. The default holds the same value, so the
 * model change selects nothing of its own and leaves the selection determinable.
 */
final class PropertyDefaultSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    protected function setUp(): void
    {
        parent::setUp();

        $this->write('app/Http/Controllers/CanvasController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\Canvas;\n\nfinal class CanvasController\n{\n    public function show(): string\n    {\n        return new Canvas()->label();\n    }\n}\n");
        $this->write('tests/Feature/CanvasTest.php', "<?php\nuse App\\Models\\Canvas;\nit('labels', fn () => expect(new Canvas()->label())->toBe('red'));\n");
    }

    private function paint(string $case): string
    {
        return "<?php\nnamespace App\\Enums;\n\nenum Paint: string\n{\n    {$case}\n}\n";
    }

    private function canvas(string $default): string
    {
        return "<?php\nnamespace App\\Models;\n\nuse App\\Enums\\Paint;\nuse Illuminate\\Database\\Eloquent\\Model;\n\nfinal class Canvas extends Model\n{\n    protected \$attributes = [\n        'color' => {$default},\n    ];\n\n    public function label(): string\n    {\n        return (string) \$this->getAttribute('color');\n    }\n}\n";
    }

    #[Test]
    public function a_default_that_follows_a_renamed_case_keeps_the_selection_determinable(): void
    {
        $this->change([
            'app/Enums/Paint.php' => [$this->paint("case RED = 'red';"), $this->paint("case Red = 'red';")],
            'app/Models/Canvas.php' => [$this->canvas('Paint::RED->value'), $this->canvas('Paint::Red->value')],
        ]);

        $result = $this->select();

        $this->assertSame(0, $result['exit']);
        $this->assertSame([], $result['reasons']);
    }

    #[Test]
    public function a_default_that_takes_a_new_value_stays_low_confidence(): void
    {
        $this->change([
            'app/Enums/Paint.php' => [$this->paint("case RED = 'red';"), $this->paint("case Red = 'crimson';")],
            'app/Models/Canvas.php' => [$this->canvas('Paint::RED->value'), $this->canvas('Paint::Red->value')],
        ]);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('app/Models/Canvas.php (property attributes)', implode("\n", $result['reasons']));
    }
}
