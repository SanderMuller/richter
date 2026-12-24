<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A renamed enum case reaches the code that read it, not the code that reads the other cases. When
 * something can still ask for the old case without its name, every reader of the enum counts.
 */
final class RemovedEnumCaseSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    private const string ENUM = "<?php\nnamespace App\\Enums;\n\nenum LedgerState: string\n{\n%s    case Open = 'open';\n    case %s = '%s';\n%s}\n";

    /** `Closed` becomes `Settled`, read by `LedgerCloser`. `LedgerOpener` reads `Open` and does not change. */
    private function renameCase(string $traitUse = '', string $method = '', ?string $closerBase = null): void
    {
        $reader = static fn (string $class, string $case): string => "<?php\nnamespace App\\Support;\n\nuse App\\Enums\\LedgerState;\n\nfinal class {$class}\n{\n    public function state(): mixed\n    {\n        return {$case};\n    }\n}\n";

        $this->write('app/Support/LedgerOpener.php', $reader('LedgerOpener', 'LedgerState::Open'));
        $this->write('tests/Unit/LedgerOpenerTest.php', "<?php\nuse App\\Support\\LedgerOpener;\n\nit('opens', fn () => expect(new LedgerOpener()->state())->not->toBeNull());\n");
        $this->write('tests/Unit/LedgerCloserTest.php', "<?php\nuse App\\Support\\LedgerCloser;\n\nit('closes', fn () => expect(new LedgerCloser()->state())->not->toBeNull());\n");

        $this->rewrite([
            'app/Enums/LedgerState.php' => [sprintf(self::ENUM, $traitUse, 'Closed', 'closed', $method), sprintf(self::ENUM, $traitUse, 'Settled', 'settled', $method)],
            'app/Support/LedgerCloser.php' => [$closerBase ?? $reader('LedgerCloser', 'LedgerState::Closed'), $reader('LedgerCloser', 'LedgerState::Settled')],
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
        $this->write('app/Support/LedgerFilter.php', "<?php\nnamespace App\\Support;\n\n/**\n * A LedgerState is set by the bank.\n */\nfinal class LedgerFilter\n{\n    // LedgerState values come from the bank.\n}\n");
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
        yield 'a method that calls a trait method' => ["    use LedgerStates;\n\n", "\n    public function next(): self\n    {\n        return self::all()[1];\n    }\n"];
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
        $this->write('app/Enums/LedgerWorkflow.php', $trait('LedgerWorkflow', "    use LedgerSteps;\n"));
    }
}
