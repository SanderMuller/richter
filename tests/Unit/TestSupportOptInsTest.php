<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Illuminate\Contracts\Config\Repository;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Analysis\TestReferenceIndex;
use SanderMuller\Richter\Tests\TestCase;

/**
 * `richter.tests.subprocess_scripts` and `richter.tests.harmless_top_level_paths`: support files
 * with top-level code whose users a project states, so they no longer keep the veto.
 */
final class TestSupportOptInsTest extends TestCase
{
    private const string HELPER = "<?php\nfunction runMaintenance(): void\n{\n}\n";

    private const string WORKER = "<?php\nrequire __DIR__ . '/../../vendor/autoload.php';\nrequire_once __DIR__ . '/Maintenance.php';\nrunMaintenance();\n";

    private const string STARTER = "<?php\nuse Symfony\\Component\\Process\\Process;\nit('runs the worker', fn () => (new Process(['php', base_path('tests/Support/worker.php')]))->mustRun());\n";

    /** @param  array<string, string>  $sources */
    private function index(array $sources): TestReferenceIndex
    {
        $index = new TestReferenceIndex();

        foreach ($sources as $file => $source) {
            $index->addSource($source, $file);
        }

        return $index;
    }

    #[Test]
    public function a_listed_script_is_used_by_the_files_that_start_it(): void
    {
        config()->set('richter.tests.subprocess_scripts', ['tests/Support/*.php']);

        $index = $this->index([
            'tests/Support/Maintenance.php' => self::HELPER,
            'tests/Support/worker.php' => self::WORKER,
            'tests/Feature/WorkerTest.php' => self::STARTER,
            'tests/Feature/CallTest.php' => "<?php\nit('runs', fn () => runMaintenance());\n",
            'tests/Feature/OtherTest.php' => "<?php\nit('runs', fn () => true);\n",
        ]);

        $this->assertSame(['tests/Feature/CallTest.php', 'tests/Feature/WorkerTest.php'], $index->runnableUsersOf(['tests/Support/Maintenance.php']));
        $this->assertSame(['tests/Feature/WorkerTest.php'], $index->runnableUsersOf(['tests/Support/worker.php']));
    }

    #[Test]
    public function an_unlisted_script_keeps_the_veto(): void
    {
        $index = $this->index([
            'tests/Support/Maintenance.php' => self::HELPER,
            'tests/Support/worker.php' => self::WORKER,
            'tests/Feature/WorkerTest.php' => self::STARTER,
        ]);

        $this->assertNull($index->runnableUsersOf(['tests/Support/Maintenance.php']));
    }

    /** The project states that no test starts it. */
    #[Test]
    public function a_script_listed_by_path_that_no_file_names_has_no_users(): void
    {
        config()->set('richter.tests.subprocess_scripts', ['tests/Support/worker.php']);

        $index = $this->index([
            'tests/Support/Maintenance.php' => self::HELPER,
            'tests/Support/worker.php' => self::WORKER,
            'tests/Feature/CallTest.php' => "<?php\nit('runs', fn () => runMaintenance());\n",
            'tests/Feature/OtherTest.php' => "<?php\nit('runs', fn () => true);\n",
        ]);

        $this->assertSame([], $index->runnableUsersOf(['tests/Support/worker.php']));
        $this->assertSame(['tests/Feature/CallTest.php'], $index->runnableUsersOf(['tests/Support/Maintenance.php']));
    }

    /** The name scan cannot read a file name with a space, so a starter that names it is not seen. */
    #[Test]
    public function a_script_listed_by_a_path_the_name_scan_cannot_read_keeps_the_veto(): void
    {
        config()->set('richter.tests.subprocess_scripts', ['tests/Support/queue worker.php']);

        $index = $this->index([
            'tests/Support/Maintenance.php' => self::HELPER,
            'tests/Support/queue worker.php' => self::WORKER,
            'tests/Feature/WorkerTest.php' => "<?php\nit('runs the worker', fn () => exec('php \"tests/Support/queue worker.php\"'));\n",
        ]);

        $this->assertNull($index->runnableUsersOf(['tests/Support/Maintenance.php']));
    }

    /** A wildcard entry can match a script whose starter builds its name at runtime. */
    #[Test]
    public function a_script_only_a_wildcard_lists_that_no_file_names_keeps_the_veto(): void
    {
        config()->set('richter.tests.subprocess_scripts', ['tests/Support/*-worker.php']);

        $index = $this->index([
            'tests/Support/Maintenance.php' => self::HELPER,
            'tests/Support/queue-worker.php' => self::WORKER,
            'tests/Feature/WorkerTest.php' => "<?php\nit('runs the worker', fn () => exec('php ' . base_path('tests/Support/' . 'queue') . '-worker.php'));\n",
        ]);

        $this->assertNull($index->runnableUsersOf(['tests/Support/Maintenance.php']));
        $this->assertStringStartsWith('tests/Support/queue-worker.php is a subprocess script that only a wildcard entry lists', $index->whySupportUnmapped(['tests/Support/Maintenance.php']));
    }

