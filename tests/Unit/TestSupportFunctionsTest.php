<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Illuminate\Support\Facades\File;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Analysis\AffectedTests;
use SanderMuller\Richter\Analysis\TestReferenceIndex;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A file of helper functions under `tests/` that names an entry point. Its code runs only when a
 * test calls one of its functions, so the tests that call them, directly or through another helper,
 * are the tests that reach the entry point.
 */
final class TestSupportFunctionsTest extends TestCase
{
    private const string ENTRY = 'command::demo:maintain';

    private const string HELPER = "<?php\nuse Illuminate\\Support\\Facades\\Artisan;\n\nfunction runMaintenance(): void\n{\n    expect(Artisan::call('demo:maintain'))->toBe(0);\n}\n";

    /**
     * @param  array<string, string>  $sources  file => source, beside the helper in `tests/Support/Maintenance.php`
     * @return array{determinable: bool, reasons: list<string>, tests: list<string>, ...}
     */
    private function select(array $sources, string $helper = self::HELPER): array
    {
        $index = new TestReferenceIndex();
        $index->addSource($helper, 'tests/Support/Maintenance.php');

        foreach ($sources as $file => $source) {
            $index->addSource($source, $file);
        }

        return AffectedTests::select(['coverage' => [], 'entryPoints' => [self::ENTRY], 'lowConfidence' => false], [], $index, unresolvedDispatchSites: []);
    }

    #[Test]
    public function a_test_that_includes_the_helper_and_calls_it_is_selected(): void
    {
        $selection = $this->select([
            'tests/Feature/MaintenanceTest.php' => "<?php\nrequire_once __DIR__ . '/../Support/Maintenance.php';\nit('runs maintenance', function () { runMaintenance(); });\n",
            'tests/Feature/OtherTest.php' => "<?php\nit('runs', fn () => expect(true)->toBeTrue());\n",
        ]);

        $this->assertSame([], $selection['reasons']);
        $this->assertTrue($selection['determinable']);
        $this->assertSame(['tests/Feature/MaintenanceTest.php'], $selection['tests']);
    }

    #[Test]
    public function a_helper_loaded_for_every_test_selects_only_its_callers(): void
    {
        $selection = $this->select([
            'tests/Pest.php' => "<?php\nrequire_once __DIR__ . '/Support/Maintenance.php';\n",
            'tests/Feature/MaintenanceTest.php' => "<?php\nit('runs maintenance', fn () => runMaintenance());\n",
            'tests/Feature/OtherTest.php' => "<?php\nit('runs', fn () => expect(true)->toBeTrue());\n",
        ]);

        $this->assertTrue($selection['determinable']);
        $this->assertSame(['tests/Feature/MaintenanceTest.php'], $selection['tests']);
    }

    #[Test]
    public function callers_are_followed_through_another_helper_and_a_support_trait(): void
    {
        $selection = $this->select([
            'tests/Support/Nightly.php' => "<?php\nfunction runNightly(): void\n{\n    runMaintenance();\n}\n",
            'tests/Support/RunsJobs.php' => "<?php\nnamespace Tests\\Support;\ntrait RunsJobs\n{\n    public function runAll(): void\n    {\n        runNightly();\n    }\n}\n",
            'tests/Feature/NightlyTest.php' => "<?php\nit('runs nightly', fn () => runNightly());\n",
            'tests/Feature/JobsTest.php' => "<?php\nuses(Tests\\Support\\RunsJobs::class);\nit('runs all', function () { \$this->runAll(); });\n",
            'tests/Feature/OtherTest.php' => "<?php\nit('runs', fn () => expect(true)->toBeTrue());\n",
        ]);

        $this->assertTrue($selection['determinable']);
        $this->assertSame(['tests/Feature/JobsTest.php', 'tests/Feature/NightlyTest.php'], $selection['tests']);
    }

    #[Test]
    public function a_method_with_the_same_name_is_no_call(): void
    {
        $selection = $this->select([
            'tests/Feature/MaintenanceTest.php' => "<?php\nit('runs maintenance', fn () => runMaintenance());\n",
            'tests/Feature/MethodTest.php' => "<?php\nit('calls a method', fn () => \$this->runMaintenance());\n",
        ]);

        $this->assertSame(['tests/Feature/MaintenanceTest.php'], $selection['tests']);
    }

    #[Test]
    public function a_function_a_test_declares_is_followed_to_its_callers(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nfunction buildPayload(): array { return []; }\nit('builds', fn () => expect(buildPayload())->toBe([]));\n", 'tests/Feature/PayloadTest.php');
        $index->addSource("<?php\nit('posts', fn () => expect(buildPayload())->toBeArray());\n", 'tests/Feature/PostTest.php');
        $index->addSource("<?php\nit('runs', fn () => expect(true)->toBeTrue());\n", 'tests/Feature/OtherTest.php');

        $this->assertSame(['tests/Feature/PostTest.php'], $index->runnableUsersOf(['tests/Feature/PayloadTest.php']));
    }

