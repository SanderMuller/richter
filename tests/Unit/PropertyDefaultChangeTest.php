<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Closure;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Changes\ChangedSymbols;
use SanderMuller\Richter\Changes\PropertyDefaultChange;
use SanderMuller\Richter\Tests\TestCase;

final class PropertyDefaultChangeTest extends TestCase
{
    private const string BASE_ENUM = "<?php\nnamespace App\\Enums;\n\nenum Shape: string\n{\n    case SQUARE = 'square';\n    case ROUND = 'round';\n}\n";

    private const string HEAD_ENUM = "<?php\nnamespace App\\Enums;\n\nenum Shape: string\n{\n    case Square = 'square';\n    case Round = 'circle';\n}\n";

    /** A plain class with `$line` as its only property. */
    private function holder(string $line): string
    {
        return "<?php\nnamespace App\\Support;\n\nuse App\\Enums\\Shape;\n\nfinal class Sticker\n{\n    public const string KIND = 'kind';\n\n{$line}\n}\n";
    }

    /** The enum on each side; no other class has a source. */
    private function sources(): Closure
    {
        return static fn (string $class, bool $base): ?string => $class === 'App\Enums\Shape' ? ($base ? self::BASE_ENUM : self::HEAD_ENUM) : null;
    }

    /** @return Iterator<string, array{string, string}> */
    public static function sameValues(): Iterator
    {
        yield 'an enum case renamed with its references' => ["    public array \$defaults = ['kind' => Shape::SQUARE->value];", "    public array \$defaults = ['kind' => Shape::Square->value];"];
        yield 'a literal key written as a constant' => ["    public array \$defaults = ['kind' => 'square'];", "    public array \$defaults = [self::KIND => 'square'];"];
        yield 'the name of a case' => ["    public string \$label = 'Square';", '    public string $label = Shape::Square->name;'];
    }

    #[Test]
    #[DataProvider('sameValues')]
    public function the_same_value_written_another_way_is_the_same_value(string $base, string $head): void
    {
        $property = str_contains($base, '$defaults') ? 'defaults' : 'label';

        $this->assertSame(PropertyDefaultChange::SAME_VALUE, PropertyDefaultChange::classify('App\Support\Sticker', $property, $this->holder($head), $this->holder($base), $this->sources()));
    }

    /** @return Iterator<string, array{string, string}> */
    public static function changedOrUnreadable(): Iterator
    {
        yield 'a new value' => ["    public array \$defaults = ['kind' => 'square'];", "    public array \$defaults = ['kind' => 'round'];"];
        yield 'a renamed case with a new backing value' => ["    public array \$defaults = ['kind' => Shape::ROUND->value];", "    public array \$defaults = ['kind' => Shape::Round->value];"];
        yield 'a renamed case used as the value itself' => ["    public array \$defaults = ['kind' => Shape::SQUARE];", "    public array \$defaults = ['kind' => Shape::Square];"];
        yield 'a new type' => ["    public array \$defaults = ['kind' => 'square'];", "    public ?array \$defaults = ['kind' => 'square'];"];
        yield 'a class with no source' => ["    public array \$defaults = ['kind' => 'square'];", "    public array \$defaults = ['kind' => \\App\\Enums\\Missing::SQUARE];"];
        yield 'a global constant' => ['    public int $size = 1;', '    public int $size = ONE;'];
    }

    #[Test]
    #[DataProvider('changedOrUnreadable')]
    public function a_new_or_unreadable_value_is_no_same_value(string $base, string $head): void
    {
        $property = str_contains($base, '$defaults') ? 'defaults' : 'size';

        $this->assertNull(PropertyDefaultChange::classify('App\Support\Sticker', $property, $this->holder($head), $this->holder($base), $this->sources()));
    }

    /** A sticker that extends `$parent`, keyed by `$key`. */
    private function sticker(string $parent, string $key): string
    {
        return "<?php\nnamespace App\\Support;\n\nfinal class Sticker extends {$parent}\n{\n    public array \$defaults = [{$key} => 'square'];\n}\n";
    }

