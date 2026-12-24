<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A property or the class declaration of a Livewire component changes. No member node stands for
 * either, but only code that runs as the component reads them, so the class seed selects the tests
 * of the component and the selection stays determinable.
 */
final class LivewireComponentSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    protected function setUp(): void
    {
        parent::setUp();

        $this->write('stubs/Livewire/Component.php', "<?php\nnamespace Livewire;\n\nabstract class Component\n{\n}\n");
        $this->write('app/Livewire/Notes/Concerns/Paginates.php', "<?php\nnamespace App\\Livewire\\Notes\\Concerns;\n\ntrait Paginates\n{\n    public int \$page = 1;\n}\n");
        $this->write('tests/Feature/OtherTest.php', "<?php\nuse App\\Models\\Post;\nit('counts posts', fn () => expect(Post::query()->count())->toBe(0));\n");
        $this->autoload('Livewire\\', 'stubs/Livewire/');
        $this->autoload('App\\Livewire\\Notes\\', 'app/Livewire/Notes/');
    }

    /** A component class, with `$line` as its fourth body line. */
    private function componentSource(string $class, string $declaration, string $line): string
    {
        return "<?php\nnamespace App\\Livewire\\Notes;\n\nuse Livewire\\Component;\n\n{$declaration} {$class} extends Component\n{\n    public int \$limit = 10;\n{$line}\n\n    public function render(): mixed\n    {\n        return view('livewire.notes');\n    }\n}\n";
    }

    private function componentTest(string $class): void
    {
        $this->write("tests/Feature/{$class}Test.php", "<?php\nuse App\\Livewire\\Notes\\{$class};\nuse Livewire\\Livewire;\nit('renders', fn () => Livewire::test({$class}::class)->assertOk());\n");
    }

    /** @return Iterator<string, array{string, string, string}> */
    public static function classLevelChanges(): Iterator
    {
        yield 'a property default' => ['NoteList', '    public int $size = 10;', '    public int $size = 20;'];
        yield 'a trait the class now uses' => ['NoteGrid', '    // pages', '    use Concerns\Paginates;'];
    }

    #[Test]
    #[DataProvider('classLevelChanges')]
    public function a_change_with_no_member_node_selects_the_tests_of_the_component(string $class, string $before, string $after): void
    {
        $this->componentTest($class);
        $this->change(["app/Livewire/Notes/{$class}.php" => [
            $this->componentSource($class, 'final class', $before),
            $this->componentSource($class, 'final class', $after),
        ]]);

        $this->assertSame(['exit' => 0, 'tests' => ["tests/Feature/{$class}Test.php"], 'reasons' => []], $this->select());
    }

    #[Test]
    public function an_abstract_component_stays_low_confidence(): void
    {
        $this->change(['app/Livewire/Notes/NotePanel.php' => [
            $this->componentSource('NotePanel', 'abstract class', '    public int $size = 10;'),
            $this->componentSource('NotePanel', 'abstract class', '    public int $size = 20;'),
        ]]);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('app/Livewire/Notes/NotePanel.php (property size)', implode("\n", $result['reasons']));
    }

    #[Test]
    public function a_component_another_app_class_extends_stays_low_confidence(): void
    {
        $this->write('app/Livewire/Notes/PinnedNoteBoard.php', "<?php\nnamespace App\\Livewire\\Notes;\n\nfinal class PinnedNoteBoard extends NoteBoard\n{\n}\n");
        $this->change(['app/Livewire/Notes/NoteBoard.php' => [
            $this->componentSource('NoteBoard', 'class', '    public int $size = 10;'),
            $this->componentSource('NoteBoard', 'class', '    public int $size = 20;'),
        ]]);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('app/Livewire/Notes/NoteBoard.php (property size)', implode("\n", $result['reasons']));
    }
}