    /** @return Iterator<string, array{string}> */
    public static function otherCallForms(): Iterator
    {
        yield 'an aliased import' => ["<?php\nuse function Tests\\Support\\runMaintenance as maintain;\nit('runs', fn () => maintain());\n"];
        yield 'a grouped aliased import' => ["<?php\nuse function Tests\\Support\\{runMaintenance as maintain};\nit('runs', fn () => maintain());\n"];
        yield 'a namespaced string callable' => ["<?php\nit('runs', fn () => call_user_func('Tests\\\\Support\\\\runMaintenance'));\n"];
        yield 'a call right after an arrow' => ["<?php\nit('runs', fn () =>runMaintenance());\n"];
        yield 'a fully qualified call' => ["<?php\nit('runs', fn () => \\Tests\\Support\\runMaintenance());\n"];
    }

    #[Test]
    #[DataProvider('otherCallForms')]
    public function other_call_forms_select_the_test(string $source): void
    {
        $selection = $this->select(['tests/Feature/MaintenanceTest.php' => $source]);

        $this->assertSame(['tests/Feature/MaintenanceTest.php'], $selection['tests']);
    }

    /** A sibling reference that cannot be followed must not be dropped because the helper maps. */
    #[Test]
    public function an_unfollowable_reference_beside_the_helper_keeps_the_veto(): void
    {
        $selection = $this->select([
            'tests/Pest.php' => "<?php\nuses()->beforeEach(fn () => Illuminate\\Support\\Facades\\Artisan::call('demo:maintain'))->in('Feature');\n",
            'tests/Feature/MaintenanceTest.php' => "<?php\nit('runs maintenance', fn () => runMaintenance());\n",
            'tests/Feature/OtherTest.php' => "<?php\nit('runs', fn () => expect(true)->toBeTrue());\n",
        ]);

        $this->assertFalse($selection['determinable']);
    }

    #[Test]
    public function a_caller_that_cannot_be_followed_keeps_the_veto(): void
    {
        $selection = $this->select([
            'tests/Datasets/Maintenance.php' => "<?php\ndataset('maintained', fn () => [runMaintenance()]);\n",
            'tests/Feature/MaintenanceTest.php' => "<?php\nit('runs maintenance', fn () => runMaintenance());\n",
        ]);

        $this->assertFalse($selection['determinable']);
        $this->assertSame(['tests referencing "' . self::ENTRY . '" live only in non-test support files — cannot map them to runnable tests: tests/Datasets/Maintenance.php runs top-level code, so the tests it reaches are not known (it uses runmaintenance() from tests/Support/Maintenance.php)'], $selection['reasons']);
    }

    private const string WORKER = "<?php\nrequire __DIR__ . '/../../vendor/autoload.php';\nrunMaintenance();\n";

    /** @return Iterator<string, array{array<string, string>, string, non-empty-string}> */
    public static function filesWithTopLevelCode(): Iterator
    {
        $loads = "<?php\nrequire_once __DIR__ . '/../Support/Maintenance.php';\nit('runs maintenance', fn () => runMaintenance());\n";
        $starts = "<?php\nuse Symfony\\Component\\Process\\Process;\nit('runs the worker', fn () => (new Process(['php', base_path('tests/Support/worker.php')]))->mustRun());\n";

        yield 'a helper a test includes' => [['tests/Feature/MaintenanceTest.php' => $loads], self::HELPER . "\nArtisan::call('demo:maintain');\n", 'tests/Support/Maintenance.php runs top-level code, so the tests it reaches are not known'];
        yield 'a script a test starts' => [['tests/Support/worker.php' => self::WORKER, 'tests/Feature/WorkerTest.php' => $starts], self::HELPER, 'tests/Support/worker.php runs top-level code, so the tests it reaches are not known (it uses runmaintenance() from tests/Support/Maintenance.php)'];
        yield 'a script a test starts beside a runner that globs the directory' => [[
            'tests/Support/worker.php' => self::WORKER,
            'tests/Feature/WorkerTest.php' => $starts,
            'tests/Feature/AllWorkersTest.php' => "<?php\nit('runs all', function () { foreach (glob(base_path('tests/Support') . '/*.php') as \$script) { exec('php ' . \$script); } });\n",
        ], self::HELPER, 'tests/Support/worker.php runs top-level code, so the tests it reaches are not known (it uses runmaintenance() from tests/Support/Maintenance.php)'];
        yield 'a script a test starts beside a name built with sprintf' => [[
            'tests/Support/worker.php' => self::WORKER,
            'tests/Feature/WorkerTest.php' => $starts,
            'tests/Feature/KindTest.php' => "<?php\nit('runs a kind', fn () => exec(sprintf('php tests/Support/%s.php', 'worker')));\n",
        ], self::HELPER, 'tests/Support/worker.php runs top-level code, so the tests it reaches are not known (it uses runmaintenance() from tests/Support/Maintenance.php)'];
        yield 'a data file a directory loader reads' => [[
            'tests/Fixtures/lang/en/messages.php' => "<?php\nreturn ['done' => runMaintenance()];\n",
            'tests/Feature/TranslationTest.php' => "<?php\nit('translates', function () { app('translator')->addNamespace('demo', __DIR__ . '/../Fixtures/lang'); });\n",
            'tests/Feature/LangFilesTest.php' => "<?php\nit('has the file', fn () => expect(file_exists(lang_path('en/messages.php')))->toBeTrue());\n",
        ], self::HELPER, 'tests/Fixtures/lang/en/messages.php runs top-level code, so the tests it reaches are not known (it uses runmaintenance() from tests/Support/Maintenance.php)'];
        yield 'a dataset in a nested directory' => [
            ['tests/Feature/Datasets/jobs.php' => "<?php\ndataset('jobs', fn () => [runMaintenance()]);\n", 'tests/Feature/MaintenanceTest.php' => "<?php\nit('runs', fn () => true);\n"],
            self::HELPER,
            'tests/Feature/Datasets/jobs.php runs top-level code, so the tests it reaches are not known (it uses runmaintenance() from tests/Support/Maintenance.php)',
        ];
    }

