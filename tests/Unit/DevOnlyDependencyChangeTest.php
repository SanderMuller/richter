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
        yield 'after a shell separator' => ["Process::fromShellCommandline('cd app && composer check')"];
        yield 'by its path' => ["Process::run('/usr/local/bin/composer check')"];
        yield 'composer.phar in a command string' => ["Process::run('php composer.phar check')"];
        yield 'the Composer binary as a shell variable' => ["Process::fromShellCommandline('\$COMPOSER_BINARY check')"];
        yield 'the Composer binary as a braced shell variable' => ["Process::fromShellCommandline('\${COMPOSER_BINARY} check')"];
        yield 'the Composer binary as a Windows variable' => ["Process::fromShellCommandline('%COMPOSER_BINARY% check')"];
        yield 'php without .phar' => ["Process::run('php composer check')"];
        yield 'php with options' => ["Process::run('php -d memory_limit=-1 composer.phar check')"];
        yield 'php with an option value apart' => ["Process::run('php -c php.ini composer.phar check')"];
        yield 'a command group' => ["Process::fromShellCommandline('{ composer check; }')"];
        yield 'an interpolated php' => ['Process::run("$php composer.phar check")'];
        yield 'many php options' => ['Process::run("$php ' . str_repeat('-d {$a}=1 ', 20) . 'composer.phar check")'];
        yield 'an option terminator' => ["Process::fromShellCommandline('env -- APP_NAME=Test\\\\ App composer check')"];
        yield 'a braced interpolated php' => ['Process::run("{$php} composer.phar check")'];
        yield 'an assignment with an escaped space' => ["Process::fromShellCommandline('env APP_NAME=Test\\\\ App composer check')"];
        yield 'a versioned php' => ["Process::run('php8.3 composer.phar check')"];
        yield 'an environment variable before it' => ["Process::fromShellCommandline('XDEBUG_MODE=off composer check')"];
        yield 'a wrapper command' => ["Process::fromShellCommandline('timeout 60 env composer check')"];
        yield 'a Windows shell' => ["Process::run('cmd /c composer check')"];
        yield 'a Windows path' => ["Process::run('C:\\\\Tools\\\\composer.bat check')"];
        yield 'the command builtin' => ["Process::fromShellCommandline('command composer check')"];
        yield 'a shell keyword' => ["Process::fromShellCommandline('if true; then composer check; fi')"];
        yield 'a shell condition' => ["Process::fromShellCommandline('if ! composer check; then exit 1; fi')"];
        yield 'a timeout with a unit' => ["Process::fromShellCommandline('timeout 60s composer check')"];
        yield 'a format string' => ["sprintf('%s composer check', \$php)"];
        yield 'a backtick' => ['`composer check`'];
        yield 'a heredoc' => ["Process::fromShellCommandline(<<<'SH'\n    composer check\n    SH)"];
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

    /** @return Iterator<string, array{0: string}> */
    public static function codeNamedComposerThatRunsNothing(): Iterator
    {
        yield 'a variable' => ['$composer = app(Mailer::class)'];
        yield 'a property' => ['$mailer = $this->composer'];
        yield 'an option in a signature' => ["\$signature = 'app:sync {--composer=0}'"];
        yield 'an option read' => ["\$this->hasOption('composer') && \$this->option(\"composer\")"];
        yield 'an interpolated message' => ['$this->info("$name composer settings saved")'];
        yield 'an interpolated message with bin in a name' => ['$this->info("$binding composer settings saved")'];
        yield 'a message' => ["\$this->info('Skipped when run via composer as part of the tests.')"];
    }

    #[Test]
    #[DataProvider('codeNamedComposerThatRunsNothing')]
    public function code_named_composer_that_runs_nothing_leaves_an_extension_inert(string $code): void
    {
        File::put("{$this->root}/tests/Feature/MailTest.php", "<?php\n{$code};\n");
        $manifest = (string) json_encode(['scripts' => ['lint' => 'phpstan analyse']]);
        $extension = static fn (string $version): array => self::package('acme/rules', $version, ['type' => 'phpstan-extension']);

        $this->assertTrue($this->inert($this->lock([$extension('1.0.0')]), $this->lock([$extension('1.1.0')], hash: 'b'), $manifest, ['acme/rules']));
    }

    #[Test]
    public function a_scan_the_pattern_engine_cannot_finish_keeps_the_veto(): void
    {
        File::put("{$this->root}/tests/Feature/AnalysisTest.php", "<?php\nProcess::run('" . str_repeat('-d x ', 50) . "');\n");
        $manifest = (string) json_encode(['scripts' => ['check' => 'phpstan analyse']]);
        $extension = static fn (string $version): array => self::package('acme/rules', $version, ['type' => 'phpstan-extension']);
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $inert = $this->inert($this->lock([$extension('1.0.0')]), $this->lock([$extension('1.1.0')], hash: 'b'), $manifest, ['acme/rules']);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
        }

        $this->assertFalse($inert);
    }

    #[Test]
    public function a_listed_extension_that_richters_config_lists_as_tooling_is_inert(): void
    {
        // The list names the package, and its name names the tool. Neither loads anything.
        File::ensureDirectoryExists("{$this->root}/config");
        File::put("{$this->root}/config/richter.php", "<?php\nreturn ['tests' => ['tooling_packages' => ['acme/rector-rules', \"acme/phpstan-rules\"]]];\n");
        $manifest = (string) json_encode(['scripts' => ['qa' => ['rector', 'phpstan analyse']]]);
        $rector = static fn (string $version): array => self::package('acme/rector-rules', $version, ['type' => 'rector-extension']);
        $phpstan = static fn (string $version): array => self::package('acme/phpstan-rules', $version, ['type' => 'phpstan-extension']);

        $this->assertTrue($this->inert(
            $this->lock([$rector('1.0.0'), $phpstan('1.0.0')]),
            $this->lock([$rector('1.1.0'), $phpstan('1.1.0')], hash: 'b'),
            $manifest,
            ['acme/rector-rules', 'acme/phpstan-rules'],
        ));
    }

    #[Test]
    public function a_comment_that_names_a_listed_package_is_inert(): void
    {
        File::put("{$this->root}/tests/Feature/ToolTest.php", "<?php\n// Replaced acme/tool and Acme\\Tool\\Runner.\n/** We pin the tier here. */\nfinal class ToolTest {}\n");
        $tool = static fn (string $version): array => self::package('acme/tool', $version, ['bin' => ['bin/pin']]);

        $this->assertTrue($this->inert($this->lock([$tool('1.0.0')]), $this->lock([$tool('1.1.0')], hash: 'b')));
    }

    #[Test]
    public function a_namespace_the_project_also_autoloads_does_not_name_a_listed_package_that_ships_no_code_for_it(): void
    {
        // A tool built as an application maps the same namespaces as the project, for directories its dist leaves out.
        File::put("{$this->root}/tests/Feature/PostTest.php", "<?php\nuse App\\Models\\Post;\nuse Database\\Factories\\PostFactory;\n");
        $manifest = (string) json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/', 'Database\\Factories\\' => 'database/factories/']]]);
        $tool = static fn (string $version): array => self::package('acme/tool', $version, ['autoload' => ['psr-4' => ['App\\' => 'app/', 'Database\\Factories\\' => 'database/factories/']]]);
        // The package is installed, without those directories.
        File::ensureDirectoryExists("{$this->root}/vendor/acme/tool/builds");

        $this->assertTrue($this->inert($this->lock([$tool('1.0.0')]), $this->lock([$tool('1.1.0')], hash: 'b'), $manifest));
    }

    #[Test]
    public function a_namespace_the_project_also_autoloads_names_a_listed_package_that_ships_code_for_it(): void
    {
        File::put("{$this->root}/tests/Feature/PostTest.php", "<?php\nuse App\\Models\\Post;\n");
        $manifest = (string) json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/']]]);
        $tool = static fn (string $version): array => self::package('acme/tool', $version, ['autoload' => ['psr-4' => ['App\\' => ['src/', 'app/']]]]);
        File::ensureDirectoryExists("{$this->root}/vendor/acme/tool/app");

        $this->assertFalse($this->inert($this->lock([$tool('1.0.0')]), $this->lock([$tool('1.1.0')], hash: 'b'), $manifest));
    }

    #[Test]
    public function a_namespace_the_project_also_autoloads_names_a_listed_package_that_ships_code_for_it_under_psr_0(): void
    {
        File::put("{$this->root}/tests/Feature/PostTest.php", "<?php\nuse App\\Models\\Post;\n");
        $manifest = (string) json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/']]]);
        $tool = static fn (string $version): array => self::package('acme/tool', $version, ['autoload' => ['psr-4' => ['App\\' => 'app/'], 'psr-0' => ['App\\' => 'legacy/']]]);
        File::ensureDirectoryExists("{$this->root}/vendor/acme/tool/legacy");

        $this->assertFalse($this->inert($this->lock([$tool('1.0.0')]), $this->lock([$tool('1.1.0')], hash: 'b'), $manifest));
    }

    #[Test]
    public function a_namespace_the_project_also_autoloads_names_a_listed_package_that_is_not_installed(): void
    {
        File::put("{$this->root}/tests/Feature/PostTest.php", "<?php\nuse App\\Models\\Post;\n");
        $manifest = (string) json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/']]]);
        $tool = static fn (string $version): array => self::package('acme/tool', $version, ['autoload' => ['psr-4' => ['App\\' => 'app/']]]);

        $this->assertFalse($this->inert($this->lock([$tool('1.0.0')]), $this->lock([$tool('1.1.0')], hash: 'b'), $manifest));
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
        File::ensureDirectoryExists("{$this->root}/bootstrap");
        File::put("{$this->root}/bootstrap/cache\\boot.php", "<?php\n\\Acme\\Rules\\Thing::boot();\n");

        $this->assertFalse($this->inert(
            $this->lock([self::package('acme/rules', '1.0.0')]),
            $this->lock([self::package('acme/rules', '1.1.0')], hash: 'b'),
            tooling: ['acme/rules'],
        ));
    }

    #[Test]
    public function a_listed_package_whose_name_richters_config_passes_to_code_keeps_the_veto(): void
    {
        File::ensureDirectoryExists("{$this->root}/config");
        File::put("{$this->root}/config/richter.php", "<?php\nreturn ['version' => InstalledVersions::getPrettyVersion('acme/tool'), 'tests' => ['tooling_packages' => ['acme/tool']]];\n");

        $this->assertFalse($this->inert(
            $this->lock([self::package('acme/tool', '1.0.0', ['autoload' => ['psr-4' => []]])]),
            $this->lock([self::package('acme/tool', '1.1.0', ['autoload' => ['psr-4' => []]])], hash: 'b'),
        ));
    }

    #[Test]
    public function a_class_in_an_entry_of_richters_tooling_list_keeps_the_veto(): void
    {
        File::ensureDirectoryExists("{$this->root}/config");
        File::put("{$this->root}/config/richter.php", "<?php\nreturn ['tests' => ['tooling_packages' => ['Acme\\\\Tool\\\\Defaults'::NAME]]];\n");

        $this->assertFalse($this->inert(
            $this->lock([self::package('acme/tool', '1.0.0')]),
            $this->lock([self::package('acme/tool', '1.1.0')], hash: 'b'),
        ));
    }

    #[Test]
    public function a_listed_extension_that_richters_config_lists_with_array_syntax_is_inert(): void
    {
        File::ensureDirectoryExists("{$this->root}/config");
        File::put("{$this->root}/config/richter.php", "<?php\nreturn array('tests' => array('tooling_packages' => array('acme/rector-rules')));\n");
        $manifest = (string) json_encode(['scripts' => ['qa' => 'rector']]);
        $rector = static fn (string $version): array => self::package('acme/rector-rules', $version, ['type' => 'rector-extension']);

        $this->assertTrue($this->inert($this->lock([$rector('1.0.0')]), $this->lock([$rector('1.1.0')], hash: 'b'), $manifest, ['acme/rector-rules']));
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
        yield 'the whole config' => ["<?php\nexpect(config('richter'))->toBeArray();\n"];
        yield 'a command with options' => ["<?php\n\$this->artisan('richter:affected-tests --plain');\n"];
        yield 'a command with a sub-name' => ["<?php\n\$this->artisan('richter:benchmark:add');\n"];
        yield 'a command richter does not have' => ["<?php\n\$this->artisan('richter:renamed');\n"];
        yield 'an abbreviated command' => ["<?php\nexec('php artisan richter:aff --plain');\n"];
        yield 'a command through Artisan::call' => ["<?php\nArtisan::call(\"richter:renamed\", []);\n"];
        yield 'a command passed by name' => ["<?php\nArtisan::call(command: 'richter:aff --plain');\n"];
        yield 'a command after Artisan options' => ["<?php\nexec('php artisan --no-interaction richter:aff');\n"];
        yield 'a quoted command argument' => ["<?php\nexec('php artisan \"richter:aff\" --plain');\n"];
        yield 'an escaped quoted command argument' => ["<?php\nexec(\"php artisan \\\"richter:aff\\\" --plain\");\n"];
        yield 'a silent call' => ["<?php\n\$this->callSilently('richter:aff');\n"];
        yield 'an interpolated config key' => ["<?php\nconfig(\"richter.{\$key}\");\n"];
        yield 'a formatted config key' => ["<?php\nconfig(sprintf('richter.%s', \$key));\n"];
        yield 'the config file' => ["<?php\nrequire config_path('richter.php');\n"];
        yield 'a class' => ["<?php\nuse SanderMuller\\Richter\\Analysis\\AffectedTests;\n"];
    }

    /** @return Iterator<string, array{0: string}> */
    public static function mentionsOfRichterThatReachNothing(): Iterator
    {
        yield 'a label' => ["<?php\nexpect(\$labels)->toContain('richter:tier-0');\n"];
        yield 'a name that is not a command' => ["<?php\nexpect(\$name)->toBe('richter:warmup');\n"];
        yield 'a comment' => ["<?php\n// Run richter:warm before config('richter.tests') is read.\nfinal class SelectionTest {}\n"];
    }

    #[Test]
    #[DataProvider('mentionsOfRichterThatReachNothing')]
    public function a_bump_of_listed_richter_that_a_test_only_mentions_is_inert(string $test): void
    {
        File::put("{$this->root}/tests/Feature/SelectionTest.php", $test);

        $this->assertTrue($this->inert($this->lock([$this->richter('1.0.0')]), $this->lock([$this->richter('1.1.0')], hash: 'b'), tooling: ['sandermuller/richter']));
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
