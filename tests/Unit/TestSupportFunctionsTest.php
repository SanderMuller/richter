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
        $this->assertSame(['tests referencing "' . self::ENTRY . '" live only in non-test support files — cannot map them to runnable tests: tests/Datasets/Maintenance.php runs top-level code, and Pest, Composer or PHPUnit loads it for every test (it uses runmaintenance() from tests/Support/Maintenance.php)'], $selection['reasons']);
    }

    private const string WORKER = "<?php\nrequire __DIR__ . '/../../vendor/autoload.php';\nrunMaintenance();\n";

    private const string STARTS_WORKER = "<?php\nuse Symfony\\Component\\Process\\Process;\nit('runs the worker', fn () => (new Process(['php', base_path('tests/Support/worker.php')]))->mustRun());\n";

    /** @return Iterator<string, array{array<string, string>, string, list<string>|string}> */
    public static function filesWithTopLevelCode(): Iterator
    {
        $loads = "<?php\nrequire_once __DIR__ . '/../Support/Maintenance.php';\nit('runs maintenance', fn () => runMaintenance());\n";

        yield 'a helper a test includes' => [['tests/Feature/MaintenanceTest.php' => $loads], self::HELPER . "\nArtisan::call('demo:maintain');\n", 'tests/Support/Maintenance.php runs top-level code, and tests/Feature/MaintenanceTest.php includes it in the test process'];
        yield 'a script a test runs by a command line' => [
            ['tests/Support/worker.php' => self::WORKER, 'tests/Feature/WorkerTest.php' => "<?php\nit('runs the worker', fn () => exec('php tests/Support/worker.php --once'));\n"],
            self::HELPER,
            ['tests/Feature/WorkerTest.php'],
        ];
        yield 'a script beside a name built from parts' => [[
            'tests/Support/worker.php' => self::WORKER,
            'tests/Feature/WorkerTest.php' => self::STARTS_WORKER,
            'tests/Feature/JobsTest.php' => "<?php\nit('runs a job', fn (string \$kind) => exec('php tests/Support/' . \$kind . '-job.php'));\n",
        ], self::HELPER, 'tests/Support/worker.php runs top-level code, and tests/Feature/JobsTest.php builds a PHP file name from parts'];
        yield 'a script beside an include in an arrow function' => [[
            'tests/Support/worker.php' => self::WORKER,
            'tests/Feature/WorkerTest.php' => self::STARTS_WORKER,
            'tests/Feature/LoadTest.php' => "<?php\nit('loads', fn () => array_map(fn (\$file) => require \$file, []));\n",
        ], self::HELPER, 'tests/Support/worker.php runs top-level code, and tests/Feature/LoadTest.php includes a file by a computed path'];
        yield 'a script beside a silenced include' => [[
            'tests/Support/worker.php' => self::WORKER,
            'tests/Feature/WorkerTest.php' => self::STARTS_WORKER,
            'tests/Feature/LoadTest.php' => "<?php\nit('loads', function (string \$file) { @include \$file; });\n",
        ], self::HELPER, 'tests/Support/worker.php runs top-level code, and tests/Feature/LoadTest.php includes a file by a computed path'];
        yield 'a script a test starts' => [
            ['tests/Support/worker.php' => self::WORKER, 'tests/Feature/WorkerTest.php' => self::STARTS_WORKER],
            self::HELPER,
            ['tests/Feature/WorkerTest.php'],
        ];
        yield 'a script a helper starts' => [[
            'tests/Support/worker.php' => self::WORKER,
            'tests/Support/Workers.php' => "<?php\nfunction workerPath(): string\n{\n    return __DIR__ . '/worker.php';\n}\n",
            'tests/Feature/WorkerTest.php' => "<?php\nit('runs the worker', fn () => exec('php ' . workerPath()));\n",
        ], self::HELPER, ['tests/Feature/WorkerTest.php']];
        yield 'a script nothing names' => [['tests/Support/worker.php' => self::WORKER], self::HELPER, 'tests/Support/worker.php runs top-level code, and no file names its path'];
        yield 'a script beside an include by a computed path' => [[
            'tests/Support/worker.php' => self::WORKER,
            'tests/Feature/WorkerTest.php' => self::STARTS_WORKER,
            'tests/Support/Loader.php' => "<?php\nfunction loadAll(): void\n{\n    foreach (glob(__DIR__ . '/*.php') as \$file) {\n        require_once \$file;\n    }\n}\n",
        ], self::HELPER, 'tests/Support/worker.php runs top-level code, and tests/Support/Loader.php includes a file by a computed path'];
        yield 'a script beside an include of a migration' => [[
            'tests/Support/worker.php' => self::WORKER,
            'tests/Feature/WorkerTest.php' => self::STARTS_WORKER,
            'tests/Feature/MigrationTest.php' => "<?php\nit('migrates', function () {\n    \$migration = require database_path('migrations/' . \$this->file);\n});\n",
        ], self::HELPER, ['tests/Feature/WorkerTest.php']];
        yield 'a script beside a test that says include' => [[
            'tests/Support/worker.php' => self::WORKER,
            'tests/Feature/WorkerTest.php' => self::STARTS_WORKER,
            'tests/Feature/ListTest.php' => "<?php\nit('lists the rows the filters include', function () {\n    \$rows = [];\n});\n",
        ], self::HELPER, ['tests/Feature/WorkerTest.php']];
        yield 'a dataset in a nested directory' => [
            ['tests/Feature/Datasets/jobs.php' => "<?php\ndataset('jobs', fn () => [runMaintenance()]);\n", 'tests/Feature/MaintenanceTest.php' => "<?php\nit('runs', fn () => true);\n"],
            self::HELPER,
            'tests/Feature/Datasets/jobs.php runs top-level code, and Pest, Composer or PHPUnit loads it for every test',
        ];
        yield 'a helper loaded by a Pest boot file' => [
            ['tests/Helpers.php' => "<?php\nArtisan::call('demo:maintain');\n", 'tests/Feature/MaintenanceTest.php' => "<?php\nit('runs', fn () => true);\n"],
            str_replace("Artisan::call('demo:maintain')", 'true', self::HELPER),
            'tests/Helpers.php runs top-level code, and Pest, Composer or PHPUnit loads it for every test',
        ];
    }

    /**
     * Code at the top of a file runs where the file is loaded: in a test that includes it, or in a
     * child process that a test starts by its path. Either names the file.
     *
     * @param  array<string, string>  $sources
     * @param  list<string>|string  $expected  the selected tests, or the reason the selection is not determinable
     */
    #[Test]
    #[DataProvider('filesWithTopLevelCode')]
    public function files_with_top_level_code_select_the_files_that_name_their_path(array $sources, string $helper, array|string $expected): void
    {
        $selection = $this->select($sources, $helper);

        if (is_string($expected)) {
            $this->assertFalse($selection['determinable']);
            $this->assertStringContainsString($expected, $selection['reasons'][0]);
        } else {
            $this->assertSame([], $selection['reasons']);
            $this->assertSame($expected, $selection['tests']);
        }
    }

    #[Test]
    public function a_script_loaded_for_every_test_keeps_the_veto(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource(self::HELPER, 'tests/Support/Maintenance.php');
        $index->addSource(self::WORKER, 'tests/Support/worker.php');
        $index->addSource(self::STARTS_WORKER, 'tests/Feature/WorkerTest.php');
        $this->assertSame(['tests/Feature/WorkerTest.php'], $index->runnableUsersOf(['tests/Support/Maintenance.php']));

        $index->loadedForEveryTest(['tests/Support/worker.php']);

        $this->assertNull($index->runnableUsersOf(['tests/Support/Maintenance.php']));
        $this->assertSame('tests/Support/worker.php runs top-level code, and Pest, Composer or PHPUnit loads it for every test (it uses runmaintenance() from tests/Support/Maintenance.php)', $index->whySupportUnmapped(['tests/Support/Maintenance.php']));
    }

    /** @return Iterator<string, array{string, string}> */
    public static function projectLoaders(): Iterator
    {
        yield 'Composer files' => ['composer.json', '{"autoload-dev": {"files": ["tests/Support/worker.php"]}}'];
        yield 'the PHPUnit bootstrap' => ['phpunit.xml.dist', '<phpunit bootstrap="./tests/Support/worker.php"></phpunit>'];
    }

    #[Test]
    #[DataProvider('projectLoaders')]
    public function the_project_config_names_the_files_loaded_for_every_test(string $config, string $contents): void
    {
        $root = sys_get_temp_dir() . '/richter-loaders-' . bin2hex(random_bytes(6));
        mkdir("{$root}/tests/Support", recursive: true);
        mkdir("{$root}/tests/Feature");
        file_put_contents("{$root}/tests/Support/Maintenance.php", self::HELPER);
        file_put_contents("{$root}/tests/Support/worker.php", self::WORKER);
        file_put_contents("{$root}/tests/Feature/WorkerTest.php", self::STARTS_WORKER);
        file_put_contents("{$root}/{$config}", $contents);

        try {
            $this->assertNull(TestReferenceIndex::fromTests("{$root}/tests", $root)->runnableUsersOf(['tests/Support/Maintenance.php']));

            File::delete("{$root}/{$config}");

            $this->assertSame(['tests/Feature/WorkerTest.php'], TestReferenceIndex::fromTests("{$root}/tests", $root)->runnableUsersOf(['tests/Support/Maintenance.php']));
        } finally {
            File::deleteDirectory($root);
        }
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
            'tests/Support/Maintenance.php runs top-level code, and no file names its path',
        ];
        yield 'a caller that declares nothing' => [
            ['tests/Datasets/Maintenance.php' => "<?php\ndataset('maintained', fn () => [runMaintenance()]);\n"],
            self::HELPER,
            'tests/Datasets/Maintenance.php runs top-level code, and Pest, Composer or PHPUnit loads it for every test (it uses runmaintenance() from tests/Support/Maintenance.php)',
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

    /** @return Iterator<string, array{string, bool}> */
    public static function scriptsThatNameTheFunction(): Iterator
    {
        $match = "<?php\n\$job = (string) getenv('JOB');\n\$result = match (\$job) {\n    'runMaintenance' => 1,\n    default => 0,\n};\n";

        yield 'a match arm condition' => [$match, false];
        yield 'a case condition' => ["<?php\nswitch ((string) getenv('JOB')) {\n    case 'runMaintenance':\n        echo 1;\n}\n", false];
        yield 'a match arm value' => [str_replace("'runMaintenance' => 1", "'nightly' => 'runMaintenance'", $match), true];
        yield 'a condition and a string callable' => [$match . "array_map('runMaintenance', []);\n", true];
        yield 'a condition and a call' => [$match . "runMaintenance();\n", true];
    }

    /** A script with top-level code cannot be mapped to tests, so only a real call from it vetoes. */
    #[Test]
    #[DataProvider('scriptsThatNameTheFunction')]
    public function a_script_that_only_compares_the_function_name_is_no_caller(string $script, bool $vetoed): void
    {
        $selection = $this->select([
            'tests/Support/worker.php' => $script,
            'tests/Feature/MaintenanceTest.php' => "<?php\nit('runs maintenance', fn () => runMaintenance());\n",
        ]);

        $this->assertSame(! $vetoed, $selection['determinable']);

        if ($vetoed) {
            $this->assertStringEndsWith('tests/Support/worker.php runs top-level code, and no file names its path (it uses runmaintenance() from tests/Support/Maintenance.php)', $selection['reasons'][0]);
        } else {
            $this->assertSame(['tests/Feature/MaintenanceTest.php'], $selection['tests']);
        }
    }

    /** Pest loads every test file into one process, so an included file's code reaches tests that do not name it. */
    #[Test]
    public function a_file_a_test_includes_keeps_the_veto(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nexpect()->extend('toBeMaintained', fn () => \$this->toBeTrue());\n", 'tests/Support/expectations.php');
        $index->addSource("<?php\nrequire_once __DIR__ . '/../Support/expectations.php';\nit('is maintained', fn () => expect(true)->toBeMaintained());\n", 'tests/Feature/FirstTest.php');
        $index->addSource("<?php\nit('is maintained too', fn () => expect(true)->toBeMaintained());\n", 'tests/Feature/SecondTest.php');

        $this->assertNull($index->runnableUsersOf(['tests/Support/expectations.php']));
        $this->assertSame('tests/Support/expectations.php runs top-level code, and tests/Feature/FirstTest.php includes it in the test process', $index->whySupportUnmapped(['tests/Support/expectations.php']));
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
        yield 'a sibling with top-level code' => [['tests/Support/Shared.php' => $declares . "beforeEach(fn () => null);\n"], false];
        yield 'a sibling that includes one with top-level code' => [[
            'tests/Support/Shared.php' => str_replace('<?php', "<?php\nrequire_once __DIR__ . '/../Fixtures/boot.php';", $declares),
            'tests/Fixtures/boot.php' => "<?php\nputenv('MODE=test');\n",
        ], false];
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