    /**
     * Code at the top of a file runs wherever the file is loaded: in a test that includes it, in
     * a child process, through a directory loader, or in a Pest boot file. The scan cannot list
     * those places, so such a file keeps the veto.
     *
     * @param  array<string, string>  $sources
     * @param  non-empty-string  $why
     */
    #[Test]
    #[DataProvider('filesWithTopLevelCode')]
    public function a_file_with_top_level_code_keeps_the_veto(array $sources, string $helper, string $why): void
    {
        $selection = $this->select($sources, $helper);

        $this->assertFalse($selection['determinable']);
        $this->assertStringEndsWith($why, $selection['reasons'][0]);
    }

    #[Test]
    public function a_helper_with_a_top_level_constant_is_followed(): void
    {
        $helper = str_replace("\nfunction runMaintenance", "\nconst MAINTENANCE_COMMAND = 'demo:maintain';\n\nfunction runMaintenance", self::HELPER);

        $selection = $this->select([
            'tests/Feature/MaintenanceTest.php' => "<?php\nrequire_once __DIR__ . '/../Support/Maintenance.php';\nit('runs maintenance', fn () => runMaintenance());\n",
        ], $helper);

        $this->assertTrue($selection['determinable']);
        $this->assertSame(['tests/Feature/MaintenanceTest.php'], $selection['tests']);
    }

    /** @return Iterator<string, array{array<string, string>, string, string}> */
    public static function unmappedReasons(): Iterator
    {
        yield 'top-level code in the helper' => [
            ['tests/Feature/MaintenanceTest.php' => "<?php\nit('runs', fn () => runMaintenance());\n"],
            self::HELPER . "\nbeforeEach(fn () => null);\n",
            'tests/Support/Maintenance.php runs top-level code, so the tests it reaches are not known',
        ];
        yield 'a caller that declares nothing' => [
            ['tests/Datasets/Maintenance.php' => "<?php\ndataset('maintained', fn () => [runMaintenance()]);\n"],
            self::HELPER,
            'tests/Datasets/Maintenance.php runs top-level code, so the tests it reaches are not known (it uses runmaintenance() from tests/Support/Maintenance.php)',
        ];
        yield 'no caller' => [
            ['tests/Feature/OtherTest.php' => "<?php\nit('runs', fn () => true);\n"],
            self::HELPER,
            'nothing is seen to use or call tests/Support/Maintenance.php',
        ];
    }

    /** @param  array<string, string>  $sources */
    #[Test]
    #[DataProvider('unmappedReasons')]
    public function the_reason_names_what_stops_the_mapping(array $sources, string $helper, string $why): void
    {
        $selection = $this->select($sources, $helper);

        $this->assertFalse($selection['determinable']);
        $this->assertSame(['tests referencing "' . self::ENTRY . '" live only in non-test support files — cannot map them to runnable tests: ' . $why], $selection['reasons']);
    }

    /** A `match` arm condition can be the callable: the subject equals it when the arm runs. */
    #[Test]
    public function a_script_that_compares_the_function_name_keeps_the_veto(): void
    {
        $selection = $this->select([
            'tests/Support/worker.php' => "<?php\n\$job = (string) getenv('JOB');\nmatch (\$job) { 'runMaintenance' => \$job(), default => null };\n",
            'tests/Feature/MaintenanceTest.php' => "<?php\nit('runs maintenance', fn () => runMaintenance());\n",
        ]);

        $this->assertFalse($selection['determinable']);
        $this->assertStringEndsWith('tests/Support/worker.php runs top-level code, so the tests it reaches are not known (it uses runmaintenance() from tests/Support/Maintenance.php)', $selection['reasons'][0]);
    }