    #[Test]
    public function a_constant_an_ancestor_declares_is_read_from_the_ancestor(): void
    {
        $sources = static fn (string $class, bool $base): ?string => match ($class) {
            'App\Support\Label' => "<?php\nnamespace App\\Support;\n\nabstract class Label implements Kinds\n{\n}\n",
            'App\Support\Kinds' => "<?php\nnamespace App\\Support;\n\ninterface Kinds\n{\n    public const string FIELD = 'kind';\n}\n",
            default => null,
        };

        $this->assertSame(PropertyDefaultChange::SAME_VALUE, PropertyDefaultChange::classify('App\Support\Sticker', 'defaults', $this->sticker('Label', 'self::FIELD'), $this->sticker('Label', "'kind'"), $sources));
    }

    #[Test]
    public function ancestors_that_extend_each_other_are_no_same_value(): void
    {
        $sources = static fn (string $class, bool $base): ?string => $class === 'App\Support\Loop' ? "<?php\nnamespace App\\Support;\n\nabstract class Loop extends Sticker\n{\n}\n" : null;

        $this->assertNull(PropertyDefaultChange::classify('App\Support\Sticker', 'defaults', $this->sticker('Loop', 'self::FIELD'), $this->sticker('Loop', "'kind'"), $sources));
    }

    /** A model with these `$attributes` and `$fillable` entries. */
    private static function model(string $attributes, string $fillable, string $parent = '\Illuminate\Database\Eloquent\Model'): string
    {
        return "<?php\nnamespace App\\Models;\n\nfinal class Sticker extends {$parent}\n{\n    protected \$attributes = [{$attributes}];\n\n    protected \$fillable = [{$fillable}];\n}\n";
    }

    #[Test]
    public function a_model_default_for_a_field_this_diff_adds_is_a_new_field_default(): void
    {
        $base = self::model("'kind' => 'square'", "'kind'");
        $head = self::model("'kind' => 'square', 'size' => 0.0", "'kind', 'size'");

        $this->assertSame(PropertyDefaultChange::NEW_FIELD_DEFAULTS, PropertyDefaultChange::classify('App\Models\Sticker', 'attributes', $head, $base, $this->sources()));
    }

    /** @return Iterator<string, array{string, string}> */
    public static function defaultsExistingCodeReads(): Iterator
    {
        yield 'a default for a field the model had' => [self::model("'kind' => 'square'", "'kind', 'size'"), self::model("'kind' => 'square', 'size' => 0.0", "'kind', 'size'")];
        yield 'a changed default beside a new field' => [self::model("'kind' => 'square'", "'kind'"), self::model("'kind' => 'round', 'size' => 0.0", "'kind', 'size'")];
        yield 'a class that is no model' => [self::model("'kind' => 'square'", "'kind'", '\ArrayObject'), self::model("'kind' => 'square', 'size' => 0.0", "'kind', 'size'", '\ArrayObject')];
    }

    #[Test]
    #[DataProvider('defaultsExistingCodeReads')]
    public function a_default_that_existing_code_can_read_is_no_new_field_default(string $base, string $head): void
    {
        $this->assertNull(PropertyDefaultChange::classify('App\Models\Sticker', 'attributes', $head, $base, $this->sources()));
    }

    #[Test]
    public function a_property_that_keeps_its_value_is_no_changed_member(): void
    {
        $base = $this->holder("    public array \$defaults = ['kind' => Shape::SQUARE->value];");
        $head = $this->holder("    public array \$defaults = ['kind' => Shape::Square->value];");
        $hunk = ['added' => [['line' => 10, 'text' => "    public array \$defaults = ['kind' => Shape::Square->value];"]], 'removed' => [['line' => 10, 'text' => "    public array \$defaults = ['kind' => Shape::SQUARE->value];"]]];

        $file = ChangedSymbols::classifyFile('app/Support/Sticker.php', $head, $base, $hunk, classSource: $this->sources());

        $this->assertFalse($file->needsCoarseSeed());
        $this->assertSame([], $file->members);
    }
}
