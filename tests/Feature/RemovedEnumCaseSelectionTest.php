<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Changes\ChangedSymbols;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A renamed enum case reaches the code that read it, not the code that reads the other cases. When
 * something can still ask for the old case without its name, every reader of the enum counts.
 */
final class RemovedEnumCaseSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    private const string ENUM = "<?php\nnamespace App\\Enums;\n\nenum LedgerState: string\n{\n%s    case Open = 'open';\n    case %s = %s;\n%s}\n";

    /**
     * `Closed` becomes `Settled`, read by `LedgerCloser`. `LedgerOpener` reads `Open` and does not change.
     *
     * @param  array{string, string}  $values  the backing value before and after, as PHP
     */
    private function renameCase(string $traitUse = '', string $method = '', ?string $closerBase = null, array $values = ["'closed'", "'settled'"], string $reader = 'app/Support/LedgerCloser.php'): void
    {
        $read = static fn (string $class, string $case): string => "<?php\nnamespace App\\Support;\n\nuse App\\Enums\\LedgerState;\n\nfinal class {$class}\n{\n    public function state(): mixed\n    {\n        return {$case};\n    }\n}\n";

        $this->write('app/Support/LedgerOpener.php', $read('LedgerOpener', 'LedgerState::Open'));
        $this->write('tests/Unit/LedgerOpenerTest.php', "<?php\nuse App\\Support\\LedgerOpener;\n\nit('opens', fn () => expect(new LedgerOpener()->state())->not->toBeNull());\n");
        $this->write('tests/Unit/LedgerCloserTest.php', "<?php\nuse App\\Support\\LedgerCloser;\n\nit('closes', fn () => expect(new LedgerCloser()->state())->not->toBeNull());\n");

        $this->rewrite([
            'app/Enums/LedgerState.php' => [sprintf(self::ENUM, $traitUse, 'Closed', $values[0], $method), sprintf(self::ENUM, $traitUse, 'Settled', $values[1], $method)],
            $reader => [$closerBase ?? $read('LedgerCloser', 'LedgerState::Closed'), $read('LedgerCloser', 'LedgerState::Settled')],
        ]);
    }

    #[Test]
    public function a_renamed_case_selects_no_test_of_another_case(): void
    {
        $this->renameCase();

        $result = $this->select();

        $this->assertSame(0, $result['exit'], implode("\n", $result['reasons']));
        $this->assertSame(['tests/Unit/LedgerCloserTest.php'], $result['tests']);
    }

    /** @return Iterator<string, array{string}> */
    public static function mentionsThatCanAskForAnyCase(): Iterator
    {
        yield 'a list of the cases' => ['return LedgerState::cases();'];
        yield 'a lookup by value' => ['return LedgerState::from($this->value);'];
        yield 'a nullable lookup by value' => ['return LedgerState::tryFrom($this->value);'];
        yield 'the class name' => ['return LedgerState::class;'];
        yield 'a type that Laravel can fill' => ['return fn (LedgerState $state) => $state;'];
        yield 'another static call' => ['return LedgerState::options();'];
        yield 'a case read by a computed name' => ['return LedgerState::{$this->name};'];
        yield 'the removed case itself' => ['return defined("x") ? LedgerState::Closed : null;'];
        yield 'a call after a comment on the same line' => ['/* every */ return LedgerState::cases();'];
        yield 'a call on a line with a URL' => ['return ["https://example.com", LedgerState::cases()];'];
        yield 'a call on a line that starts with a multiplication' => ["return 2\n            * count(LedgerState::cases());"];
        yield 'a call after the end of a comment block' => ["/*\n         * every */ return LedgerState::cases();"];
        yield 'a call in a file with a very long comment line' => ['// ' . str_repeat('x', 2_000_000) . "\n        return LedgerState::cases();"];
        yield 'a call on a case' => ['return LedgerState::Open::cases();'];
        yield 'a trait method called on a case' => ['return LedgerState::Open->all();'];
        yield 'a type in a docblock' => ["/**\n         * @var list<LedgerState> \$states\n         */\n        return \$states;"];
        yield 'the old value in a string' => ["return \$this->state === 'closed';"];
        yield 'the old name in a string' => ['return $this->name === "Closed";'];
        yield 'the name in a string' => ['return "App\\\\Enums\\\\LedgerState";'];
    }

    #[Test]
    #[DataProvider('mentionsThatCanAskForAnyCase')]
    public function a_renamed_case_that_code_can_still_ask_for_selects_the_tests_of_every_case(string $body): void
    {
        $this->write('app/Support/LedgerFilter.php', "<?php\nnamespace App\\Support;\n\nuse App\\Enums\\LedgerState;\n\nfinal class LedgerFilter\n{\n    public function states(): mixed\n    {\n        {$body}\n    }\n}\n");
        $this->renameCase();

        $this->assertContains('tests/Unit/LedgerOpenerTest.php', $this->select()['tests']);
    }

    #[Test]
    public function a_comment_that_holds_the_name_of_the_enum_reads_no_case(): void
    {
        $this->write('app/Support/LedgerFilter.php', "<?php\nnamespace App\\Support;\n\n// A LedgerState is set by the bank.\nfinal class LedgerFilter\n{\n    # LedgerState values come from the bank.\n}\n");
        $this->renameCase();

        $this->assertSame(['tests/Unit/LedgerCloserTest.php'], $this->select()['tests']);
    }

    #[Test]
    public function a_view_that_prints_the_cases_on_a_comment_line_selects_the_tests_of_every_case(): void
    {
        $this->write('resources/views/ledgers.blade.php', "<script>\n    // {{ count(\\App\\Enums\\LedgerState::cases()) }} states\n</script>\n");
        $this->renameCase();

        $this->assertContains('tests/Unit/LedgerOpenerTest.php', $this->select()['tests']);
    }

    /** @return Iterator<string, array{string, string}> */
    public static function filesOutsideTheScannedCode(): Iterator
    {
        yield 'a directive on a comment line of a view' => ['resources/views/ledgers.blade.php', "<script>\n    // @json(\\App\\Enums\\LedgerState::cases())\n</script>\n"];
        yield 'a language file' => ['lang/en/ledgers.php', "<?php\n\nuse App\\Enums\\LedgerState;\n\nreturn [LedgerState::Closed->value => 'Closed'];\n"];
        yield 'a language file under resources' => ['resources/lang/en/ledgers.php', "<?php\n\nuse App\\Enums\\LedgerState;\n\nreturn [LedgerState::Closed->value => 'Closed'];\n"];
    }

    #[Test]
    #[DataProvider('filesOutsideTheScannedCode')]
    public function a_file_that_is_not_a_class_can_ask_for_the_removed_case(string $path, string $source): void
    {
        $this->write($path, $source);
        $this->renameCase();

        $this->assertContains('tests/Unit/LedgerOpenerTest.php', $this->select()['tests']);
    }

    #[Test]
    public function an_aliased_import_selects_the_tests_of_every_case(): void
    {
        $this->write('app/Support/LedgerFilter.php', "<?php\nnamespace App\\Support;\n\nuse App\\Enums\\LedgerState as State;\n\nfinal class LedgerFilter\n{\n    public function states(): array\n    {\n        return State::cases();\n    }\n}\n");
        $this->renameCase();

        $this->assertContains('tests/Unit/LedgerOpenerTest.php', $this->select()['tests']);
    }

    /** @return Iterator<string, array{string, string}> */
    public static function lookupsInsideTheEnum(): Iterator
    {
        yield 'a method that lists the cases' => ['', "\n    public function next(): self\n    {\n        return self::cases()[1];\n    }\n"];
        yield 'a method that still reads the removed case' => ['', "\n    public function isFinal(): bool\n    {\n        return \$this === self::Closed;\n    }\n"];
        yield 'a constant that still reads the removed case' => ['', "\n    public const self LAST = self::Closed;\n"];
        yield 'an instance method of a trait that still reads the removed case' => ["    use LedgerChecks;\n\n", ''];
        yield 'a method that passes the class name on' => ['', "\n    public function next(): object\n    {\n        return collect(new \\ReflectionEnum(self::class)->getCases())->last();\n    }\n"];
        yield 'a method that calls a trait method' => ["    use LedgerStates;\n\n", "\n    public function next(): self\n    {\n        return self::all()[1];\n    }\n"];
        yield 'a method that calls a trait method by the name of the enum' => ["    use LedgerStates;\n\n", "\n    public function next(): self\n    {\n        return LedgerState::all()[1];\n    }\n"];
        yield 'a method that calls a static trait method on itself' => ["    use LedgerStates;\n\n", "\n    public function next(): self\n    {\n        return \$this->all()[1];\n    }\n"];
        yield 'a method that calls a static trait method through its value' => ["    use LedgerStates;\n\n", "\n    public function next(): self\n    {\n        return \$this::all()[1];\n    }\n"];
        yield 'a method that passes its own class name on' => ['', "\n    public function next(): object\n    {\n        return EnumList::last(\$this::class);\n    }\n"];
        yield 'a method that uses the class constant' => ['', "\n    public function next(): object\n    {\n        return EnumList::last(__CLASS__);\n    }\n"];
        yield 'a method that reads a constant by a string' => ['', "\n    public function next(): self\n    {\n        return constant('self::Closed');\n    }\n"];
        yield 'a method that reads a computed case' => ['', "\n    public function next(): self\n    {\n        return self::{\$this->follower()};\n    }\n"];
        yield 'a method with a computed name' => ['', "\n    public function next(string \$lookup): mixed\n    {\n        return self::{\$lookup}();\n    }\n"];
        yield 'a method that compares with the old value' => ['', "\n    public function isFinal(): bool\n    {\n        return \$this->value === 'closed';\n    }\n"];
        yield 'an instance method of a trait that calls a static one' => ["    use LedgerLists;\n\n", ''];
        yield 'an instance method of a trait' => ["    use LedgerSteps;\n\n", ''];
        yield 'an instance method of a trait of a trait' => ["    use LedgerWorkflow;\n\n", ''];
        yield 'a trait from outside the app' => ["    use \\Illuminate\\Support\\Traits\\Macroable;\n\n", ''];
    }

    #[Test]
    #[DataProvider('lookupsInsideTheEnum')]
    public function an_enum_that_looks_up_its_own_cases_selects_the_tests_of_every_case(string $traitUse, string $method): void
    {
        $this->writeTraits();
        $this->renameCase($traitUse, $method);

        $this->assertContains('tests/Unit/LedgerOpenerTest.php', $this->select()['tests']);
    }

    #[Test]
    public function a_static_trait_method_that_nothing_calls_does_not_widen_the_selection(): void
    {
        $this->writeTraits();
        $this->renameCase("    use LedgerStates;\n\n");

        $this->assertSame(['tests/Unit/LedgerCloserTest.php'], $this->select()['tests']);
    }

    #[Test]
    public function an_enum_whose_methods_name_their_cases_selects_no_test_of_another_case(): void
    {
        $this->write('app/Support/LedgerLabel.php', "<?php\nnamespace App\\Support;\n\nuse App\\Enums\\LedgerState;\n\nfinal class LedgerLabel\n{\n    public string \$label;\n\n    public function __construct()\n    {\n        \$this->label = LedgerState::Open->label();\n    }\n}\n");
        $this->renameCase(method: "\n    public function label(): string\n    {\n        return \$this->isOpen() ? __('ledgers.open') : ucfirst(\$this->value);\n    }\n\n    public function isOpen(): bool\n    {\n        return \$this === self::Open;\n    }\n");

        $this->assertSame(['tests/Unit/LedgerCloserTest.php'], $this->select()['tests']);
    }

    /** @return Iterator<string, array{string, string, bool}> */
    public static function backingValues(): Iterator
    {
        yield 'the new case keeps the value' => ["'closed'", "'closed'", false];
        yield 'the value was a number' => ['2', '3', true];
        yield 'the new case keeps the number' => ['2', '2', false];
        yield 'the value was computed' => ["'clo' . 'sed'", "'settled'", true];
    }

    /** `LedgerOpener` compares with a string that stays the value of a case, or that nothing can search for. */
    #[Test]
    #[DataProvider('backingValues')]
    public function the_old_value_counts_only_when_no_case_has_it_now(string $old, string $new, bool $everyCase): void
    {
        $this->write('app/Support/LedgerFilter.php', "<?php\nnamespace App\\Support;\n\nfinal class LedgerFilter\n{\n    public string \$state = 'closed';\n}\n");
        $this->renameCase(values: [$old, $new]);

        $this->assertSame($everyCase, in_array('tests/Unit/LedgerOpenerTest.php', $this->select()['tests'], strict: true));
    }

    /** The scan reads the working tree, which says nothing about a commit. */
    #[Test]
    public function a_diff_against_another_head_keeps_the_removed_case(): void
    {
        $this->renameCase();

        $unread = static fn (string $head): array => array_column(
            array_filter(array_merge(...array_column(ChangedSymbols::resolveWithScope('some-base', $head)['changed'], 'members')), static fn (MemberChange $member): bool => $member->unread),
            'name',
        );

        $this->assertSame(['Closed'], $unread('HEAD'));
        $this->assertSame([], $unread('some-head'));
    }

    #[Test]
    public function an_enum_that_the_diff_also_moves_selects_the_tests_of_every_case(): void
    {
        $this->renameCase();
        $base = sprintf(self::ENUM, '', 'Closed', "'closed'", '');
        $closer = (string) file_get_contents(base_path('app/Support/LedgerCloser.php'));
        $line = 1 + (int) array_search('        return LedgerState::Settled;', explode("\n", $closer), strict: true);

        $this->fakeDiff(
            ['app/Enums/OldLedgerState.php' => $base, 'app/Enums/LedgerState.php' => $base, 'app/Support/LedgerCloser.php' => str_replace('Settled', 'Closed', $closer)],
            "diff --git a/app/Enums/OldLedgerState.php b/app/Enums/LedgerState.php\nsimilarity index 90%\nrename from app/Enums/OldLedgerState.php\nrename to app/Enums/LedgerState.php\n--- a/app/Enums/OldLedgerState.php\n+++ b/app/Enums/LedgerState.php\n@@ -7,1 +7,1 @@\n-    case Closed = 'closed';\n+    case Settled = 'settled';\n"
            . "diff --git a/app/Support/LedgerCloser.php b/app/Support/LedgerCloser.php\n--- a/app/Support/LedgerCloser.php\n+++ b/app/Support/LedgerCloser.php\n@@ -{$line},1 +{$line},1 @@\n-        return LedgerState::Closed;\n+        return LedgerState::Settled;\n",
        );

        $this->assertContains('tests/Unit/LedgerOpenerTest.php', $this->select()['tests']);
    }

    #[Test]
    public function a_case_that_only_a_seeder_read_selects_the_tests_of_every_case(): void
    {
        $this->renameCase(reader: 'database/seeders/LedgerSeeder.php');

        $this->assertContains('tests/Unit/LedgerOpenerTest.php', $this->select()['tests']);
    }

    #[Test]
    public function a_case_that_no_removed_line_read_selects_the_tests_of_every_case(): void
    {
        $this->renameCase(closerBase: "<?php\nnamespace App\\Support;\n\nuse App\\Enums\\LedgerState;\n\nfinal class LedgerCloser\n{\n    public function state(): mixed\n    {\n        return null;\n    }\n}\n");

        $this->assertContains('tests/Unit/LedgerOpenerTest.php', $this->select()['tests']);
    }

    #[Test]
    public function a_reader_outside_the_diff_paths_selects_the_tests_of_every_case(): void
    {
        $this->renameCase();

        $this->assertContains('tests/Unit/LedgerOpenerTest.php', $this->select(['--diff-path' => ['app/Enums']])['tests']);
    }

    private function writeTraits(): void
    {
        $trait = static fn (string $name, string $body): string => "<?php\nnamespace App\\Enums;\n\ntrait {$name}\n{\n{$body}}\n";

        $this->write('app/Enums/LedgerStates.php', $trait('LedgerStates', "    public static function all(): array\n    {\n        return self::cases();\n    }\n"));
        $this->write('app/Enums/LedgerSteps.php', $trait('LedgerSteps', "    public function next(): self\n    {\n        return self::cases()[1];\n    }\n"));
        $this->write('app/Enums/LedgerLists.php', $trait('LedgerLists', "    use LedgerStates;\n\n    public function next(): self\n    {\n        return self::all()[1];\n    }\n"));
        $this->write('app/Enums/LedgerChecks.php', $trait('LedgerChecks', "    public function isFinal(): bool\n    {\n        return \$this === self::Closed;\n    }\n"));
        $this->write('app/Enums/LedgerWorkflow.php', $trait('LedgerWorkflow', "    use LedgerSteps;\n"));
    }
}