    /** Pest loads every test file into one process, so an included file's code reaches tests that do not name it. */
    #[Test]
    public function a_file_a_test_includes_keeps_the_veto(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nexpect()->extend('toBeMaintained', fn () => \$this->toBeTrue());\n", 'tests/Support/expectations.php');
        $index->addSource("<?php\nrequire_once __DIR__ . '/../Support/expectations.php';\nit('is maintained', fn () => expect(true)->toBeMaintained());\n", 'tests/Feature/FirstTest.php');

        $this->assertNull($index->runnableUsersOf(['tests/Support/expectations.php']));
        $this->assertSame('tests/Support/expectations.php runs top-level code, so the tests it reaches are not known', $index->whySupportUnmapped(['tests/Support/expectations.php']));
    }

    #[Test]
    public function a_constant_the_reader_scan_cannot_see_keeps_the_veto(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nconst DefaultTimeout = 5;\n\nfunction runMaintenance(): void\n{\n}\n", 'tests/Support/Maintenance.php');
        $index->addSource("<?php\nit('runs', fn () => runMaintenance());\n", 'tests/Feature/CallTest.php');
        $index->addSource("<?php\nit('waits', fn () => expect(DefaultTimeout)->toBe(5));\n", 'tests/Feature/TimeoutTest.php');

        $this->assertNull($index->runnableUsersOf(['tests/Support/Maintenance.php']));
    }

    #[Test]
    public function a_constant_built_with_new_keeps_the_veto(): void
    {
        $selection = $this->select([
            'tests/Feature/MaintenanceTest.php' => "<?php\nit('runs maintenance', fn () => runMaintenance());\n",
        ], str_replace("\nfunction", "\nconst STATE = new ArrayObject();\n\nfunction", self::HELPER));

        $this->assertFalse($selection['determinable']);
    }

    #[Test]
    public function a_test_that_loads_the_helper_for_a_function_of_its_sibling_uses_it(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource(str_replace('<?php', "<?php\n\nrequire_once __DIR__ . '/Shared.php';", self::HELPER), 'tests/Support/Maintenance.php');
        $index->addSource("<?php\nfunction shared(): int { return 1; }\n", 'tests/Support/Shared.php');
        $index->addSource("<?php\nrequire_once __DIR__ . '/../Support/Maintenance.php';\nit('shares', fn () => expect(shared())->toBe(1));\n", 'tests/Feature/SharedTest.php');
        $index->addSource("<?php\nit('runs', fn () => true);\n", 'tests/Feature/OtherTest.php');

        $this->assertSame(['tests/Feature/SharedTest.php'], $index->runnableUsersOf(['tests/Support/Maintenance.php'], includesChanged: true));
        $this->assertSame(['tests/Feature/SharedTest.php'], $index->runnableUsersOf(['tests/Support/Maintenance.php']));
    }

    /**
     * A test that loads the helper runs its load-time code, though it calls none of its functions: a
     * constant that cannot be evaluated, or a function the sibling declares as well, stops it.
     */
    #[Test]
    public function a_test_that_loads_the_helper_through_another_support_file_uses_it(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource(self::HELPER, 'tests/Support/Maintenance.php');
        $index->addSource("<?php\n\nrequire_once __DIR__ . '/Maintenance.php';\n\nfunction loaded(): bool { return true; }\n", 'tests/Support/Loader.php');
        $index->addSource("<?php\nrequire_once __DIR__ . '/../Support/Loader.php';\nit('runs', fn () => true);\n", 'tests/Feature/LoadsTest.php');
        $index->addSource("<?php\nit('runs', fn () => true);\n", 'tests/Feature/OtherTest.php');

        $this->assertSame(['tests/Feature/LoadsTest.php'], $index->runnableUsersOf(['tests/Support/Maintenance.php']));
    }

    /**
     * A test that loads a helper does not use the helper's other callers. Those depend on the test
     * only through its include, so only a change to that include reaches them.
     */
    #[Test]
    public function a_changed_test_reaches_the_callers_of_what_it_includes_only_when_its_includes_changed(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource(self::HELPER, 'tests/Support/Maintenance.php');
        $index->addSource(self::WORKER, 'tests/Support/worker.php');
        $index->addSource("<?php\nrequire_once __DIR__ . '/../Support/Maintenance.php';\nit('runs maintenance', fn () => runMaintenance());\n", 'tests/Feature/MaintenanceTest.php');

        $this->assertSame([], $index->runnableUsersOf(['tests/Feature/MaintenanceTest.php']));
        $this->assertNull($index->runnableUsersOf(['tests/Feature/MaintenanceTest.php'], includesChanged: true));
    }