    #[Test]
    public function a_listed_script_that_includes_by_a_computed_path_is_followed(): void
    {
        config()->set('richter.tests.subprocess_scripts', ['tests/Support/worker.php']);

        $index = $this->index([
            'tests/Support/Maintenance.php' => self::HELPER,
            'tests/Support/worker.php' => self::WORKER . "\$app = require __DIR__ . '/../../bootstrap/app.php';\nrequire __DIR__ . '/' . getenv('EXTRA');\n",
            'tests/Feature/WorkerTest.php' => self::STARTER,
        ]);

        $this->assertSame(['tests/Feature/WorkerTest.php'], $index->runnableUsersOf(['tests/Support/Maintenance.php']));
    }

    /** The starter is followed like any other user: one with top-level code of its own keeps the veto. */
    #[Test]
    public function a_script_started_from_a_file_with_top_level_code_keeps_the_veto(): void
    {
        config()->set('richter.tests.subprocess_scripts', ['tests/Support/worker.php']);

        $index = $this->index([
            'tests/Support/Maintenance.php' => self::HELPER,
            'tests/Support/worker.php' => self::WORKER,
            'tests/Support/Starter.php' => "<?php\nputenv('MODE=parallel');\nfunction startWorker(): void { exec('php tests/Support/worker.php'); }\n",
            'tests/Feature/WorkerTest.php' => "<?php\nit('starts', fn () => startWorker());\n",
        ]);

        $this->assertNull($index->runnableUsersOf(['tests/Support/Maintenance.php']));
        $this->assertStringStartsWith('tests/Support/Starter.php runs top-level code', $index->whySupportUnmapped(['tests/Support/Maintenance.php']));
    }

    private const string DEFINES = "<?php\ndefine('RUN_DATABASE', databaseName());\n\nfunction runMaintenance(): void\n{\n}\n";

    #[Test]
    public function a_listed_file_with_top_level_code_is_followed_to_its_callers_and_constant_readers(): void
    {
        config()->set('richter.tests.harmless_top_level_paths', ['tests/Support/Maintenance.php']);

        $index = $this->index([
            'tests/Support/Maintenance.php' => self::DEFINES,
            'tests/Feature/CallTest.php' => "<?php\nit('runs', fn () => runMaintenance());\n",
            'tests/Feature/ReadTest.php' => "<?php\nit('reads', fn () => expect(RUN_DATABASE)->toBeString());\n",
            'tests/Feature/OtherTest.php' => "<?php\nit('runs', fn () => true);\n",
        ]);

        $this->assertSame(['tests/Feature/CallTest.php', 'tests/Feature/ReadTest.php'], $index->runnableUsersOf(['tests/Support/Maintenance.php']));
    }

    #[Test]
    public function an_unlisted_file_with_top_level_code_keeps_the_veto(): void
    {
        config()->set('richter.tests.harmless_top_level_paths', ['tests/Support/Other.php']);

        $index = $this->index([
            'tests/Support/Maintenance.php' => self::DEFINES,
            'tests/Feature/CallTest.php' => "<?php\nit('runs', fn () => runMaintenance());\n",
        ]);

        $this->assertNull($index->runnableUsersOf(['tests/Support/Maintenance.php']));
    }

    /** @return Iterator<string, array{string}> */
    public static function constantsTheScanCannotSee(): Iterator
    {
        yield 'a const with a lower-case name' => ["<?php\nputenv('MODE=test');\nconst DefaultTimeout = 5;\nfunction runMaintenance(): void {}\n"];
        yield 'a define with a lower-case name' => ["<?php\ndefine('defaultTimeout', 5);\nfunction runMaintenance(): void {}\n"];
        yield 'a define with a computed name' => ["<?php\ndefine(strtoupper('timeout'), 5);\nfunction runMaintenance(): void {}\n"];
        yield 'a define with a name built from literals' => ["<?php\ndefine('SHARED' . '_LIMIT', 5);\nfunction runMaintenance(): void {}\n"];
    }

    #[Test]
    #[DataProvider('constantsTheScanCannotSee')]
    public function a_listed_file_with_a_constant_the_scan_cannot_see_keeps_the_veto(string $helper): void
    {
        config()->set('richter.tests.harmless_top_level_paths', ['tests/Support/Maintenance.php']);

        $index = $this->index([
            'tests/Support/Maintenance.php' => $helper,
            'tests/Feature/CallTest.php' => "<?php\nit('runs', fn () => runMaintenance());\n",
        ]);

        $this->assertNull($index->runnableUsersOf(['tests/Support/Maintenance.php']));
    }

    #[Test]
    public function a_glob_without_a_slash_names_a_file_in_the_project_root_only(): void
    {
        config()->set('richter.tests.harmless_top_level_paths', ['*.php']);

        $index = $this->index([
            'tests/Support/Maintenance.php' => self::DEFINES,
            'tests/Feature/CallTest.php' => "<?php\nit('runs', fn () => runMaintenance());\n",
        ]);

        $this->assertNull($index->runnableUsersOf(['tests/Support/Maintenance.php']));
    }

