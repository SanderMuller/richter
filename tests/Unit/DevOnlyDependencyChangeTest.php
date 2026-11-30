<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Illuminate\Support\Facades\File;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Analysis\DevOnlyDependencyChange;
use SanderMuller\Richter\Tests\TestCase;

final class DevOnlyDependencyChangeTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/richter-dev-deps-' . bin2hex(random_bytes(4));
        File::ensureDirectoryExists("{$this->root}/tests/Feature");
        File::put("{$this->root}/tests/Feature/PostTest.php", "<?php\nuse Acme\\Fixtures\\PostFixture;\n");
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function package(string $name, string $version, array $overrides = []): array
    {
        /** @var array<string, mixed> $package */
        $package = array_replace_recursive(['name' => $name, 'version' => $version, 'autoload' => ['psr-4' => [str_replace(['/', '-'], ['\\', ''], ucwords($name, '/-')) . '\\' => 'src/']]], $overrides);

        return $package;
    }

    /**
     * @param  list<array<string, mixed>>  $dev
     * @param  list<array<string, mixed>>  $packages
     */
    private function lock(array $dev, array $packages = [], string $hash = 'a'): string
    {
        return (string) json_encode(['content-hash' => $hash, 'packages' => $packages, 'packages-dev' => $dev, 'minimum-stability' => 'stable']);
    }

    /** Every package these tests change counts as tooling, so the loaded checks decide, unless a test says otherwise. */
    private const array TOOLING = ['acme/rector-preset', 'acme/tool', 'acme/fixtures', 'acme/differ', 'acme/logger', 'acme/sdk', 'brianium/paratest'];

    /** @param  list<string>  $tooling */
    private function inert(string $base, string $head, ?string $manifest = null, array $tooling = self::TOOLING): bool
    {
        return DevOnlyDependencyChange::lockChangesOnlyUnloadedDevPackages($base, $head, $manifest ?? '{}', $this->root, $tooling);
    }

    #[Test]
    public function a_bump_of_a_dev_package_no_test_loads_is_inert(): void
    {
        $this->assertTrue($this->inert(
            $this->lock([self::package('acme/rector-preset', '1.0.0')]),
            $this->lock([self::package('acme/rector-preset', '1.1.0')], hash: 'b'),
        ));
    }

    #[Test]
    public function a_dev_package_that_is_not_known_tooling_keeps_the_veto(): void
    {
        // The framework loads a fake-data library through class_exists(), and no project file names it.
        $this->assertFalse($this->inert(
            $this->lock([self::package('acme/fake-data', '1.0.0')]),
            $this->lock([self::package('acme/fake-data', '1.1.0')], hash: 'b'),
            tooling: [],
        ));
    }

    /** @return Iterator<string, array{0: string, 1: array<string, mixed>}> */
    public static function wellKnownTools(): Iterator
    {
        yield 'PHP-CS-Fixer' => ['friendsofphp/php-cs-fixer', []];
        yield 'a PHPStan extension' => ['acme/phpstan-rules', ['type' => 'phpstan-extension']];
        yield 'a Rector extension' => ['acme/rector-rules', ['type' => 'rector-extension']];
    }

    /** @param  array<string, mixed>  $shape */
    #[Test]
    #[DataProvider('wellKnownTools')]
    public function a_bump_of_a_well_known_tool_the_project_does_not_list_keeps_the_veto(string $name, array $shape): void
    {
        $this->assertFalse($this->inert(
            $this->lock([self::package($name, '1.0.0', $shape)]),
            $this->lock([self::package($name, '1.1.0', $shape)], hash: 'b'),
            tooling: [],
        ));
    }

    /** @return Iterator<string, array{0: string}> */
    public static function waysATestReachesToolingWithoutItsNamespace(): Iterator
    {
        yield 'a test that runs its binary' => ["<?php\nProcess::run('vendor/bin/fixer check');\n"];
        yield 'a test that loads a file by its vendor path' => ["<?php\nreturn [base_path('vendor/acme/rector-preset/config.neon')];\n"];
    }

    #[Test]
    #[DataProvider('waysATestReachesToolingWithoutItsNamespace')]
    public function tooling_a_test_reaches_without_its_namespace_keeps_the_veto(string $test): void
    {
        File::put("{$this->root}/tests/Feature/StyleTest.php", $test);
        $preset = static fn (string $version): array => self::package('acme/rector-preset', $version, ['bin' => ['bin/fixer']]);

        $this->assertFalse($this->inert($this->lock([$preset('1.0.0')]), $this->lock([$preset('1.1.0')], hash: 'b')));
    }

    /** @return Iterator<string, array{0: string, 1: string}> */
    public static function otherFilesThatRunTheTool(): Iterator
    {
        yield 'a phpt test' => ['tests/Analysis/run.phpt', "--TEST--\nruns\n--FILE--\n<?php\npassthru('vendor/bin/phpstan');\n"];
        yield 'phpunit.dist.xml' => ['phpunit.dist.xml', "<phpunit><php><env name=\"ANALYSER\" value=\"vendor/bin/phpstan\"/></php></phpunit>\n"];
    }

    #[Test]
    #[DataProvider('otherFilesThatRunTheTool')]
    public function an_extension_of_a_tool_another_test_file_runs_keeps_the_veto(string $file, string $source): void
    {
        File::ensureDirectoryExists(dirname("{$this->root}/{$file}"));
        File::put("{$this->root}/{$file}", $source);
        $extension = static fn (string $version): array => self::package('acme/rules', $version, ['type' => 'phpstan-extension']);

        $this->assertFalse($this->inert($this->lock([$extension('1.0.0')]), $this->lock([$extension('1.1.0')], hash: 'b'), tooling: ['acme/rules']));
    }

    /** @return Iterator<string, array{0: string, 1: string}> */
    public static function toolsUnderTest(): Iterator
    {
        yield 'a PHPStan rule test' => ['phpstan-extension', "<?php\nuse PHPStan\\Testing\\RuleTestCase;\n"];
        yield 'a test that runs PHPStan' => ['phpstan-extension', "<?php\nProcess::run('vendor/bin/phpstan analyse');\n"];
        yield 'a test that runs the PHPStan command' => ['phpstan-extension', "<?php\nProcess::run(['phpstan', 'analyse']);\n"];
        yield 'a test that runs a PHPStan wrapper' => ['phpstan-extension', "<?php\nexec('phpstan_wrapper');\n"];
        yield 'a test that runs PHPStan through composer exec' => ['phpstan-extension', "<?php\nProcess::run('composer exec -- phpstan analyse');\n"];
        yield 'a Rector rule test' => ['rector-extension', "<?php\nuse Rector\\Testing\\PHPUnit\\AbstractRectorTestCase;\n"];
    }

    #[Test]
    #[DataProvider('toolsUnderTest')]
    public function an_extension_of_a_tool_the_tests_run_keeps_the_veto(string $type, string $test): void
    {
        // The rule test loads the project's config, which includes the extension by its file path.
        File::put("{$this->root}/tests/Feature/RuleTest.php", $test);
        $extension = static fn (string $version): array => self::package('acme/rules', $version, ['type' => $type]);

        $this->assertFalse($this->inert($this->lock([$extension('1.0.0')]), $this->lock([$extension('1.1.0')], hash: 'b'), tooling: ['acme/rules']));
    }

    /** @return Iterator<string, array{0: string}> */
    public static function composerScriptRuns(): Iterator
    {
        yield 'a command list' => ["Process::run(['composer', 'check'])"];
        yield 'a command string' => ["Process::run('composer check')"];
        yield 'composer run' => ["Process::run('composer run check')"];
        yield 'composer run-script' => ["Process::run('composer run-script check')"];
        yield 'an option before the script' => ["Process::run('composer -q check')"];
        yield 'an option before the script name' => ["Process::run('composer run-script --timeout=0 check')"];
        yield 'the script as its own argument' => ["new Process([\$bin, 'check'])"];
        yield 'composer.phar' => ["new Process(['php', 'composer.phar', 'run'])"];
        yield 'the Composer binary from the environment' => ["new Process([getenv('COMPOSER_BINARY'), 'run'])"];
        yield 'a quoted alias' => ["new Process([\$bin, 'stan'])"];
    }

    #[Test]
    #[DataProvider('composerScriptRuns')]
    public function an_extension_of_a_tool_a_test_runs_through_a_composer_script_keeps_the_veto(string $run): void
    {
        File::put("{$this->root}/tests/Feature/AnalysisTest.php", "<?php\n{$run};\n");
        $manifest = (string) json_encode(['scripts' => ['check' => ['@lint', 'phpunit'], 'lint' => '@php vendor/bin/phpstan analyse'], 'scripts-aliases' => ['check' => ['stan']]]);
        $extension = static fn (string $version): array => self::package('acme/rules', $version, ['type' => 'phpstan-extension']);

        $this->assertFalse($this->inert($this->lock([$extension('1.0.0')]), $this->lock([$extension('1.1.0')], hash: 'b'), $manifest, ['acme/rules']));
    }

    /** @return Iterator<string, array{0: array<string, mixed>}> */
    public static function scriptsThatRunAnotherScript(): Iterator
    {
        yield 'a composer call' => [['scripts' => ['ci' => 'composer lint', 'lint' => 'phpstan analyse']]];
        yield 'an @composer call' => [['scripts' => ['ci' => '@composer lint', 'lint' => 'phpstan analyse']]];
        yield 'a composer run call' => [['scripts' => ['ci' => ['composer run lint'], 'lint' => 'phpstan analyse']]];
        yield 'an alias' => [['scripts' => ['lint' => 'phpstan analyse'], 'scripts-aliases' => ['lint' => ['ci']]]];
        yield 'an alias inside a script' => [['scripts' => ['ci' => 'composer check', 'lint' => 'phpstan analyse'], 'scripts-aliases' => ['lint' => ['check']]]];
        yield 'a shell separator' => [['scripts' => ['ci' => 'composer lint&&echo ok', 'lint' => 'phpstan analyse']]];
    }

    /** @param  array<string, mixed>  $manifest */
    #[Test]
    #[DataProvider('scriptsThatRunAnotherScript')]
    public function an_extension_of_a_tool_a_test_runs_through_a_nested_script_keeps_the_veto(array $manifest): void
    {
        File::put("{$this->root}/tests/Feature/AnalysisTest.php", "<?php\nProcess::run('composer ci');\n");
        $extension = static fn (string $version): array => self::package('acme/rules', $version, ['type' => 'phpstan-extension']);

        $this->assertFalse($this->inert($this->lock([$extension('1.0.0')]), $this->lock([$extension('1.1.0')], hash: 'b'), (string) json_encode($manifest), ['acme/rules']));
    }

    #[Test]
    public function a_quoted_script_that_runs_the_tool_through_an_alias_keeps_the_veto(): void
    {
        File::put("{$this->root}/tests/Feature/AnalysisTest.php", "<?php\nnew Process([\$bin, 'ci']);\n");
        $manifest = (string) json_encode(['scripts' => ['ci' => 'composer -q check&&echo ok', 'lint' => 'phpstan analyse'], 'scripts-aliases' => ['lint' => ['check']]]);
        $extension = static fn (string $version): array => self::package('acme/rules', $version, ['type' => 'phpstan-extension']);

        $this->assertFalse($this->inert($this->lock([$extension('1.0.0')]), $this->lock([$extension('1.1.0')], hash: 'b'), $manifest, ['acme/rules']));
    }

    #[Test]
    public function a_quoted_script_that_does_not_run_the_tool_is_inert(): void
    {
        File::put("{$this->root}/tests/Feature/SetupTest.php", "<?php\nexpect(['setup', 'test'])->toHaveCount(2);\n");
        $manifest = (string) json_encode(['scripts' => ['setup' => 'php artisan key:generate', 'test' => 'phpunit', 'lint' => 'phpstan analyse']]);
        $extension = static fn (string $version): array => self::package('acme/rules', $version, ['type' => 'phpstan-extension']);

        $this->assertTrue($this->inert($this->lock([$extension('1.0.0')]), $this->lock([$extension('1.1.0')], hash: 'b'), $manifest, ['acme/rules']));
    }

    #[Test]
    public function a_test_that_runs_composer_when_no_script_runs_the_tool_is_inert(): void
    {
        File::put("{$this->root}/tests/Feature/AutoloadTest.php", "<?php\nProcess::run('composer dump-autoload');\n");
        $manifest = (string) json_encode(['scripts' => ['test' => 'phpunit']]);
        $extension = static fn (string $version): array => self::package('acme/rules', $version, ['type' => 'phpstan-extension']);

        $this->assertTrue($this->inert($this->lock([$extension('1.0.0')]), $this->lock([$extension('1.1.0')], hash: 'b'), $manifest, ['acme/rules']));
    }

    #[Test]
    public function laravels_package_cache_does_not_name_a_listed_package(): void
    {
        File::ensureDirectoryExists("{$this->root}/bootstrap/cache");
        File::put("{$this->root}/bootstrap/cache/packages.php", "<?php return ['acme/rector-preset' => []];\n");

        $this->assertTrue($this->inert(
            $this->lock([self::package('acme/rector-preset', '1.0.0')]),
            $this->lock([self::package('acme/rector-preset', '1.1.0')], hash: 'b'),
        ));
    }

    #[Test]
    #[RequiresOperatingSystem('Darwin|Linux')]
    public function a_file_whose_name_holds_a_backslash_is_not_read_as_laravels_package_cache(): void
    {
        // On Unix a backslash is part of the file name, so this file sits directly in bootstrap/.
        File::ensureDirectoryExists("{$this->root}/bootstrap");
        File::put("{$this->root}/bootstrap/cache\\boot.php", "<?php\n\\Acme\\Rules\\Thing::boot();\n");

        $this->assertFalse($this->inert(
            $this->lock([self::package('acme/rules', '1.0.0')]),
            $this->lock([self::package('acme/rules', '1.1.0')], hash: 'b'),
            tooling: ['acme/rules'],
        ));
    }

    #[Test]
    public function a_listed_package_that_richters_config_names_keeps_the_veto(): void
    {
        // Laravel loads every config file in every test, so only richter's own check skips it.
        File::ensureDirectoryExists("{$this->root}/config");
        File::put("{$this->root}/config/richter.php", "<?php\nreturn ['rules' => \\Acme\\Tool\\Defaults::load()];\n");

        $this->assertFalse($this->inert(
            $this->lock([self::package('acme/tool', '1.0.0')]),
            $this->lock([self::package('acme/tool', '1.1.0')], hash: 'b'),
        ));
    }

    #[Test]
    public function a_listed_extension_of_a_tool_no_test_runs_is_inert(): void
    {
        // A comment names the tool or Composer without running it, and a path to Composer's files
        // does not run Composer.
        File::put("{$this->root}/tests/Feature/RowTest.php", "<?php\n/** @phpstan-type Row array{id: int} */\nfinal class RowTest {}\n// Composer runs phpstan in CI.\n");
        File::put("{$this->root}/tests/Feature/ManifestTest.php", "<?php\nexpect(base_path('composer.json'))->toBeFile();\nexpect(base_path('vendor/composer/installed.json'))->toBeFile();\n");
        $manifest = (string) json_encode(['scripts' => ['check' => '@lint', 'lint' => 'phpstan analyse']]);
        $extension = static fn (string $version): array => self::package('acme/rules', $version, ['type' => 'phpstan-extension']);

        $this->assertTrue($this->inert($this->lock([$extension('1.0.0')]), $this->lock([$extension('1.1.0')], hash: 'b'), $manifest, ['acme/rules']));
    }

    /** @return array<string, mixed> */
    private function richter(string $version): array
    {
        return self::package('sandermuller/richter', $version, ['autoload' => ['psr-4' => ['SanderMuller\\Richter\\' => 'src/']], 'extra' => ['laravel' => ['providers' => ['SanderMuller\\Richter\\RichterServiceProvider']]]]);
    }

    #[Test]
    public function a_bump_of_listed_richter_is_inert(): void
    {
        // Richter's own config names its commands, and only richter reads it. Laravel's package
        // cache names every discovered package.
        File::ensureDirectoryExists("{$this->root}/config");
        File::put("{$this->root}/config/richter.php", "<?php\n// Read by richter:affected-tests.\nreturn [];\n");
        File::ensureDirectoryExists("{$this->root}/bootstrap/cache");
        File::put("{$this->root}/bootstrap/cache/packages.php", "<?php return ['sandermuller/richter' => ['providers' => []]];\n");

        $this->assertTrue($this->inert($this->lock([$this->richter('1.0.0')]), $this->lock([$this->richter('1.1.0')], hash: 'b'), tooling: ['sandermuller/richter']));
    }

    #[Test]
    public function a_listed_package_that_richter_requires_keeps_the_veto(): void
    {
        // Richter's provider boots in every test process, so what it requires is loaded.
        $richter = $this->richter('1.0.0') + ['require' => ['acme/sdk' => '^1.0']];

        $this->assertFalse($this->inert(
            $this->lock([$richter, self::package('acme/sdk', '1.0.0')]),
            $this->lock([$richter, self::package('acme/sdk', '1.1.0')], hash: 'b'),
            tooling: ['sandermuller/richter', 'acme/sdk'],
        ));
    }

    /** @return Iterator<string, array{0: string}> */
    public static function waysATestReachesRichter(): Iterator
    {
        yield 'a command' => ["<?php\nProcess::run('php artisan richter:warm');\n"];
        yield 'a config key' => ["<?php\nexpect(config('richter.tests'))->toBeArray();\n"];
        yield 'a config key in double quotes' => ["<?php\nexpect(config(\"richter.tests\"))->toBeArray();\n"];
        yield 'a class' => ["<?php\nuse SanderMuller\\Richter\\Analysis\\AffectedTests;\n"];
    }

    #[Test]
    #[DataProvider('waysATestReachesRichter')]
    public function a_bump_of_listed_richter_that_a_test_reaches_keeps_the_veto(string $test): void
    {
        File::put("{$this->root}/tests/Feature/SelectionTest.php", $test);

        $this->assertFalse($this->inert($this->lock([$this->richter('1.0.0')]), $this->lock([$this->richter('1.1.0')], hash: 'b'), tooling: ['sandermuller/richter']));
    }

    #[Test]
    public function tooling_that_a_file_in_an_autoload_path_names_keeps_the_veto(): void
    {
        File::ensureDirectoryExists("{$this->root}/modules/Blog");
        File::put("{$this->root}/modules/Blog/Check.php", "<?php\nuse Acme\\RectorPreset\\Set;\n");
        $manifest = (string) json_encode(['autoload' => ['psr-4' => ['Modules\\' => 'modules/']]]);

        $this->assertFalse($this->inert(
            $this->lock([self::package('acme/rector-preset', '1.0.0')]),
            $this->lock([self::package('acme/rector-preset', '1.1.0')], hash: 'b'),
            $manifest,
        ));
    }

    #[Test]
    public function an_autoload_path_at_the_project_root_keeps_the_veto(): void
    {
        $manifest = (string) json_encode(['autoload' => ['psr-4' => ['App\\' => '']]]);

        $this->assertFalse($this->inert(
            $this->lock([self::package('acme/rector-preset', '1.0.0')]),
            $this->lock([self::package('acme/rector-preset', '1.1.0')], hash: 'b'),
            $manifest,
        ));
    }

    #[Test]
    public function a_manifest_change_without_a_lock_on_both_sides_keeps_the_veto(): void
    {
        $base = ['composer.json' => '{"require-dev": {"acme/tool": "^1.0"}}'];
        $head = ['composer.json' => '{"require-dev": {"acme/tool": "^2.0"}}'];
        $withLock = ['composer.lock' => $this->lock([])];

        $inert = fn (array $baseFiles, array $headFiles): array => DevOnlyDependencyChange::inertFiles(
            ['composer.json'],
            static fn (string $file): ?string => $baseFiles[$file] ?? null,
            static fn (string $file): ?string => $headFiles[$file] ?? null,
            $this->root,
        );

        $this->assertSame([], $inert($base, $head));
        $this->assertSame([], $inert($base, $head + $withLock));
        $this->assertSame(['composer.json'], $inert($base + $withLock, $head + $withLock));
    }

    /** @return Iterator<string, array{0: array<string, mixed>}> */
    public static function loadedShapes(): Iterator
    {
        yield 'a discovered provider' => [['extra' => ['laravel' => ['providers' => ['Acme\\Tool\\ToolServiceProvider']]]]];
        yield 'autoloaded files' => [['autoload' => ['files' => ['helpers.php']]]];
        yield 'a classmap' => [['autoload' => ['classmap' => ['src/']]]];
        yield 'a Pest plugin' => [['extra' => ['pest' => ['plugins' => ['Acme\\Tool\\Plugin']]]]];
        yield 'a Composer plugin' => [['type' => 'composer-plugin']];
        yield 'the root namespace' => [['autoload' => ['psr-4' => ['' => 'src/']]]];
    }

    /** @param  array<string, mixed>  $shape */
    #[Test]
    #[DataProvider('loadedShapes')]
    public function a_bump_of_a_dev_package_a_test_loads_keeps_the_veto(array $shape): void
    {
        $this->assertFalse($this->inert(
            $this->lock([self::package('acme/tool', '1.0.0', $shape)]),
            $this->lock([self::package('acme/tool', '1.1.0', $shape)], hash: 'b'),
        ));
    }

    #[Test]
    public function a_provider_the_project_does_not_discover_is_not_loaded_by_discovery(): void
    {
        $shape = ['extra' => ['laravel' => ['providers' => ['Acme\\Tool\\ToolServiceProvider']]]];

        $this->assertTrue($this->inert(
            $this->lock([self::package('acme/tool', '1.0.0', $shape)]),
            $this->lock([self::package('acme/tool', '1.1.0', $shape)], hash: 'b'),
            (string) json_encode(['extra' => ['laravel' => ['dont-discover' => ['acme/tool']]]]),
        ));
    }

    #[Test]
    public function a_dev_package_the_tests_name_keeps_the_veto(): void
    {
        $this->assertFalse($this->inert(
            $this->lock([self::package('acme/fixtures', '1.0.0')]),
            $this->lock([self::package('acme/fixtures', '1.1.0')], hash: 'b'),
        ));
    }

    #[Test]
    public function a_dev_package_a_loaded_package_requires_keeps_the_veto(): void
    {
        // The test runner's plugin loads it, and nothing in the project names it.
        $runner = self::package('acme/runner', '1.0.0', ['extra' => ['pest' => ['plugins' => []]], 'require' => ['acme/differ' => '^1.0']]);

        $this->assertFalse($this->inert(
            $this->lock([$runner, self::package('acme/differ', '1.0.0')]),
            $this->lock([$runner, self::package('acme/differ', '1.1.0')], hash: 'b'),
        ));
    }

    #[Test]
    public function a_dev_package_that_provides_what_a_loaded_package_requires_keeps_the_veto(): void
    {
        $runner = self::package('acme/runner', '1.0.0', ['autoload' => ['files' => ['f.php']], 'require' => ['psr/log-implementation' => '*']]);
        $logger = static fn (string $version): array => self::package('acme/logger', $version, ['provide' => ['psr/log-implementation' => '3.0']]);

        $this->assertFalse($this->inert($this->lock([$runner, $logger('1.0.0')]), $this->lock([$runner, $logger('1.1.0')], hash: 'b')));
    }

    #[Test]
    public function paratest_keeps_the_veto(): void
    {
        $this->assertFalse($this->inert(
            $this->lock([self::package('brianium/paratest', '7.0.0')]),
            $this->lock([self::package('brianium/paratest', '7.1.0')], hash: 'b'),
        ));
    }

    #[Test]
    public function a_change_to_a_production_package_keeps_the_veto(): void
    {
        $this->assertFalse($this->inert(
            $this->lock([], [self::package('acme/sdk', '1.0.0')]),
            $this->lock([], [self::package('acme/sdk', '1.1.0')], hash: 'b'),
        ));
    }

    #[Test]
    public function a_change_to_another_lock_key_keeps_the_veto(): void
    {
        $base = $this->lock([self::package('acme/rector-preset', '1.0.0')]);
        $head = (string) json_encode(['minimum-stability' => 'dev'] + (array) json_decode($this->lock([self::package('acme/rector-preset', '1.1.0')], hash: 'b'), associative: true));

        $this->assertFalse($this->inert($base, $head));
    }

    #[Test]
    public function an_unreadable_lock_keeps_the_veto(): void
    {
        $this->assertFalse($this->inert('{', $this->lock([])));
        $this->assertFalse(DevOnlyDependencyChange::lockChangesOnlyUnloadedDevPackages(null, $this->lock([]), '{}', $this->root));
    }

    #[Test]
    public function a_manifest_that_only_changes_dev_requirements_is_inert(): void
    {
        $this->assertTrue(DevOnlyDependencyChange::manifestChangesOnlyDevRequirements(
            '{"require": {"php": "^8.4"}, "require-dev": {"acme/rector-preset": "^1.0"}}',
            '{"require": {"php": "^8.4"}, "require-dev": {"acme/rector-preset": "^1.1"}}',
        ));
        $this->assertFalse(DevOnlyDependencyChange::manifestChangesOnlyDevRequirements(
            '{"require-dev": {"acme/rector-preset": "^1.0"}}',
            '{"require-dev": {"acme/rector-preset": "^1.1"}, "autoload-dev": {"psr-4": {"Tests\\\\": "tests/"}}}',
        ));
        $this->assertFalse(DevOnlyDependencyChange::manifestChangesOnlyDevRequirements(null, '{}'));
    }
}