    #[Test]
    public function a_new_test_reaches_another_test_only_through_load_time_code_or_a_name_declared_twice(): void
    {
        $test = "<?php\nrequire_once __DIR__ . '/../Support/Maintenance.php';\nit('runs maintenance', fn () => runMaintenance());\n";
        $index = new TestReferenceIndex();
        $index->addSource(self::HELPER, 'tests/Support/Maintenance.php');
        $index->addSource(self::WORKER, 'tests/Support/worker.php');
        $index->addSource($test, 'tests/Feature/MaintenanceTest.php');
        $index->addSource($test, 'tests/Feature/LoadsMaintenanceTest.php');

        $this->assertSame([], $index->runnableUsersOf(['tests/Feature/MaintenanceTest.php'], includesChanged: true, added: ['tests/Feature/MaintenanceTest.php']));

        $probes = new TestReferenceIndex();
        $probes->addSource(self::HELPER, 'tests/Support/Maintenance.php');
        $probes->addSource($test, 'tests/Feature/MaintenanceTest.php');
        $probes->addSource("<?php\nit('has no maintenance yet', fn () => expect(function_exists('runMaintenance'))->toBeFalse());\n", 'tests/Feature/ProbeTest.php');

        $this->assertSame(['tests/Feature/MaintenanceTest.php', 'tests/Feature/ProbeTest.php'], $probes->runnableUsersOf(['tests/Feature/MaintenanceTest.php'], includesChanged: true, added: ['tests/Feature/MaintenanceTest.php']));

        $twice = new TestReferenceIndex();
        $twice->addSource(self::HELPER, 'tests/Support/Maintenance.php');
        $twice->addSource("<?php\nif (! function_exists('runMaintenance')) {\n    function runMaintenance(): void {}\n}\n", 'tests/Support/Fallback.php');
        $twice->addSource($test, 'tests/Feature/MaintenanceTest.php');

        $this->assertNull($twice->runnableUsersOf(['tests/Feature/MaintenanceTest.php'], includesChanged: true, added: ['tests/Feature/MaintenanceTest.php']));

        $constant = new TestReferenceIndex();
        $constant->addSource(str_replace("\nfunction", "\nconst TIMEOUT = 5;\n\nfunction", self::HELPER), 'tests/Support/Maintenance.php');
        $constant->addSource("<?php\nconst TIMEOUT = 10;\n", 'tests/Support/Timeouts.php');
        $constant->addSource($test, 'tests/Feature/MaintenanceTest.php');

        $this->assertNull($constant->runnableUsersOf(['tests/Feature/MaintenanceTest.php'], includesChanged: true, added: ['tests/Feature/MaintenanceTest.php']));

        $both = new TestReferenceIndex();
        $both->addSource(self::HELPER, 'tests/Support/Maintenance.php');
        $both->addSource($test, 'tests/Feature/MaintenanceTest.php');
        $both->addSource($test, 'tests/Feature/SecondMaintenanceTest.php');
        $both->addSource("<?php\nit('has no maintenance yet', fn () => expect(function_exists('runMaintenance'))->toBeFalse());\n", 'tests/Feature/ProbeTest.php');

        $this->assertContains('tests/Feature/ProbeTest.php', $both->runnableUsersOf(['tests/Feature/MaintenanceTest.php'], includesChanged: true, added: ['tests/Feature/MaintenanceTest.php', 'tests/Feature/SecondMaintenanceTest.php']) ?? []);

        $plain = new TestReferenceIndex();
        $plain->addSource(self::HELPER, 'tests/Support/Maintenance.php');
        $plain->addSource($test, 'tests/Feature/MaintenanceTest.php');
        $plain->addSource("<?php\nrequire __DIR__ . '/../Support/Maintenance.php';\nit('runs', fn () => runMaintenance());\n", 'tests/Feature/PlainTest.php');

        $this->assertNull($plain->runnableUsersOf(['tests/Feature/MaintenanceTest.php'], includesChanged: true, added: ['tests/Feature/MaintenanceTest.php']));

        $runsCode = new TestReferenceIndex();
        $runsCode->addSource(self::HELPER . "\nputenv('MODE=test');\n", 'tests/Support/Maintenance.php');
        $runsCode->addSource($test, 'tests/Feature/MaintenanceTest.php');

        $this->assertNull($runsCode->runnableUsersOf(['tests/Feature/MaintenanceTest.php'], includesChanged: true, added: ['tests/Feature/MaintenanceTest.php']));
    }

    /** Pest runs every test in one process, so code an included file runs on load reaches them all. */
    #[Test]
    public function a_changed_include_of_a_file_that_runs_code_keeps_the_veto(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nputenv('MODE=test');\n", 'tests/Support/boot.php');
        $index->addSource("<?php\nrequire_once __DIR__ . '/../Support/boot.php';\nit('runs', fn () => true);\n", 'tests/Feature/BootTest.php');

        $this->assertSame([], $index->runnableUsersOf(['tests/Feature/BootTest.php']));
        $this->assertNull($index->runnableUsersOf(['tests/Feature/BootTest.php'], includesChanged: true));
    }

    /** PHP keywords are case-insensitive. */
    #[Test]
    public function a_changed_include_in_capitals_of_a_file_that_runs_code_keeps_the_veto(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nputenv('MODE=test');\n", 'tests/Support/boot.php');
        $index->addSource("<?php\nREQUIRE_ONCE __DIR__ . '/../Support/boot.php';\nit('runs', fn () => true);\n", 'tests/Feature/BootTest.php');

        $this->assertNull($index->runnableUsersOf(['tests/Feature/BootTest.php'], includesChanged: true));
    }