    /** `fromTests()` on a missing directory needs no booted application. */
    #[Test]
    public function an_index_of_a_missing_directory_builds_without_a_bound_config(): void
    {
        $config = resolve(Repository::class);
        app()->offsetUnset('config');

        try {
            $index = TestReferenceIndex::fromTests(sys_get_temp_dir() . '/richter-no-such-tests');
        } finally {
            app()->instance('config', $config);
        }

        $this->assertSame([], $index->runnableUsersOf(['tests/Support/Maintenance.php']) ?? []);
    }

    /** A test can load the listed file through a path the include scan cannot read. */
    #[Test]
    public function a_file_that_names_a_listed_harmless_file_loads_it(): void
    {
        config()->set('richter.tests.harmless_top_level_paths', ['tests/Support/Maintenance.php']);

        $index = $this->index([
            'tests/Support/Maintenance.php' => self::DEFINES . "\n\$rows = [1, 2];\n",
            'tests/Feature/CallTest.php' => "<?php\nit('runs', fn () => runMaintenance());\n",
            'tests/Feature/RowsTest.php' => "<?php\nit('reads rows', function () { require base_path('tests/Support/Maintenance.php'); expect(\$rows)->toHaveCount(2); });\n",
        ]);

        $this->assertEqualsCanonicalizing(['tests/Feature/CallTest.php', 'tests/Feature/RowsTest.php'], $index->runnableUsersOf(['tests/Support/Maintenance.php']));
    }

    /** @return Iterator<string, array{string, array<string, string>}> */
    public static function filesPestLoadsForEveryTest(): Iterator
    {
        $binds = "<?php\nuses(Tests\\Concerns\\SeedsDatabase::class)->in('Feature');\ndefine('RUN_DATABASE', databaseName());\nfunction runMaintenance(): void {}\n";

        yield 'a file with a Pest directory binding' => ['tests/Support/Maintenance.php', ['tests/Support/Maintenance.php' => $binds]];
        yield 'a file Pest loads by itself' => ['tests/Helpers.php', ['tests/Helpers.php' => self::DEFINES]];
        yield 'a class file with a Pest directory binding' => ['tests/Support/Maintenance.php', ['tests/Support/Maintenance.php' => "<?php\nnamespace Tests\\Support;\nabstract class MaintenanceCase extends \\Tests\\TestCase {}\nuses(MaintenanceCase::class)->in('Feature');\ndefine('RUN_DATABASE', databaseName());\nfunction runMaintenance(): void {}\n"]];
        yield 'a file tests/Helpers.php includes' => ['tests/Support/Maintenance.php', [
            'tests/Support/Maintenance.php' => self::DEFINES,
            'tests/Helpers.php' => "<?php\nrequire_once __DIR__ . '/Support/Maintenance.php';\nfunction helped(): bool { return true; }\n",
        ]];
        yield 'a file tests/Pest.php includes' => ['tests/Support/Maintenance.php', [
            'tests/Support/Maintenance.php' => self::DEFINES,
            'tests/Pest.php' => "<?php\nrequire_once __DIR__ . '/Support/Loader.php';\n",
            'tests/Support/Loader.php' => "<?php\nrequire_once __DIR__ . '/Maintenance.php';\nfunction loaded(): bool { return true; }\n",
        ]];
    }

    /** @param  array<string, string>  $sources */
    #[Test]
    #[DataProvider('filesPestLoadsForEveryTest')]
    public function a_listed_file_whose_code_runs_for_every_test_keeps_the_veto(string $file, array $sources): void
    {
        config()->set('richter.tests.harmless_top_level_paths', [$file]);

        $index = $this->index([...$sources, 'tests/Feature/CallTest.php' => "<?php\nit('runs', fn () => runMaintenance());\n"]);

        $this->assertNull($index->runnableUsersOf([$file]));
    }

    /** The listed file is followed to its includers, so a listed script that loads it reaches its starters. */
    #[Test]
    public function both_keys_together_follow_a_script_that_loads_a_listed_file(): void
    {
        config()->set('richter.tests.subprocess_scripts', ['tests/Support/worker.php']);
        config()->set('richter.tests.harmless_top_level_paths', ['tests/Support/Concurrency.php']);

        $index = $this->index([
            'tests/Support/Maintenance.php' => self::HELPER,
            'tests/Support/Concurrency.php' => "<?php\ndefine('RUN_DATABASE', databaseName());\nfunction concurrently(): void { runMaintenance(); }\n",
            'tests/Support/worker.php' => "<?php\nrequire_once __DIR__ . '/Concurrency.php';\nconcurrently();\n",
            'tests/Feature/WorkerTest.php' => self::STARTER,
            'tests/Feature/ConcurrencyTest.php' => "<?php\nrequire_once __DIR__ . '/../Support/Concurrency.php';\nit('runs concurrently', fn () => concurrently());\n",
        ]);

        $this->assertSame(['tests/Feature/ConcurrencyTest.php', 'tests/Feature/WorkerTest.php'], $index->runnableUsersOf(['tests/Support/Maintenance.php']));
    }
}
