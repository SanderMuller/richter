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
        $this->assertStringContainsString('"cause": "provider"', $this->explain('tests/Feature/ShopTest.php', ['--json' => true]));
        $this->assertStringContainsString('would select it through ' . self::FILE . ', but withdraws the selection', $this->explain('tests/Unit/LimitProviderTest.php'));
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