    /**
     * A test that loads a migration to run it: the migration returns an anonymous class and puts no
     * name into the process, so the include reaches no other test.
     *
     * @return Iterator<string, array{0: string, 1: bool}>
     */
    public static function includedMigrations(): Iterator
    {
        yield 'an anonymous migration' => ["<?php\nuse Illuminate\\Database\\Migrations\\Migration;\n\nreturn new class extends Migration\n{\n    public function up(): void {}\n};\n", true];
        yield 'a migration that declares a function' => ["<?php\nfunction slugColumn(): string { return 'slug'; }\n\nreturn new class extends Illuminate\\Database\\Migrations\\Migration {};\n", false];
        yield 'a named migration class' => ["<?php\nclass AddSlugToPosts extends Illuminate\\Database\\Migrations\\Migration {}\n\nreturn new AddSlugToPosts();\n", false];
        yield 'an anonymous class with a constructor' => ["<?php\nreturn new class extends Illuminate\\Database\\Migrations\\Migration\n{\n    public function __construct() { putenv('MODE=test'); }\n};\n", false];
        yield 'an app parent class, which can declare a constructor' => ["<?php\nreturn new class extends App\\Database\\BaseMigration {};\n", false];
        yield 'a trait, which can declare a constructor' => ["<?php\nuse Illuminate\\Database\\Migrations\\Migration;\n\nreturn new class extends Migration\n{\n    use App\\Concerns\\PreparesSchema;\n};\n", false];
        yield 'no parent class' => ["<?php\nreturn new class\n{\n    public function up(): void {}\n};\n", true];
        yield 'code beside the return' => ["<?php\nputenv('MODE=test');\n\nreturn new class extends Illuminate\\Database\\Migrations\\Migration {};\n", false];
    }

    #[Test]
    #[DataProvider('includedMigrations')]
    public function a_new_test_that_loads_a_migration_by_base_path_reaches_another_test_only_when_the_migration_adds_a_name(string $migration, bool $inert): void
    {
        $root = sys_get_temp_dir() . '/richter-inert-include-' . bin2hex(random_bytes(6));
        mkdir("{$root}/database/migrations", recursive: true);
        file_put_contents("{$root}/database/migrations/2026_01_01_000000_add_slug_to_posts.php", $migration);
        $test = "<?php\nit('adds the column', function () {\n    \$migration = require base_path('database/migrations/2026_01_01_000000_add_slug_to_posts.php');\n    \$migration->up();\n});\n";

        try {
            $index = new TestReferenceIndex(projectRoot: $root);
            $index->addSource($test, 'tests/Feature/SlugTest.php');

            $users = $index->runnableUsersOf(['tests/Feature/SlugTest.php'], includesChanged: true, added: ['tests/Feature/SlugTest.php']);

            $inert ? $this->assertSame([], $users) : $this->assertNull($users);
        } finally {
            File::delete("{$root}/database/migrations/2026_01_01_000000_add_slug_to_posts.php");
            rmdir("{$root}/database/migrations");
            rmdir("{$root}/database");
            rmdir($root);
        }
    }

    /** The migration is not on disk, so what it loads is not known. */
    #[Test]
    public function a_new_test_that_loads_a_missing_file_by_base_path_keeps_the_veto(): void
    {
        $index = new TestReferenceIndex(projectRoot: sys_get_temp_dir() . '/richter-no-such-project');
        $index->addSource("<?php\nit('adds the column', function () {\n    require base_path('database/migrations/2026_01_01_000000_add_slug_to_posts.php');\n});\n", 'tests/Feature/SlugTest.php');

        $this->assertNull($index->runnableUsersOf(['tests/Feature/SlugTest.php'], includesChanged: true, added: ['tests/Feature/SlugTest.php']));
    }

    /** An include by a path that is not a literal can load a file that runs code for every test. */
    #[Test]
    public function a_changed_include_by_a_computed_path_keeps_the_veto(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nrequire_once base_path('tests/Support/boot.php');\nit('runs', fn () => true);\n", 'tests/Feature/BootTest.php');

        $this->assertSame([], $index->runnableUsersOf(['tests/Feature/BootTest.php']));
        $this->assertNull($index->runnableUsersOf(['tests/Feature/BootTest.php'], includesChanged: true));
    }

    #[Test]
    public function a_test_that_reads_a_constant_of_the_helper_uses_it(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nconst MAINTENANCE_COMMAND = 'demo:maintain';\n\nfunction runMaintenance(): void\n{\n}\n", 'tests/Support/Maintenance.php');
        $index->addSource("<?php\nit('names the command', fn () => expect(MAINTENANCE_COMMAND)->toBe('demo:maintain'));\n", 'tests/Feature/CommandTest.php');
        $index->addSource("<?php\nit('runs', fn () => expect(Foo::MAINTENANCE_COMMAND)->toBeString());\n", 'tests/Feature/OtherTest.php');

        $this->assertSame(['tests/Feature/CommandTest.php'], $index->runnableUsersOf(['tests/Support/Maintenance.php']));
    }

