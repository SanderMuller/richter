<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Analysis\AddedInterfaces;
use SanderMuller\Richter\Analysis\TestReferenceIndex;
use SanderMuller\Richter\Analysis\UnreadFileImpact;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A class that gains an app interface behaves as before, unless code checks for the interface. The
 * tests that reach the class are selected, and the ones that name the interface, without the full suite.
 */
final class AddedInterfaceSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    private const string REQUEST = 'app/Http/Requests/StoreParcelRequest.php';

    private const string REACHING_TEST = 'tests/Feature/ParcelControllerTest.php';

    private const string UNPINNED = 'a changed member could not be pinned to a graph node (low confidence): app/Http/Requests/StoreParcelRequest.php (class declaration)';

    protected function setUp(): void
    {
        parent::setUp();

        $this->write('app/Http/Requests/Contracts/HasPayload.php', "<?php\nnamespace App\\Http\\Requests\\Contracts;\n\ninterface HasPayload\n{\n    public function payload(): object;\n}\n");
        $this->write('app/Http/Controllers/ParcelController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Http\\Requests\\StoreParcelRequest;\n\nfinal class ParcelController\n{\n    public function store(StoreParcelRequest \$request): int\n    {\n        return \$request->amount();\n    }\n}\n");
        $this->write(self::REACHING_TEST, "<?php\nuse App\\Http\\Controllers\\ParcelController;\nit('stores', fn () => expect(app(ParcelController::class)->store(request()))->toBe(1));\n");
        $this->write('tests/Feature/UnrelatedTest.php', "<?php\nit('runs', fn () => expect(true)->toBeTrue());\n");
    }

    private function request(string $implements, string $body = '', string $before = '', string $imports = "use App\\Http\\Requests\\Contracts\\HasPayload;\n"): string
    {
        return "<?php\nnamespace App\\Http\\Requests;\n\n{$imports}use Illuminate\\Foundation\\Http\\FormRequest;\n\n{$before}final class StoreParcelRequest extends FormRequest{$implements}\n{\n{$body}    public function amount(): int\n    {\n        return 1;\n    }\n\n    public function payload(): object\n    {\n        return new \\stdClass();\n    }\n}\n";
    }

    private function addTheInterface(): void
    {
        $this->rewrite([self::REQUEST => [
            $this->request('', imports: ''),
            $this->request(' implements HasPayload', before: "/** @implements HasPayload<object> */\n"),
        ]]);
    }

    #[Test]
    public function an_interface_that_nothing_checks_for_selects_the_tests_that_reach_the_class(): void
    {
        $this->write('app/Http/Requests/UpdateParcelRequest.php', "<?php\nnamespace App\\Http\\Requests;\n\nuse App\\Http\\Requests\\Contracts\\HasPayload;\n\n/** @implements HasPayload<object> */\nfinal class UpdateParcelRequest implements \\Countable, HasPayload\n{\n    public function payload(): object { return \$this; }\n    public function count(): int { return 0; }\n}\n");
        $this->addTheInterface();

        $this->assertSame(['exit' => 0, 'tests' => [self::REACHING_TEST], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_test_that_names_the_interface_is_selected(): void
    {
        $this->write('tests/Feature/RequestContractTest.php', "<?php\nuse App\\Http\\Requests\\Contracts\\HasPayload;\nit('maps', fn () => expect(is_subclass_of(\$class, HasPayload::class))->toBeTrue());\n");
        $this->write('tests/Support/FindsPayloads.php', "<?php\nnamespace Tests\\Support;\ntrait FindsPayloads\n{\n    public function payloadType(): string { return 'App\\\\Http\\\\Requests\\\\Contracts\\\\HasPayload'; }\n}\n");
        $this->write('tests/Feature/PayloadTest.php', "<?php\nuses(Tests\\Support\\FindsPayloads::class);\nit('finds', fn () => expect(\$this->payloadType())->toBeString());\n");
        $this->write('tests/Feature/InterfaceListTest.php', "<?php\nit('lists', fn () => expect(class_implements(\$class))->not->toBe([]));\n");
        $this->write('tests/Support/FakePayload.php', "<?php\nnamespace Tests\\Support;\nuse App\\Http\\Requests\\Contracts\\HasPayload;\nfinal class FakePayload implements HasPayload\n{\n    public function payload(): object { return \$this; }\n}\n");
        $this->addTheInterface();

        $this->assertSame([
            'exit' => 0,
            'tests' => ['tests/Feature/InterfaceListTest.php', self::REACHING_TEST, 'tests/Feature/PayloadTest.php', 'tests/Feature/RequestContractTest.php'],
            'reasons' => [],
        ], $this->select());
        $this->assertStringContainsString('it checks for an interface that the changed class in ' . self::REQUEST . ' now implements', $this->explain('tests/Feature/RequestContractTest.php'));
    }

    /** @return Iterator<string, array{0: string, 1: string}> a file and its source */
    public static function checks(): Iterator
    {
        $class = static fn (string $code, string $import = "use App\\Http\\Requests\\Contracts\\HasPayload;\n"): string => "<?php\nnamespace App\\Support;\n\n{$import}\nfinal class ParcelPayloads\n{\n    public function map(mixed \$value): mixed\n    {\n        return {$code};\n    }\n}\n";

        yield 'an instanceof' => ['app/Support/ParcelPayloads.php', $class('$value instanceof HasPayload')];
        yield 'an alias' => ['app/Support/ParcelPayloads.php', $class('$value instanceof Payload', "use App\\Http\\Requests\\Contracts\\HasPayload as Payload;\n")];
        yield 'a namespace import' => ['app/Support/ParcelPayloads.php', $class('$value instanceof Contracts\\HasPayload', "use App\\Http\\Requests\\Contracts;\n")];
        yield 'another case' => ['app/Support/ParcelPayloads.php', $class('is_a($value, \\App\\Http\\Requests\\Contracts\\haspayload::class)', '')];
        yield 'a parameter type' => ['app/Support/ParcelPayloads.php', $class('static fn (HasPayload $payloadType): object => $payloadType->payload()')];
        yield 'a string' => ['config/parcel.php', "<?php\nreturn ['payloadType' => 'App\\\\Http\\\\Requests\\\\Contracts\\\\HasPayload'];\n"];
        yield 'a view' => ['resources/views/parcel.blade.php', "@if (\$request instanceof \\App\\Http\\Requests\\Contracts\\HasPayload) yes @endif\n"];
        yield 'an interface that extends it' => ['app/Http/Requests/Contracts/HasRows.php', "<?php\nnamespace App\\Http\\Requests\\Contracts;\n\ninterface HasRows extends HasPayload\n{\n}\n"];
        yield 'code that lists the interfaces of any class' => ['app/Support/ParcelPayloads.php', $class('class_implements($value)', '')];
        yield 'a lookup of a name in a variable' => ['app/Support/ParcelPayloads.php', $class('in_array($this->name, class_implements($value), true)', '')];
        yield 'reflection that lists the interfaces' => ['app/Support/ParcelPayloads.php', $class('(new \\ReflectionClass($value))->getInterfaceNames()', '')];
        yield 'a support file that no test uses' => ['tests/Support/FindsPayloads.php', "<?php\nnamespace Tests\\Support;\ntrait FindsPayloads\n{\n    public function payloadType(): string { return \\App\\Http\\Requests\\Contracts\\HasPayload::class; }\n}\n"];
    }

    #[DataProvider('checks')]
    #[Test]
    public function code_that_can_check_for_the_interface_keeps_the_full_suite(string $file, string $source): void
    {
        $this->write($file, $source);
        $this->addTheInterface();

        $selection = $this->select();

        $this->assertSame(2, $selection['exit']);
        $this->assertContains(self::UNPINNED, $selection['reasons']);
    }

    /** @return Iterator<string, array{0: string}> */
    public static function lookups(): Iterator
    {
        yield 'a list of its own interfaces' => ['$own = class_implements(static::class); return in_array(\\Countable::class, $own, true);'];
        yield 'in_array() with a name' => ['return in_array(\\Countable::class, class_implements($value), true);'];
        yield 'isset() with a name' => ['return isset(class_implements($value)[\\Countable::class]);'];
    }

    #[DataProvider('lookups')]
    #[Test]
    public function code_that_looks_up_another_interface_by_name_does_not_count(string $code): void
    {
        $this->write('app/Support/ParcelPayloads.php', "<?php\nnamespace App\\Support;\n\nfinal class ParcelPayloads\n{\n    public function isCountable(mixed \$value): bool\n    {\n        {$code}\n    }\n}\n");
        $this->addTheInterface();

        $this->assertSame([], $this->select()['reasons']);
    }

    /** @return Iterator<string, array{0: array{implements: string}, 1: array{implements: string, before?: string, body?: string}}> the request on the base side and the head side */
    public static function otherDeclarations(): Iterator
    {
        $added = ' implements HasPayload';

        yield 'a vendor interface' => [['implements' => ''], ['implements' => ' implements \\Illuminate\\Contracts\\Queue\\ShouldQueue']];
        yield 'an app and a vendor interface' => [['implements' => ''], ['implements' => $added . ', \\Countable']];
        yield 'a removed interface' => [['implements' => $added], ['implements' => '']];
        yield 'an interface in place of another' => [['implements' => ' implements \\Countable'], ['implements' => $added]];
        yield 'an attribute too' => [['implements' => ''], ['implements' => $added, 'before' => "#[\\AllowDynamicProperties]\n"]];
        yield 'a trait too' => [['implements' => ''], ['implements' => $added, 'body' => "    use \\Illuminate\\Support\\Traits\\Macroable;\n\n"]];
        yield 'code outside the class too' => [['implements' => ''], ['implements' => $added, 'before' => "ini_set('precision', '14');\n\n"]];
        yield 'an interface with a constant' => [['implements' => ''], ['implements' => ' implements Contracts\\HasLimit']];
        yield 'an interface with an attribute' => [['implements' => ''], ['implements' => ' implements Contracts\\IsBound']];
        yield 'an interface that extends another one' => [['implements' => ''], ['implements' => ' implements Contracts\\IsQueued']];
        yield 'an interface that no file declares' => [['implements' => ''], ['implements' => ' implements Contracts\\IsMissing']];
    }

    /**
     * @param  array{implements: string}  $base
     * @param  array{implements: string, before?: string, body?: string}  $head
     */
    #[DataProvider('otherDeclarations')]
    #[Test]
    public function any_other_change_to_the_declaration_keeps_the_full_suite(array $base, array $head): void
    {
        $contract = static fn (string $name, string $code): string => "<?php\nnamespace App\\Http\\Requests\\Contracts;\n\n{$code}\n";
        $this->write('app/Http/Requests/Contracts/HasLimit.php', $contract('HasLimit', "interface HasLimit\n{\n    public const int LIMIT = 5;\n}"));
        $this->write('app/Http/Requests/Contracts/IsBound.php', $contract('IsBound', "#[Listed]\ninterface IsBound\n{\n}"));
        $this->write('app/Http/Requests/Contracts/IsQueued.php', $contract('IsQueued', "interface IsQueued extends \\Illuminate\\Contracts\\Queue\\ShouldQueue\n{\n}"));
        $this->rewrite([self::REQUEST => [$this->request(...$base), $this->request(...$head)]]);

        $selection = $this->select();

        $this->assertSame(2, $selection['exit']);
        $this->assertContains(self::UNPINNED, $selection['reasons']);
    }

    #[Test]
    public function another_change_that_cannot_be_placed_is_still_named(): void
    {
        $this->rewrite([self::REQUEST => [
            $this->request('', "    public int \$limit = 1;\n\n"),
            $this->request(' implements HasPayload', "    public int \$limit = 2;\n\n"),
        ]]);

        $selection = $this->select();

        $this->assertSame(2, $selection['exit']);
        $this->assertSame(['a changed member could not be pinned to a graph node (low confidence): app/Http/Requests/StoreParcelRequest.php (property limit)'], $selection['reasons']);
    }

    #[Test]
    public function only_a_diff_of_the_working_tree_settles_the_declaration(): void
    {
        $changed = [new ChangedFileSymbols(self::REQUEST, 'App\\Http\\Requests\\StoreParcelRequest', [
            new MemberChange('', MemberChange::KIND_CLASS, MemberChange::CHANGE_MODIFIED, resolvable: false, addedInterfaces: ['App\\Http\\Requests\\Contracts\\HasPayload']),
        ], cosmeticOnly: false)];
        $uncertain = static fn (string $head): array => AddedInterfaces::settle($changed, UnreadFileImpact::none(), $head, base_path(), new TestReferenceIndex(base_path()))['changed'][0]->uncertainMembers();

        $this->assertCount(1, $uncertain('feature'));
        $this->assertSame([], $uncertain('HEAD'));
    }
}
