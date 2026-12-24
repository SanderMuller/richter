<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A service provider runs in every test that boots the app, and most of those tests do not name it.
 * A change to one withdraws the selection, also when a test or an entry point reaches the provider.
 */
final class ServiceProviderSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    private const string FILE = 'app/Providers/LimitProvider.php';

    private const string REASON = 'changed file(s) whose effect on tests is not traced: ' . self::FILE;

    private function provider(string $limit, string $parent = '\\Illuminate\\Support\\ServiceProvider', string $members = ''): string
    {
        return "<?php\nnamespace App\\Providers;\n\nfinal class LimitProvider extends {$parent}\n{\n{$members}    public function boot(): void\n    {\n        config(['app.limit' => {$limit}]);\n    }\n}\n";
    }

    /** @return Iterator<string, array{string}> */
    public static function parents(): Iterator
    {
        yield 'a provider class of the framework' => ['\\Illuminate\\Foundation\\Support\\Providers\\EventServiceProvider'];
        yield 'an app class that extends one' => ['BaseProvider'];
        yield 'a package provider that is not installed' => ['\\Acme\\Panel\\PanelProvider'];
        yield 'an app class that does not exist' => ['MissingProvider'];
    }

    #[Test]
    #[DataProvider('parents')]
    public function a_changed_provider_withdraws_the_selection(string $parent): void
    {
        $this->write('app/Providers/BaseProvider.php', "<?php\nnamespace App\\Providers;\n\nuse Illuminate\\Support\\ServiceProvider;\n\nabstract class BaseProvider extends ServiceProvider\n{\n}\n");
        $this->write('tests/Unit/LimitProviderTest.php', "<?php\nuse App\\Providers\\LimitProvider;\n\nit('boots', fn () => new LimitProvider(app())->boot());\n");
        $this->change([self::FILE => [$this->provider('10', $parent), $this->provider('20', $parent)]]);

        $this->assertSame(['exit' => 2, 'tests' => ['tests/Unit/LimitProviderTest.php'], 'reasons' => [self::REASON]], $this->select());
    }

    #[Test]
    public function a_provider_that_nothing_reaches_gives_one_reason(): void
    {
        $this->change([self::FILE => [$this->provider('10'), $this->provider('20')]]);

        $this->assertSame(['exit' => 2, 'tests' => [], 'reasons' => [self::REASON]], $this->select());
    }

    #[Test]
    public function a_provider_property_gives_one_reason_and_hides_no_other_file(): void
    {
        $settings = static fn (string $value): string => "<?php\nnamespace App\\Support;\n\nfinal class Settings\n{\n    public string \$mode = {$value};\n}\n";
        $this->write('tests/Unit/SettingsTest.php', "<?php\nuse App\\Support\\Settings;\n\nit('has a mode', fn () => expect(new Settings()->mode)->toBe('b'));\n");
        $this->change([
            self::FILE => [$this->provider('10', members: "    protected \$listen = ['a'];\n\n"), $this->provider('10', members: "    protected \$listen = ['b'];\n\n")],
            'app/Support/Settings.php' => [$settings("'a'"), $settings("'b'")],
        ]);

        $reasons = $this->select()['reasons'];

        $this->assertCount(1, array_filter($reasons, static fn (string $reason): bool => str_contains($reason, 'LimitProvider')));
        $this->assertCount(1, array_filter($reasons, static fn (string $reason): bool => str_contains($reason, 'Settings')));
    }

    /** @return Iterator<string, array{?string, ?string}> */
    public static function changes(): Iterator
    {
        $provider = static fn (string $body, string $parent = '\\Illuminate\\Support\\ServiceProvider'): string => "<?php\nnamespace App\\Providers;\n\nfinal class LimitProvider extends {$parent}\n{\n{$body}}\n";
        $boot = "    public function boot(): void\n    {\n        config(['app.name' => 'a b']);\n    }\n";
        $twice = static fn (string $line): string => "    public function boot(): void\n    {\n        config(['app.limit' => 10]);\n{$line}        new class {\n            public function boot(): void {}\n        };\n    }\n";

        yield 'an added method' => [$provider($boot), $provider($boot . "\n    public function register(): void\n    {\n        config(['app.mode' => 'strict']);\n    }\n")];
        yield 'a space inside a string' => [$provider($boot), $provider(str_replace('a b', 'ab', $boot))];
        yield 'a removed line in a method whose name occurs twice' => [$provider($twice("        config(['app.mode' => 'strict']);\n")), $provider($twice(''))];
        yield 'a class that stops being a provider' => [$provider($boot), $provider($boot, '\\stdClass')];
        yield 'a new provider without members' => [null, $provider('')];
        yield 'a deleted provider' => [$provider($boot), null];
    }

    #[Test]
    #[DataProvider('changes')]
    public function each_change_to_a_provider_gives_one_reason(?string $base, ?string $head): void
    {
        $this->rewrite([self::FILE => [$base, $head]]);

        $this->assertSame(['exit' => 2, 'tests' => [], 'reasons' => [self::REASON]], $this->select());
    }

    #[Test]
    public function a_renamed_provider_gives_one_reason(): void
    {
        $old = 'app/Providers/OldProvider.php';
        $this->write(self::FILE, $this->provider('10'));
        $this->fakeDiff([$old => $this->provider('10')], "diff --git a/{$old} b/" . self::FILE . "\nsimilarity index 100%\nrename from {$old}\nrename to " . self::FILE . "\n");

        $selection = $this->select();

        $this->assertSame(2, $selection['exit']);
        $this->assertContains(self::REASON, $selection['reasons']);
    }

    #[Test]
    public function a_parent_class_outside_the_app_directory_is_loaded(): void
    {
        $this->write('modules/Billing/BaseModule.php', "<?php\nnamespace App\\Modules\\Billing;\n\nabstract class BaseModule extends \\Illuminate\\Support\\ServiceProvider\n{\n}\n");
        $this->autoload('App\\Modules\\', 'modules/');
        $parent = '\\App\\Modules\\Billing\\BaseModule';
        $this->change([self::FILE => [$this->provider('10', $parent), $this->provider('20', $parent)]]);

        $this->assertSame(['exit' => 2, 'tests' => [], 'reasons' => [self::REASON]], $this->select());
    }

    /** @return Iterator<string, array{string, string}> */
    public static function comments(): Iterator
    {
        yield 'above a method' => ["    // Ten.\n", "    // The limit.\n"];
        yield 'in a docblock' => ["    /** Ten. */\n    public function limit(): int\n    {\n        return 10;\n    }\n\n", "    /** The limit. */\n    public function limit(): int\n    {\n        return 10;\n    }\n\n"];
        yield 'at the end of a method' => ["    public function register(): void\n    {\n        //\n    }\n\n", "    public function register(): void\n    {\n    }\n\n"];
        yield 'in a method' => ["    public function limit(): int\n    {\n        return 10; // Ten.\n    }\n\n", "    public function limit(): int\n    {\n        return 10; // The limit.\n    }\n\n"];
    }

    #[Test]
    #[DataProvider('comments')]
    public function a_comment_in_a_provider_keeps_the_selection(string $base, string $head): void
    {
        $this->change([self::FILE => [$this->provider('10', members: $base), $this->provider('10', members: $head)]]);

        $this->assertSame(['exit' => 0, 'tests' => [], 'reasons' => []], $this->select());
    }

    #[Test]
    public function an_attribute_that_only_a_tool_reads_keeps_the_selection(): void
    {
        $this->write('tests/Unit/ExportToolTest.php', "<?php\nit('exports', fn () => expect(true)->toBeTrue());\n");
        config(['richter.tests.tooling_attributes' => ['Vendor\Attributes\Exported' => ['tests/Unit/ExportToolTest.php']]]);
        $exported = static fn (string $name): string => "    #[\\Vendor\\Attributes\\Exported('{$name}')]\n";
        $this->change([self::FILE => [$this->provider('10', members: $exported('a')), $this->provider('10', members: $exported('b'))]]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Unit/ExportToolTest.php'], 'reasons' => []], $this->select());
    }

    /** @return Iterator<string, array{string}> */
    public static function otherParents(): Iterator
    {
        yield 'a package class with another meaning' => ['\\Illuminate\\Auth\\EloquentUserProvider'];
        yield 'an app class that extends nothing' => ['PlainProvider'];
        yield 'an app class that extends itself' => ['LoopProvider'];
    }

    #[Test]
    #[DataProvider('otherParents')]
    public function a_class_that_is_no_service_provider_does_not_give_this_reason(string $parent): void
    {
        $this->write('app/Providers/PlainProvider.php', "<?php\nnamespace App\\Providers;\n\nabstract class PlainProvider\n{\n}\n");
        $this->write('app/Providers/LoopProvider.php', "<?php\nnamespace App\\Providers;\n\nabstract class LoopProvider extends LoopProvider\n{\n}\n");
        $this->change([self::FILE => [$this->provider('10', $parent), $this->provider('20', $parent)]]);

        $this->assertNotContains(self::REASON, $this->select()['reasons']);
    }

    /** @return Iterator<string, array{0: string, 1: bool, 2?: string}> */
    public static function readersOfAConfigKey(): Iterator
    {
        yield 'a provider that reads the changed key' => ["config(['app.limit' => config('shop.limit')]);", false];
        yield 'an app class that extends one' => ["config(['app.limit' => config('shop.limit')]);", false, 'BaseProvider'];
        yield 'a provider that reads the whole file' => ["config(['app.shop' => config('shop')]);", false];
        yield 'a provider that reads the whole file as an array' => ["\$limit = \$this->app['config']['shop']['limit'];", false];
        yield 'a provider that reads another array' => ["\$config = ['shop' => 1]; \$limit = \$config['shop'];", true];
        yield 'a provider that reads another key' => ["config(['app.mode' => config('shop.mode')]);", true];
        yield 'a provider that names the key in a comment' => ["// config('shop.limit')", true];
        yield 'a class that is no provider' => ["config(['app.limit' => config('shop.limit')]);", true, '\\Illuminate\\Support\\Fluent'];
    }

    #[Test]
    #[DataProvider('readersOfAConfigKey')]
    public function a_changed_config_key_that_a_provider_reads_withdraws_the_selection(string $line, bool $determinable, string $parent = '\\Illuminate\\Support\\ServiceProvider'): void
    {
        $config = static fn (int $limit): string => "<?php\nreturn [\n    'limit' => {$limit},\n    'mode' => 'strict',\n];\n";
        $this->write('app/Providers/BaseProvider.php', "<?php\nnamespace App\\Providers;\n\nuse Illuminate\\Support\\ServiceProvider;\n\nabstract class BaseProvider extends ServiceProvider\n{\n}\n");
        $this->write(self::FILE, "<?php\nnamespace App\\Providers;\n\nfinal class LimitProvider extends {$parent}\n{\n    public function boot(): void\n    {\n        {$line}\n    }\n}\n");
        $this->write('tests/Feature/ShopTest.php', "<?php\nit('has a limit', fn () => expect(config('shop.limit'))->toBe(20));\n");
        $this->change(['config/shop.php' => [$config(10), $config(20)]]);

        $this->assertSame([
            'exit' => $determinable ? 0 : 2,
            'tests' => $determinable ? ['tests/Feature/ShopTest.php'] : [],
            'reasons' => $determinable ? [] : ['changed file(s) no analysis reads can change test results: config/shop.php'],
        ], $this->select());

        $explanation = self::FILE . ' names it, and each test that boots the app runs that service provider';
        $determinable
            ? $this->assertStringNotContainsString($explanation, $this->explain('tests/Feature/ShopTest.php'))
            : $this->assertStringContainsString($explanation, $this->explain('tests/Feature/ShopTest.php'));
    }

    #[Test]
    public function one_changed_key_that_a_provider_reads_withdraws_what_the_other_keys_select(): void
    {
        $config = static fn (int $limit, string $mode): string => "<?php\nreturn [\n    'limit' => {$limit},\n    'mode' => '{$mode}',\n];\n";
        $this->write(self::FILE, $this->provider("config('shop.limit')"));
        $this->write('tests/Unit/LimitProviderTest.php', "<?php\nuse App\\Providers\\LimitProvider;\n\nit('boots', fn () => new LimitProvider(app())->boot());\n");
        $this->write('tests/Feature/ShopTest.php', "<?php\nit('has a mode', fn () => expect(config('shop.mode'))->toBe('strict'));\n");
        $this->rewrite(['config/shop.php' => [$config(10, 'loose'), $config(20, 'strict')]]);

        $this->assertSame(2, $this->select()['exit']);
        $this->assertStringContainsString('"cause": "provider",', $explanation = $this->explain('tests/Feature/ShopTest.php', ['--json' => true]));
        $this->assertStringContainsString('"provider": "' . self::FILE . '"', str_replace('\/', '/', $explanation));
        $this->assertStringContainsString('would select it through ' . self::FILE . ', but withdraws the selection', $this->explain('tests/Unit/LimitProviderTest.php'));
    }

    /** @return Iterator<string, array{array<string, string>, ?string}> */
    public static function codeThatAProviderRuns(): Iterator
    {
        $provider = static fn (string $boot, string $members = ''): string => "<?php\nnamespace App\\Providers;\n\nuse App\\Support\\ShopLimits;\nuse App\\Support\\ReadsShopLimit;\nuse App\\Support\\ShopSettings;\nuse App\\Support\\ShopFacade;\nuse App\\Support\\ShopContract;\nuse App\\Actions\\ApplyShopLimits;\n\nfinal class LimitProvider extends \\Illuminate\\Support\\ServiceProvider\n{\n{$members}    public function register(): void\n    {\n        {$boot}\n    }\n}\n";
        $limits = "<?php\nnamespace App\\Support;\n\nfinal class ShopLimits\n{\n    public static function apply(): void\n    {\n        config(['app.limit' => config('shop.limit')]);\n    }\n}\n";
        $settings = "<?php\nnamespace App\\Support;\n\nfinal class ShopSettings\n{\n    public function load(): void\n    {\n        ShopLimits::apply();\n    }\n}\n";
        $trait = static fn (string $line): string => "<?php\nnamespace App\\Support;\n\ntrait ReadsShopLimit\n{\n    public function boot(): void\n    {\n        {$line}\n    }\n}\n";
        $file = 'app/Support/ShopLimits.php';

        yield 'a trait of the provider' => [[self::FILE => $provider('', "    use ReadsShopLimit;\n\n"), 'app/Support/ReadsShopLimit.php' => $trait("config(['app.limit' => config('shop.limit')]);")], 'app/Support/ReadsShopLimit.php'];
        yield 'a class that the provider calls' => [[self::FILE => $provider('ShopLimits::apply();'), $file => $limits], $file];
        yield 'a class that the trait of the provider calls' => [[self::FILE => $provider('', "    use ReadsShopLimit;\n\n"), 'app/Support/ReadsShopLimit.php' => $trait('ShopLimits::apply();'), $file => $limits], $file];
        yield 'a class at two calls from the provider' => [[self::FILE => $provider('new ShopSettings()->load();'), 'app/Support/ShopSettings.php' => $settings, $file => $limits], $file];
        yield 'a class that the container makes for the provider' => [[self::FILE => $provider('$this->app->make(ShopLimits::class)->apply();'), $file => $limits], $file];
        yield 'a class that the provider constructs' => [[self::FILE => $provider('new \\App\\Support\\ShopStarter();'), 'app/Support/ShopStarter.php' => str_replace('static function apply', 'function __construct', str_replace('(): void', '()', str_replace('ShopLimits', 'ShopStarter', $limits)))], 'app/Support/ShopStarter.php'];
        yield 'a class whose child the provider calls' => [[self::FILE => $provider('\\App\\Support\\ShopDefaults::apply();'), 'app/Support/ShopDefaults.php' => "<?php\nnamespace App\\Support;\n\nfinal class ShopDefaults extends ShopBase\n{\n}\n", 'app/Support/ShopBase.php' => str_replace('final class ShopLimits', 'abstract class ShopBase', $limits)], 'app/Support/ShopBase.php'];
        yield 'a class behind a facade' => [[self::FILE => $provider('ShopFacade::apply();'), 'app/Support/ShopFacade.php' => "<?php\nnamespace App\\Support;\n\nfinal class ShopFacade extends \\Illuminate\\Support\\Facades\\Facade\n{\n    protected static function getFacadeAccessor(): string\n    {\n        return ShopRules::class;\n    }\n}\n", 'app/Support/ShopRules.php' => str_replace('static ', '', str_replace('ShopLimits', 'ShopRules', $limits))], 'app/Support/ShopRules.php'];
        yield 'a class behind an interface' => [[self::FILE => $provider('$this->app->make(ShopContract::class)->apply();'), 'app/Support/ShopContract.php' => "<?php\nnamespace App\\Support;\n\ninterface ShopContract\n{\n    public function apply(): void;\n}\n", 'app/Support/ShopPolicyLimits.php' => str_replace(['static ', 'class ShopPolicyLimits'], ['', 'class ShopPolicyLimits implements ShopContract'], str_replace('ShopLimits', 'ShopPolicyLimits', $limits))], 'app/Support/ShopPolicyLimits.php'];
        yield 'a class whose constant holds the key' => [[self::FILE => $provider("config(['app.limit' => config(\\App\\Support\\ShopKeys::KEY)]);"), 'app/Support/ShopKeys.php' => "<?php\nnamespace App\\Support;\n\nfinal class ShopKeys\n{\n    public const string KEY = 'shop.limit';\n}\n"], 'app/Support/ShopKeys.php'];
        yield 'a class that the provider only binds' => [[self::FILE => $provider('$this->app->singleton(ApplyShopLimits::class);'), 'app/Actions/ApplyShopLimits.php' => str_replace(['App\\Support', 'class ShopLimits'], ['App\\Actions', 'class ApplyShopLimits'], $limits)], null];
        $named = static fn (string $class, string $body, string $declaration = 'final class'): string => "<?php\nnamespace App\\Support;\n\n{$declaration} {$class}\n{\n{$body}}\n";
        $reads = "    public function handle(): void\n    {\n        config('shop.limit');\n    }\n";
        yield 'a class of which the provider reads another constant' => [[self::FILE => $provider("config(['app.name' => \\App\\Support\\ShopNames::NAME]);"), 'app/Support/ShopNames.php' => $named('ShopNames', "    public const string NAME = 'Shop';\n\n" . $reads)], null];
        yield 'an enum case that holds the key' => [[self::FILE => $provider("config(['app.limit' => config(\\App\\Support\\ShopMode::Limit->value)]);"), 'app/Support/ShopMode.php' => $named('ShopMode: string', "    /* The\n       limit. */\n    case Limit = 'shop.limit';\n    case Name = 'name';\n", 'enum')], 'app/Support/ShopMode.php'];
        yield 'a class whose parent method the provider runs through another child' => [[
            self::FILE => $provider('new \\App\\Support\\ShopSecond()->handle();'),
            'app/Support/ShopTask.php' => $named('ShopTask', "    public function handle(): void\n    {\n    }\n", 'abstract class'),
            'app/Support/ShopFirst.php' => $named('ShopFirst extends ShopTask', $reads),
            'app/Support/ShopSecond.php' => $named('ShopSecond extends ShopTask', "    public function handle(): void\n    {\n        parent::handle();\n    }\n"),
        ], null];
        yield 'a class that no provider names' => [[self::FILE => $provider(''), $file => $limits], null];
    }

    /** @param  array<string, string>  $files */
    #[Test]
    #[DataProvider('codeThatAProviderRuns')]
    public function a_changed_config_key_that_a_provider_reads_through_other_code_withdraws_the_selection(array $files, ?string $reader): void
    {
        // An edge to a class that does not load is not drawn. PHP keeps the first class it loads under
        // a name, so each row that changes a class gives it a name of its own.
        $this->autoload('App\\Support\\Shop', 'app/Support/Shop');
        $config = static fn (int $limit): string => "<?php\nreturn [\n    'limit' => {$limit},\n];\n";
        $this->write('tests/Feature/ShopTest.php', "<?php\nit('has a limit', fn () => expect(config('shop.limit'))->toBe(20));\n");
        array_map($this->write(...), array_keys($files), array_values($files));
        $this->change(['config/shop.php' => [$config(10), $config(20)]]);

        $this->assertSame($reader === null ? 0 : 2, $this->select()['exit']);

        if ($reader !== null) {
            $this->assertStringContainsString($reader . ' names it, and each test that boots the app runs it through ' . self::FILE, $this->explain('tests/Feature/ShopTest.php'));
        }
    }

    /** @return Iterator<string, array{string, string}> */
    public static function filesOfFunctions(): Iterator
    {
        yield 'a function that the provider calls' => ['shop_limit();', "<?php\n\nfunction shop_limit(): mixed\n{\n    return config('shop.limit');\n}\n"];
        yield 'a file that the provider includes' => ["require __DIR__ . '/../Support/helpers.php';", "<?php\n\nconfig(['app.limit' => config('shop.limit')]);\n"];
    }

    #[Test]
    #[DataProvider('filesOfFunctions')]
    public function a_changed_config_key_that_a_file_without_a_class_reads_withdraws_the_selection(string $line, string $helpers): void
    {
        $this->write(self::FILE, $this->provider('10', members: "    public function register(): void\n    {\n        {$line}\n    }\n\n"));
        $this->write('app/Support/helpers.php', $helpers);
        $this->write('tests/Feature/ShopTest.php', "<?php\nit('has a limit', fn () => expect(config('shop.limit'))->toBe(20));\n");
        $this->change(['config/shop.php' => ["<?php\nreturn [\n    'limit' => 10,\n];\n", "<?php\nreturn [\n    'limit' => 20,\n];\n"]]);

        $this->assertSame(2, $this->select()['exit']);
        $this->assertStringContainsString('app/Support/helpers.php names it, and the analysis cannot place that file', $this->explain('tests/Feature/ShopTest.php'));
    }

    /** @return Iterator<string, array{0: string, 1: bool, 2?: string}> */
    public static function pathsInAProvider(): Iterator
    {
        yield 'the file' => ["base_path('stubs/limits/shop.txt')", false];
        yield 'the file from the directory of the provider' => ["__DIR__ . '/../../stubs/limits/shop.txt'", false];
        yield 'the start of its path' => ["base_path('stubs/limits/' . \$name)", false];
        yield 'an interpolated path' => ['base_path("stubs/{$name}")', false];
        yield 'its directory' => ["base_path('stubs/limits')", false];
        yield 'the top directory' => ["base_path('stubs')", false];
        yield 'the top directory from the directory of the provider' => ["__DIR__ . '/../../stubs'", false];
        yield 'the top directory through the container' => ["\$this->app->basePath(path: 'stubs')", false];
        yield 'the top directory after a call' => ["base_path() . '/stubs'", false];
        yield 'the top directory after a slash' => ["base_path('/stubs')", false];
        yield 'the top directory after a parent directory' => ["dirname(__DIR__, 2) . '/stubs'", false];
        yield 'a glob' => ["glob(base_path('stubs/limits/*.txt'))", false];
        yield 'a format' => ["sprintf(base_path('stubs/limits/%s.txt'), 'shop')", false];
        yield 'a file in the root' => ["base_path('prices.json')", false, 'prices.json'];
        yield 'a file in the root from the directory of the provider' => ["__DIR__ . '/../../prices.json'", false, 'prices.json'];
        yield 'a file in the root in a comment' => ["10] /* 'prices.json' */ + [", true, 'prices.json'];
        yield 'a resource' => ["resource_path('tables/prices.json')", false, 'resources/tables/prices.json'];
        yield 'a resource from the root' => ["base_path('resources/tables/prices.json')", false, 'resources/tables/prices.json'];
        yield 'a directory of resources from the root' => ["base_path('resources/tables')", false, 'resources/tables/prices.json'];
        yield 'a public file after a call' => ["public_path() . '/tables/prices.json'", false, 'public/tables/prices.json'];
        yield 'a public file' => ["public_path('tables/prices.json')", false, 'public/tables/prices.json'];
        yield 'another file in the directory' => ["base_path('stubs/limits/other.txt')", true];
        yield 'a word that is the name of the directory' => ["['stubs' => 'https://example.com/stubs/limits/shop.txt']", true];
    }

    #[Test]
    #[DataProvider('pathsInAProvider')]
    public function a_changed_file_outside_the_app_that_a_provider_names_withdraws_the_selection(string $path, bool $determinable, string $file = 'stubs/limits/shop.txt'): void
    {
        $this->write(self::FILE, $this->provider("[{$path}]"));
        $this->write('tests/Feature/StubTest.php', "<?php\nit('reads', fn () => file_get_contents(base_path('{$file}')));\n");
        $this->change([$file => ["10\n", "20\n"]]);

        $this->assertSame([
            'exit' => $determinable ? 0 : 2,
            'tests' => $determinable ? ['tests/Feature/StubTest.php'] : [],
            'reasons' => $determinable ? [] : ['changed file(s) no analysis reads can change test results: ' . $file],
        ], $this->select());
    }

    /** @return Iterator<string, array{string, int}> */
    public static function seedersInAProvider(): Iterator
    {
        yield 'the seeder' => ['new PostSeeder()->run();', 2];
        yield 'the default seeder that calls it' => ["Artisan::call('db:seed');", 2];
        yield 'another seeder that calls it' => ['new CatalogSeeder()->run();', 2];
        yield 'comments' => ['// PostSeeder fills this through db:seed --seed.', 0];
    }

    #[Test]
    #[DataProvider('seedersInAProvider')]
    public function a_changed_seeder_that_a_provider_runs_withdraws_the_selection(string $line, int $exit): void
    {
        $seeder = static fn (string $title): string => "<?php\nnamespace Database\\Seeders;\n\nclass PostSeeder\n{\n    public string \$title = '{$title}';\n}\n";
        $this->write('database/seeders/DatabaseSeeder.php', "<?php\nnamespace Database\\Seeders;\n\nclass DatabaseSeeder\n{\n    public function run(): void\n    {\n        \$this->call([PostSeeder::class]);\n    }\n}\n");
        $this->write(self::FILE, "<?php\nnamespace App\\Providers;\n\nfinal class LimitProvider extends \\Illuminate\\Support\\ServiceProvider\n{\n    public function boot(): void\n    {\n        {$line}\n    }\n}\n");
        $this->write('database/seeders/CatalogSeeder.php', "<?php\nnamespace Database\\Seeders;\n\nclass CatalogSeeder\n{\n    public function run(): void\n    {\n        \$this->call([PostSeeder::class]);\n    }\n}\n");
        $this->write('tests/Unit/LimitProviderTest.php', "<?php\nuse App\\Providers\\LimitProvider;\n\nit('boots', fn () => new LimitProvider(app())->boot());\n");
        $this->write('tests/Feature/PostTest.php', "<?php\nit('seeds', fn () => \$this->seed(PostSeeder::class));\n");
        $this->change(['database/seeders/PostSeeder.php' => [$seeder('a'), $seeder('b')]]);

        $this->assertSame($exit, $this->select()['exit']);
    }

    /** @return Iterator<string, array{0: string, 1?: array<string, mixed>}> */
    public static function classesThatLeaveTheApp(): Iterator
    {
        yield 'a provider' => ['\\Illuminate\\Support\\ServiceProvider'];
        yield 'another class' => ['\\Illuminate\\Support\\Fluent'];
        yield 'a provider, with only the new path in the diff' => ['\\Illuminate\\Support\\ServiceProvider', ['--diff-path' => ['legacy/']]];
    }

    /** @param  array<string, mixed>  $options */
    #[Test]
    #[DataProvider('classesThatLeaveTheApp')]
    public function a_class_that_moves_out_of_the_app_withdraws_the_selection(string $parent, array $options = []): void
    {
        $source = $this->provider('10', $parent);
        $this->write('legacy/LimitProvider.php', $source);
        $this->fakeDiff([self::FILE => $source], 'diff --git a/' . self::FILE . " b/legacy/LimitProvider.php\nsimilarity index 100%\nrename from " . self::FILE . "\nrename to legacy/LimitProvider.php\n");

        $result = $this->select($options);

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString(self::FILE, implode("\n", $result['reasons']));
    }

    #[Test]
    public function a_changed_factory_that_a_seeder_of_a_provider_builds_with_withdraws_the_selection(): void
    {
        $factory = static fn (string $title): string => "<?php\nnamespace Database\\Factories;\n\nfinal class PostFactory extends \\Illuminate\\Database\\Eloquent\\Factories\\Factory\n{\n    protected \$model = \\App\\Models\\Post::class;\n\n    public function definition(): array\n    {\n        return ['title' => '{$title}'];\n    }\n}\n";
        $this->write('database/seeders/PostSeeder.php', "<?php\nnamespace Database\\Seeders;\n\nuse App\\Models\\Post;\n\nclass PostSeeder\n{\n    public function run(): void\n    {\n        Post::factory()->create();\n    }\n}\n");
        $this->write(self::FILE, $this->provider('new PostSeeder()->run()'));
        $this->write('tests/Unit/LimitProviderTest.php', "<?php\nuse App\\Providers\\LimitProvider;\n\nit('boots', fn () => new LimitProvider(app())->boot());\n");
        $this->change(['database/factories/PostFactory.php' => [$factory('a'), $factory('b')]]);

        $this->assertSame(2, $this->select()['exit']);
        $this->assertStringContainsString(self::FILE . ' names it, and each test that boots the app runs that service provider', $this->explain('tests/Unit/LimitProviderTest.php'));
    }

    #[Test]
    public function a_seeder_or_a_fixture_directory_that_a_provider_names_keeps_the_selection(): void
    {
        $this->write(self::FILE, $this->provider("'https://example.com/orders/list'", members: "    // PostSeeder fills this.\n"));
        $this->write('tests/Feature/OrderTest.php', "<?php\nit('reads', function () {\n    \$this->seed(PostSeeder::class);\n    file_get_contents('tests/Fixtures/orders/one.json');\n});\n");
        $seeder = static fn (string $title): string => "<?php\nnamespace Database\\Seeders;\n\nclass PostSeeder\n{\n    public string \$title = '{$title}';\n}\n";
        $this->change(['tests/Fixtures/orders/one.json' => ["1\n", "2\n"], 'database/seeders/PostSeeder.php' => [$seeder('a'), $seeder('b')]]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/OrderTest.php'], 'reasons' => []], $this->select());
    }
}
