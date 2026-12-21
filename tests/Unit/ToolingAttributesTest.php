<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Changes\ChangedSymbols;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Changes\ToolingAttributes;
use SanderMuller\Richter\Support\RichterConfig;
use SanderMuller\Richter\Tests\TestCase;

final class ToolingAttributesTest extends TestCase
{
    private const string TYPE_SCRIPT = 'Spatie\\TypeScriptTransformer\\Attributes\\TypeScript';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('richter.tests.tooling_attributes', [self::TYPE_SCRIPT => ['tests/Feature/Types/*']]);
    }

    /**
     * The hunk runs from the first line that differs to the last, so it matches `git diff -U0`
     * only when the change is one contiguous block.
     */
    private function classify(string $base, string $head): ChangedFileSymbols
    {
        $baseLines = explode("\n", $base);
        $headLines = explode("\n", $head);
        $prefix = 0;

        while ($baseLines[$prefix] === $headLines[$prefix]) {
            ++$prefix;
        }

        $suffix = 0;

        while ($suffix < min(count($baseLines), count($headLines)) - $prefix && $baseLines[count($baseLines) - 1 - $suffix] === $headLines[count($headLines) - 1 - $suffix]) {
            ++$suffix;
        }

        $lines = static function (array $side) use ($prefix, $suffix): array {
            $changed = [];

            for ($index = $prefix; $index < count($side) - $suffix; ++$index) {
                $changed[] = ['line' => $index + 1, 'text' => $side[$index]];
            }

            return $changed;
        };

        return ChangedSymbols::classifyFile('app/Enums/OrderStatus.php', $head, $base, ['added' => $lines($headLines), 'removed' => $lines($baseLines)], toolingAttributes: array_keys(RichterConfig::toolingAttributes()));
    }

    private function orderStatus(string $attributes = '', string $case = "case Open = 'open';", string $imports = ''): string
    {
        return "<?php\nnamespace App\\Enums;\n{$imports}\n{$attributes}enum OrderStatus: string\n{\n    {$case}\n\n    public function label(): string\n    {\n        return 'Open';\n    }\n}\n";
    }

    #[Test]
    public function an_added_listed_attribute_changes_no_member_and_names_its_entry(): void
    {
        $result = $this->classify($this->orderStatus(), $this->orderStatus('#[TypeScript]' . "\n", imports: "\nuse " . self::TYPE_SCRIPT . ";\n"));

        $this->assertSame([], $result->members);
        $this->assertSame([self::TYPE_SCRIPT], $result->toolingAttributes);
    }

    #[Test]
    public function a_removed_listed_attribute_changes_no_member(): void
    {
        $result = $this->classify($this->orderStatus('#[\\' . self::TYPE_SCRIPT . "]\n"), $this->orderStatus());

        $this->assertSame([], $result->members);
        $this->assertSame([self::TYPE_SCRIPT], $result->toolingAttributes);
    }

    #[Test]
    public function a_namespace_entry_lists_every_attribute_in_it(): void
    {
        config()->set('richter.tests.tooling_attributes', ['Spatie\\TypeScriptTransformer\\' => ['tests/Feature/Types/*']]);

        $result = $this->classify($this->orderStatus(), $this->orderStatus('#[\\' . self::TYPE_SCRIPT . "]\n"));

        $this->assertSame([], $result->members);
        $this->assertSame(['Spatie\\TypeScriptTransformer\\'], $result->toolingAttributes);
    }

    #[Test]
    public function an_attribute_the_list_does_not_name_is_a_class_level_change(): void
    {
        $result = $this->classify($this->orderStatus(), $this->orderStatus("#[\\App\\Attributes\\Audited]\n"));

        $this->assertSame([MemberChange::KIND_CLASS], array_map(static fn (MemberChange $member): string => $member->kind, $result->members));
        $this->assertSame([], $result->toolingAttributes);
    }

    #[Test]
    public function a_group_with_an_attribute_the_list_does_not_name_is_a_class_level_change(): void
    {
        $result = $this->classify($this->orderStatus(), $this->orderStatus('#[\\' . self::TYPE_SCRIPT . ", \\App\\Attributes\\Audited]\n"));

        $this->assertSame([MemberChange::KIND_CLASS], array_map(static fn (MemberChange $member): string => $member->kind, $result->members));
        $this->assertSame([self::TYPE_SCRIPT], $result->toolingAttributes);
    }

    #[Test]
    public function a_changed_listed_attribute_in_a_mixed_group_on_a_method_names_its_entry_and_changes_the_method(): void
    {
        $method = static fn (string $name): string => "<?php\nnamespace App\\Enums;\n\nenum OrderStatus: string\n{\n    case Open = 'open';\n\n    #[\\" . self::TYPE_SCRIPT . "(name: '{$name}'), \\App\\Attributes\\Audited]\n    public function label(): string\n    {\n        return 'Open';\n    }\n}\n";

        $result = $this->classify($method('Label'), $method('Title'));

        $this->assertSame([['label', MemberChange::KIND_METHOD]], array_map(static fn (MemberChange $member): array => [$member->name, $member->kind], $result->members));
        $this->assertSame([self::TYPE_SCRIPT], $result->toolingAttributes);
    }

    #[Test]
    public function a_changed_declaration_on_the_line_of_a_listed_attribute_is_a_class_level_change(): void
    {
        $enum = static fn (string $declaration): string => "<?php\nnamespace App\\Enums;\n\n#[\\" . self::TYPE_SCRIPT . "] {$declaration}\n{\n    case Open = 'open';\n}\n";

        $result = $this->classify($enum('enum OrderStatus: string'), $enum('enum OrderStatus: string implements \\JsonSerializable'));

        $this->assertSame([MemberChange::KIND_CLASS], array_map(static fn (MemberChange $member): string => $member->kind, $result->members));
    }

    #[Test]
    public function a_listed_attribute_on_a_method_changes_no_member(): void
    {
        $method = static fn (string $import, string $attribute): string => "<?php\nnamespace App\\Enums;\n{$import}\nenum OrderStatus: string\n{\n    case Open = 'open';\n\n{$attribute}    public function label(): string\n    {\n        return 'Open';\n    }\n}\n";

        $result = $this->classify($method('', ''), $method("\nuse " . self::TYPE_SCRIPT . ";\n", "    #[TypeScript]\n"));

        $this->assertSame([], $result->members);
    }

    #[Test]
    public function a_listed_attribute_beside_a_changed_case_leaves_the_case_change(): void
    {
        $result = $this->classify($this->orderStatus(), $this->orderStatus('#[\\' . self::TYPE_SCRIPT . "]\n", "case Open = 'opened';"));

        $this->assertSame([['Open', MemberChange::KIND_ENUM_CASE]], array_map(static fn (MemberChange $member): array => [$member->name, $member->kind], $result->members));
        $this->assertSame([self::TYPE_SCRIPT], $result->toolingAttributes);
    }

    #[Test]
    public function a_changed_line_inside_a_multi_line_listed_group_names_its_entry(): void
    {
        $result = $this->classify(
            $this->orderStatus('#[\\' . self::TYPE_SCRIPT . "(\n    name: 'OrderStatus',\n)]\n"),
            $this->orderStatus('#[\\' . self::TYPE_SCRIPT . "(\n    name: 'Status',\n)]\n"),
        );

        $this->assertSame([], $result->members);
        $this->assertSame([self::TYPE_SCRIPT], $result->toolingAttributes);
    }

    #[Test]
    public function code_on_the_closing_line_of_a_multi_line_listed_group_stays_a_change(): void
    {
        $method = static fn (string $type): string => "<?php\nnamespace App\\Enums;\n\nenum OrderStatus: string\n{\n    case Open = 'open';\n\n    #[\\" . self::TYPE_SCRIPT . "(\n        name: 'Label',\n    )] public function label(): {$type}\n    {\n        return 'Open';\n    }\n}\n";

        $result = $this->classify($method('string'), $method('int'));

        $this->assertSame([['label', MemberChange::KIND_METHOD]], array_map(static fn (MemberChange $member): array => [$member->name, $member->kind], $result->members));
    }

    #[Test]
    public function an_import_that_moves_an_unlisted_attribute_is_a_class_level_change(): void
    {
        $result = $this->classify(
            $this->orderStatus("#[Audited]\n", imports: "\nuse App\\Attributes\\Audited;\n"),
            $this->orderStatus("#[Audited]\n", imports: "\nuse App\\Auditing\\Audited;\n"),
        );

        $this->assertSame([MemberChange::KIND_CLASS], array_map(static fn (MemberChange $member): string => $member->kind, $result->members));
    }

    #[Test]
    public function an_import_that_moves_a_listed_attribute_to_an_unlisted_class_is_a_class_level_change(): void
    {
        $result = $this->classify(
            $this->orderStatus("#[TypeScript]\n", imports: "\nuse " . self::TYPE_SCRIPT . ";\n"),
            $this->orderStatus("#[TypeScript]\n", imports: "\nuse App\\Attributes\\TypeScript;\n"),
        );

        $this->assertSame([MemberChange::KIND_CLASS], array_map(static fn (MemberChange $member): string => $member->kind, $result->members));
    }

    #[Test]
    public function a_new_file_with_a_listed_attribute_names_its_entry(): void
    {
        $source = $this->orderStatus('#[\\' . self::TYPE_SCRIPT . "]\n");
        $lines = explode("\n", $source);
        $added = array_map(static fn (int $index, string $text): array => ['line' => $index + 1, 'text' => $text], array_keys($lines), $lines);

        $result = ChangedSymbols::classifyFile('app/Enums/OrderStatus.php', $source, null, ['added' => $added, 'removed' => []], isNew: true, toolingAttributes: [self::TYPE_SCRIPT]);

        $this->assertSame([self::TYPE_SCRIPT], $result->toolingAttributes);
    }

    #[Test]
    public function a_glob_star_crosses_directories(): void
    {
        $changed = [new ChangedFileSymbols('app/Enums/OrderStatus.php', 'App\\Enums\\OrderStatus', [], cosmeticOnly: true, toolingAttributes: [self::TYPE_SCRIPT])];

        $unread = ToolingAttributes::addTo(['selected' => [], 'vetoed' => [], 'readers' => []], $changed, [self::TYPE_SCRIPT => ['tests/Feature/*']], ['tests/Feature/Types/TypeScriptExportTest.php']);

        $this->assertSame(['tests/Feature/Types/TypeScriptExportTest.php'], array_keys($unread['selected']));
    }

    #[Test]
    public function a_class_whose_diff_changed_only_listed_attributes_and_their_imports_leaves_the_import_axis(): void
    {
        $result = $this->classify($this->orderStatus(), $this->orderStatus("#[TypeScript]\n", imports: "\nuse " . self::TYPE_SCRIPT . ";\n"));

        $this->assertSame([], ToolingAttributes::withoutAttributeOnlyFiles([$result]));
    }

    #[Test]
    public function a_listed_attribute_beside_another_import_keeps_the_class_on_the_import_axis(): void
    {
        $result = $this->classify($this->orderStatus(), $this->orderStatus("#[TypeScript]\n", imports: "\nuse " . self::TYPE_SCRIPT . ";\nuse App\\Support\\Money;\n"));

        $this->assertSame([$result], ToolingAttributes::withoutAttributeOnlyFiles([$result]));
    }

    #[Test]
    public function a_listed_attribute_beside_a_whitespace_change_in_a_string_keeps_the_class_on_the_import_axis(): void
    {
        $label = static fn (string $text): string => "    public function label(): string\n    {\n        return '{$text}';\n    }";
        $base = "<?php\nnamespace App\\Enums;\n\nenum OrderStatus: string\n{\n    case Open = 'open';\n\n" . $label('Open order') . "\n}\n";
        $head = "<?php\nnamespace App\\Enums;\n\n#[\\" . self::TYPE_SCRIPT . "]\nenum OrderStatus: string\n{\n    case Open = 'open';\n\n" . $label('Openorder') . "\n}\n";
        $hunk = [
            'added' => [['line' => 4, 'text' => '#[\\' . self::TYPE_SCRIPT . ']'], ['line' => 11, 'text' => "        return 'Openorder';"]],
            'removed' => [['line' => 10, 'text' => "        return 'Open order';"]],
        ];

        $result = ChangedSymbols::classifyFile('app/Enums/OrderStatus.php', $head, $base, $hunk, toolingAttributes: [self::TYPE_SCRIPT]);

        $this->assertSame([$result], ToolingAttributes::withoutAttributeOnlyFiles([$result]));
    }

    #[Test]
    public function a_listed_attribute_beside_a_blank_line_changed_inside_a_nowdoc_keeps_the_class_on_the_import_axis(): void
    {
        $source = static fn (string $attribute, string $blank): string => "<?php\nnamespace App\\Enums;\n\n{$attribute}enum OrderStatus: string\n{\n    case Open = 'open';\n\n    public function label(): string\n    {\n        return <<<'TXT'\nOpen\n{$blank}\nTXT;\n    }\n}\n";
        $hunk = [
            'added' => [['line' => 4, 'text' => '#[\\' . self::TYPE_SCRIPT . ']'], ['line' => 13, 'text' => ' ']],
            'removed' => [['line' => 12, 'text' => '']],
        ];

        $result = ChangedSymbols::classifyFile('app/Enums/OrderStatus.php', $source('#[\\' . self::TYPE_SCRIPT . "]\n", ' '), $source('', ''), $hunk, toolingAttributes: [self::TYPE_SCRIPT]);

        $this->assertSame([$result], ToolingAttributes::withoutAttributeOnlyFiles([$result]));
    }

    /** @return Iterator<string, array{string}> */
    public static function blankLinesInsideComments(): Iterator
    {
        yield 'a docblock' => ["    /**\n     * The label.\n{blank}\n     */\n    public function label(): string\n    {\n        return 'Open';\n    }"];
        yield 'a block comment' => ["    /*\n     * The label.\n{blank}\n     */\n    public function label(): string\n    {\n        return 'Open';\n    }"];
    }

    #[Test]
    #[DataProvider('blankLinesInsideComments')]
    public function a_listed_attribute_beside_a_blank_line_changed_inside_a_comment_keeps_the_class_on_the_import_axis(string $body): void
    {
        $source = static fn (string $attribute, string $blank): string => "<?php\nnamespace App\\Enums;\n\n{$attribute}enum OrderStatus: string\n{\n    case Open = 'open';\n\n" . str_replace('{blank}', $blank, $body) . "\n}\n";
        $line = array_search('{blank}', explode("\n", $source('', '{blank}')), true);
        $this->assertIsInt($line);
        $hunk = [
            'added' => [['line' => 4, 'text' => '#[\\' . self::TYPE_SCRIPT . ']'], ['line' => $line + 2, 'text' => ' ']],
            'removed' => [['line' => $line + 1, 'text' => '']],
        ];

        $result = ChangedSymbols::classifyFile('app/Enums/OrderStatus.php', $source('#[\\' . self::TYPE_SCRIPT . "]\n", ' '), $source('', ''), $hunk, toolingAttributes: [self::TYPE_SCRIPT]);

        $this->assertSame([$result], ToolingAttributes::withoutAttributeOnlyFiles([$result]));
    }

    #[Test]
    public function a_listed_attribute_beside_a_changed_class_docblock_keeps_the_class_on_the_import_axis(): void
    {
        $result = $this->classify($this->orderStatus(), $this->orderStatus("/** @property-read string \$label */\n#[\\" . self::TYPE_SCRIPT . "]\n"));

        $this->assertSame([$result], ToolingAttributes::withoutAttributeOnlyFiles([$result]));
    }

    #[Test]
    public function a_new_class_with_a_listed_attribute_keeps_its_place_on_the_import_axis(): void
    {
        $source = "<?php\nnamespace App\\Contracts;\n\n#[\\" . self::TYPE_SCRIPT . "]\ninterface HasLabel\n{\n}\n";
        $lines = explode("\n", $source);
        $added = array_map(static fn (int $index, string $text): array => ['line' => $index + 1, 'text' => $text], array_keys($lines), $lines);

        $result = ChangedSymbols::classifyFile('app/Contracts/HasLabel.php', $source, null, ['added' => $added, 'removed' => []], isNew: true, toolingAttributes: [self::TYPE_SCRIPT]);

        $this->assertSame([$result], ToolingAttributes::withoutAttributeOnlyFiles([$result]));
    }

    #[Test]
    public function the_tests_of_a_changed_entry_join_the_selection(): void
    {
        $changed = [new ChangedFileSymbols('app/Enums/OrderStatus.php', 'App\\Enums\\OrderStatus', [], cosmeticOnly: true, toolingAttributes: [self::TYPE_SCRIPT])];
        $tests = ['tests/Feature/Types/TypeScriptExportTest.php', 'tests/Feature/OrderTest.php'];

        $unread = ToolingAttributes::addTo(
            ['selected' => ['tests/Feature/OrderTest.php' => [['file' => 'app/Models/Order.php', 'via' => 'support']]], 'vetoed' => [], 'readers' => []],
            $changed,
            [self::TYPE_SCRIPT => ['tests/Feature/Types/*'], 'App\\Attributes\\Audited' => ['tests/Feature/*']],
            $tests,
        );

        $this->assertSame([
            'tests/Feature/OrderTest.php' => [['file' => 'app/Models/Order.php', 'via' => 'support']],
            'tests/Feature/Types/TypeScriptExportTest.php' => [['file' => 'app/Enums/OrderStatus.php', 'via' => 'attribute']],
        ], $unread['selected']);
        $this->assertSame([], $unread['vetoed']);
    }

    #[Test]
    public function a_changed_entry_that_selects_no_test_is_untested_even_when_another_entry_selects_one(): void
    {
        $docs = 'App\\Docs\\Attributes\\';
        $changed = [new ChangedFileSymbols('app/Enums/OrderStatus.php', 'App\\Enums\\OrderStatus', [], cosmeticOnly: true, toolingAttributes: [self::TYPE_SCRIPT, $docs])];

        $unread = ToolingAttributes::addTo(['selected' => [], 'vetoed' => [], 'readers' => []], $changed, [self::TYPE_SCRIPT => ['tests/Feature/Types/*'], $docs => ['tests/Feature/Docs/*']], ['tests/Feature/Types/TypeScriptExportTest.php']);

        $this->assertSame(['tests/Feature/Types/TypeScriptExportTest.php'], array_keys($unread['selected']));
        $this->assertSame(['app/Enums/OrderStatus.php' => [$docs]], $unread['untestedAttributes'] ?? []);
    }

    #[Test]
    public function a_changed_argument_on_the_line_of_a_method_names_its_entry(): void
    {
        $method = static fn (string $name): string => "<?php\nnamespace App\\Enums;\n\nenum OrderStatus: string\n{\n    case Open = 'open';\n\n    #[\\" . self::TYPE_SCRIPT . "('{$name}')] public function label(): string\n    {\n        return 'Open';\n    }\n}\n";

        $result = $this->classify($method('Label'), $method('Title'));

        $this->assertSame([['label', MemberChange::KIND_METHOD]], array_map(static fn (MemberChange $member): array => [$member->name, $member->kind], $result->members));
        $this->assertSame([self::TYPE_SCRIPT], $result->toolingAttributes);
    }

    #[Test]
    public function an_import_that_moves_an_unchanged_attribute_within_a_namespace_entry_names_the_entry(): void
    {
        $namespace = 'Spatie\\TypeScriptTransformer\\Attributes\\';
        config()->set('richter.tests.tooling_attributes', [$namespace => ['tests/Feature/Types/*']]);

        $result = $this->classify(
            $this->orderStatus("#[Exported]\n", imports: "\nuse {$namespace}TypeScript as Exported;\n"),
            $this->orderStatus("#[Exported]\n", imports: "\nuse {$namespace}Optional as Exported;\n"),
        );

        $this->assertSame([], $result->members);
        $this->assertSame([$namespace], $result->toolingAttributes);
    }

    #[Test]
    public function an_import_that_moves_an_unchanged_attribute_to_another_entry_names_both_entries(): void
    {
        $docs = 'App\\Docs\\Attributes\\';
        config()->set('richter.tests.tooling_attributes', [self::TYPE_SCRIPT => ['tests/Feature/Types/*'], $docs => ['tests/Feature/Docs/*']]);

        $result = $this->classify(
            $this->orderStatus("#[TypeScript]\n", imports: "\nuse " . self::TYPE_SCRIPT . ";\n"),
            $this->orderStatus("#[TypeScript]\n", imports: "\nuse {$docs}TypeScript;\n"),
        );

        $this->assertSame([], $result->members);
        $this->assertEqualsCanonicalizing([self::TYPE_SCRIPT, $docs], $result->toolingAttributes);
    }

    #[Test]
    public function a_changed_import_names_every_listed_entry_in_the_file(): void
    {
        $entries = ['Vendor\\Export\\Exported', 'Vendor\\Search\\Exported', 'Vendor\\Docs\\Exported'];
        $order = static fn (string $first, string $second, string $arguments): string => "<?php\nnamespace App\\Data;\n\nuse {$first} as A;\nuse {$second} as B;\n\nfinal class OrderData\n{\n    #[A(\n{$arguments}    )]\n    public int \$total = 0;\n\n    #[B]\n    public int \$count = 0;\n\n    #[\\Vendor\\Search\\Exported]\n    public int \$rank = 0;\n}\n";
        $base = $order($entries[0], $entries[1], "        1,\n");
        $head = $order($entries[2], $entries[0], "        1,\n        2,\n");
        $hunk = [
            'added' => [['line' => 4, 'text' => "use {$entries[2]} as A;"], ['line' => 5, 'text' => "use {$entries[0]} as B;"], ['line' => 11, 'text' => '        2,']],
            'removed' => [['line' => 4, 'text' => "use {$entries[0]} as A;"], ['line' => 5, 'text' => "use {$entries[1]} as B;"]],
        ];

        $result = ChangedSymbols::classifyFile('app/Data/OrderData.php', $head, $base, $hunk, toolingAttributes: $entries);

        $this->assertSame([], $result->members);
        $this->assertEqualsCanonicalizing($entries, $result->toolingAttributes);
    }

    #[Test]
    public function a_changed_namespace_names_the_entries_its_unqualified_attributes_resolve_to(): void
    {
        $entries = ['App\\Enums\\Exported', 'App\\Billing\\Exported'];
        $status = static fn (string $namespace): string => "<?php\nnamespace {$namespace};\n\n#[Exported]\nenum OrderStatus: string\n{\n    case Open = 'open';\n}\n";
        $hunk = ['added' => [['line' => 2, 'text' => 'namespace App\\Billing;']], 'removed' => [['line' => 2, 'text' => 'namespace App\\Enums;']]];

        $result = ChangedSymbols::classifyFile('app/Enums/OrderStatus.php', $status('App\\Billing'), $status('App\\Enums'), $hunk, toolingAttributes: $entries);

        $this->assertEqualsCanonicalizing($entries, $result->toolingAttributes);
    }

    #[Test]
    public function imports_swapped_between_namespace_blocks_name_both_entries(): void
    {
        $entries = ['Vendor\\Export\\Exported', 'Vendor\\Docs\\Exported'];
        $blocks = static fn (string $first, string $second): string => "<?php\nnamespace App\\Enums {\n    use {$first} as Exported;\n\n    #[Exported]\n    enum OrderStatus: string\n    {\n        case Open = 'open';\n    }\n}\n\nnamespace App\\Billing {\n    use {$second} as Exported;\n\n    #[Exported]\n    enum InvoiceStatus: string\n    {\n        case Open = 'open';\n    }\n}\n";
        $hunk = [
            'added' => [['line' => 3, 'text' => "    use {$entries[1]} as Exported;"], ['line' => 13, 'text' => "    use {$entries[0]} as Exported;"]],
            'removed' => [['line' => 3, 'text' => "    use {$entries[0]} as Exported;"], ['line' => 13, 'text' => "    use {$entries[1]} as Exported;"]],
        ];

        $result = ChangedSymbols::classifyFile('app/Enums/OrderStatus.php', $blocks($entries[1], $entries[0]), $blocks($entries[0], $entries[1]), $hunk, toolingAttributes: $entries);

        $this->assertEqualsCanonicalizing($entries, $result->toolingAttributes);
    }

    #[Test]
    public function an_attribute_that_two_entries_name_selects_the_tests_of_both(): void
    {
        $namespace = 'Spatie\\TypeScriptTransformer\\Attributes\\';
        $globs = [$namespace => ['tests/Feature/Docs/*'], self::TYPE_SCRIPT => ['tests/Feature/Types/*']];
        config()->set('richter.tests.tooling_attributes', $globs);
        $result = $this->classify($this->orderStatus(), $this->orderStatus('#[\\' . self::TYPE_SCRIPT . "]\n"));

        $unread = ToolingAttributes::addTo(['selected' => [], 'vetoed' => [], 'readers' => []], [$result], $globs, ['tests/Feature/Docs/ExportDocsTest.php', 'tests/Feature/Types/TypeScriptExportTest.php']);

        $this->assertSame(['tests/Feature/Docs/ExportDocsTest.php', 'tests/Feature/Types/TypeScriptExportTest.php'], array_keys($unread['selected']));
    }
}