    /** @return Iterator<string, array{array<string, string>, bool}> */
    public static function includesOfTheHelper(): Iterator
    {
        $declares = "<?php\nconst SHARED = 1;\nfunction shared(): int { return SHARED; }\n";

        yield 'a sibling that only declares' => [['tests/Support/Shared.php' => $declares], true];
        yield 'two siblings that include each other' => [['tests/Support/Shared.php' => str_replace('<?php', "<?php\nrequire_once __DIR__ . '/Maintenance.php';", $declares)], true];
        yield 'a sibling with a strict types declaration' => [['tests/Support/Shared.php' => str_replace('<?php', '<?php declare(strict_types=1);', $declares)], true];
        yield 'a sibling with top-level code' => [['tests/Support/Shared.php' => $declares . "beforeEach(fn () => null);\n"], false];
        yield 'a sibling with code in a declare block' => [['tests/Support/Shared.php' => $declares . "declare(ticks=1) {\n    putenv('MODE=test');\n}\n"], false];
        yield 'a sibling that includes one with top-level code' => [[
            'tests/Support/Shared.php' => str_replace('<?php', "<?php\nrequire_once __DIR__ . '/../Fixtures/boot.php';", $declares),
            'tests/Fixtures/boot.php' => "<?php\nputenv('MODE=test');\n",
        ], false];
        yield 'a sibling that declares an enum' => [['tests/Support/Shared.php' => "<?php\nenum Status\n{\n    case Done;\n}\n"], false];
        yield 'a sibling the suite does not hold' => [[], false];
    }

    /** @param  array<string, string>  $siblings */
    #[Test]
    #[DataProvider('includesOfTheHelper')]
    public function a_helper_that_includes_a_sibling_is_followed_only_when_the_sibling_runs_no_code(array $siblings, bool $followed): void
    {
        $helper = str_replace('<?php', "<?php\n\nrequire_once __DIR__ . '/Shared.php';", self::HELPER);

        $selection = $this->select([
            ...$siblings,
            'tests/Feature/MaintenanceTest.php' => "<?php\nrequire_once __DIR__ . '/../Support/Maintenance.php';\nit('runs maintenance', fn () => runMaintenance());\n",
        ], $helper);

        $this->assertSame($followed, $selection['determinable']);

        if ($followed) {
            $this->assertSame(['tests/Feature/MaintenanceTest.php'], $selection['tests']);
        } else {
            $this->assertStringContainsString('tests/Support/Maintenance.php includes tests/', $selection['reasons'][0]);
        }
    }

    /** @return Iterator<string, array{array<string, string>, bool}> */
    public static function constantReads(): Iterator
    {
        $helper = str_replace('<?php', "<?php\n\nrequire_once __DIR__ . '/Shared.php';", self::HELPER);

        yield 'a named argument' => [[
            'tests/Support/Maintenance.php' => str_replace("\nfunction", "\nconst MAINTENANCE_COMMAND = 'demo:maintain';\n\nfunction", self::HELPER),
            'tests/Feature/CommandTest.php' => "<?php\nit('runs', fn () => Illuminate\\Support\\Facades\\Artisan::call(command:MAINTENANCE_COMMAND));\n",
        ], false];
        yield 'a read right after an arrow' => [[
            'tests/Support/Maintenance.php' => str_replace("\nfunction", "\nconst MAINTENANCE_COMMAND = 'demo:maintain';\n\nfunction", self::HELPER),
            'tests/Feature/CommandTest.php' => "<?php\nit('names the command', fn () =>MAINTENANCE_COMMAND);\n",
        ], false];
        yield 'a constant of a sibling that declares no function' => [[
            'tests/Support/Maintenance.php' => $helper,
            'tests/Support/Shared.php' => "<?php\nconst MAINTENANCE_COMMAND = 'demo:maintain';\n",
            'tests/Feature/CommandTest.php' => "<?php\nrequire_once __DIR__ . '/../Support/Maintenance.php';\nit('names the command', fn () => expect(MAINTENANCE_COMMAND)->toBeString());\n",
        ], true];
    }

    /**
     * A constant of the sibling is reached only when the helper's include lines changed.
     *
     * @param  array<string, string>  $sources
     */
    #[Test]
    #[DataProvider('constantReads')]
    public function a_test_that_reads_a_constant_is_selected(array $sources, bool $includesChanged): void
    {
        $index = new TestReferenceIndex();

        foreach ([...$sources, 'tests/Feature/OtherTest.php' => "<?php\nit('runs', fn () => true);\n"] as $file => $source) {
            $index->addSource($source, $file);
        }

        $this->assertSame(['tests/Feature/CommandTest.php'], $index->runnableUsersOf(['tests/Support/Maintenance.php'], $includesChanged));
    }

