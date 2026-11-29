<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Illuminate\Support\Facades\File;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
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

    private function inert(string $base, string $head, ?string $manifest = null): bool
    {
        return DevOnlyDependencyChange::lockChangesOnlyUnloadedDevPackages($base, $head, $manifest ?? '{}', $this->root);
    }

    #[Test]
    public function a_bump_of_a_dev_package_no_test_loads_is_inert(): void
    {
        $this->assertTrue($this->inert(
            $this->lock([self::package('acme/rector-preset', '1.0.0')]),
            $this->lock([self::package('acme/rector-preset', '1.1.0')], hash: 'b'),
        ));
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