    #[Test]
    public function a_constant_that_shares_the_function_name_is_no_call(): void
    {
        $selection = $this->select([
            'tests/Support/worker.php' => "<?php\nconst RUNMAINTENANCE = true;\nif (RUNMAINTENANCE) {\n    echo 1;\n}\n",
            'tests/Feature/MaintenanceTest.php' => "<?php\nit('runs maintenance', fn () => runMaintenance());\n",
        ]);

        $this->assertTrue($selection['determinable']);
        $this->assertSame(['tests/Feature/MaintenanceTest.php'], $selection['tests']);
    }

    /** @return Iterator<string, array{string}> */
    public static function includesOfAnotherFile(): Iterator
    {
        yield 'a path with no leading slash' => ["__DIR__ . 'Shared.php'"];
        yield 'a path that leaves the project' => ["__DIR__ . '/../../../tests/Support/Shared.php'"];
    }

    /** PHP loads a file other than `tests/Support/Shared.php` here, so the declarations there say nothing about it. */
    #[Test]
    #[DataProvider('includesOfAnotherFile')]
    public function an_include_of_another_file_keeps_the_veto(string $path): void
    {
        $selection = $this->select([
            'tests/Support/Shared.php' => "<?php\nfunction shared(): int { return 1; }\n",
            'tests/Feature/MaintenanceTest.php' => "<?php\nit('runs maintenance', fn () => runMaintenance());\n",
        ], str_replace('<?php', "<?php\n\nrequire_once {$path};", self::HELPER));

        $this->assertFalse($selection['determinable']);
    }

    /** @return Iterator<string, array{string, array<string, string>, non-empty-string}> */
    public static function classFilesThatRunCode(): Iterator
    {
        yield 'top-level code' => ["<?php\nnamespace Tests\\Support;\nclass Boot {}\nrunMaintenance();\n", [], 'tests/Support/Boot.php runs top-level code, so the tests it reaches are not known'];
        yield 'an include of a file with top-level code' => [
            "<?php\nnamespace Tests\\Support;\nrequire_once __DIR__ . '/boot.php';\nclass Boot {}\n",
            ['tests/Support/boot.php' => "<?php\nrunMaintenance();\n"],
            'tests/Support/Boot.php includes tests/Support/boot.php, which runs top-level code, declares an enum or interface, or is not in the test suite',
        ];
        yield 'a file that does not parse' => ["<?php\nnamespace Tests\\Support;\nclass Boot {\nrunMaintenance();\n", [], 'tests/Support/Boot.php does not parse'];
    }

    /**
     * A test that loads the class file runs its code without using the class, so the users of the
     * class are not all the tests the code reaches.
     *
     * @param  array<string, string>  $siblings
     * @param  non-empty-string  $why
     */
    #[Test]
    #[DataProvider('classFilesThatRunCode')]
    public function a_class_file_that_runs_code_keeps_the_veto(string $classFile, array $siblings, string $why): void
    {
        $index = new TestReferenceIndex();
        $index->addSource($classFile, 'tests/Support/Boot.php');

        foreach ([...$siblings, 'tests/Feature/LoadsTest.php' => "<?php\nrequire_once __DIR__ . '/../Support/Boot.php';\nit('loads', fn () => true);\n"] as $file => $source) {
            $index->addSource($source, $file);
        }

        $this->assertNull($index->runnableUsersOf(['tests/Support/Boot.php']));
        $this->assertStringStartsWith($why, $index->whySupportUnmapped(['tests/Support/Boot.php']));
    }

    #[Test]
    public function a_class_file_that_only_declares_is_followed(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nnamespace Tests\\Support;\nrequire_once __DIR__ . '/Shared.php';\nclass Boot {}\n", 'tests/Support/Boot.php');
        $index->addSource("<?php\nfunction shared(): int { return 1; }\n", 'tests/Support/Shared.php');
        $index->addSource("<?php\nuse Tests\\Support\\Boot;\nit('boots', fn () => new Boot());\n", 'tests/Feature/BootTest.php');

        $this->assertSame(['tests/Feature/BootTest.php'], $index->runnableUsersOf(['tests/Support/Boot.php']));
    }

    #[Test]
    public function a_function_wrapped_in_a_function_exists_guard_is_followed(): void
    {
        $helper = "<?php\nuse Illuminate\\Support\\Facades\\Artisan;\n\nif (! function_exists('runMaintenance')) {\n    function runMaintenance(): void\n    {\n        Artisan::call('demo:maintain');\n    }\n}\n";

        $selection = $this->select([
            'tests/Pest.php' => "<?php\nrequire_once __DIR__ . '/Support/Maintenance.php';\n",
            'tests/Feature/MaintenanceTest.php' => "<?php\nit('runs maintenance', fn () => runMaintenance());\n",
        ], $helper);

        $this->assertTrue($selection['determinable']);
        $this->assertSame(['tests/Feature/MaintenanceTest.php'], $selection['tests']);
    }
}
