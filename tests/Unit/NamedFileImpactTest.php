<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Analysis\AffectedTests;
use SanderMuller\Richter\Analysis\TestReferenceIndex;
use SanderMuller\Richter\Analysis\UnreadFileImpact;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Tests\TestCase;

/**
 * Changed files that are reached by name: a config file through its key, a seeder through its
 * class, any other file through the directory it is in. Over a temp project, because the answer is
 * who names the file.
 */
final class NamedFileImpactTest extends TestCase
{
    private const string READER = 'app/Services/Pricing.php';

    private string $projectRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projectRoot = sys_get_temp_dir() . '/richter-named-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        new Filesystem()->deleteDirectory($this->projectRoot);
        parent::tearDown();
    }

    /**
     * @param  list<string>  $changed
     * @param  array<string, string>  $project  path => source
     * @param  array<string, list<string>|null>  $configKeys  a changed config file => its changed keys
     * @return array{selected: list<string>, vetoed: list<string>, readers: list<string>, withheld: array<string, list<array{file: string, via: string, blockers: list<array{file: string, cause: string, provider?: string}>, reader?: string}>>}
     */
    private function assess(array $changed, array $project, array $configKeys = []): array
    {
        $index = new TestReferenceIndex();

        foreach ($project as $path => $source) {
            File::ensureDirectoryExists(dirname("{$this->projectRoot}/{$path}"));
            File::put("{$this->projectRoot}/{$path}", $source);

            if (str_starts_with($path, 'tests/')) {
                $index->addSource($source, $path);
            }
        }

        // Every app file of the project has one node, so a reader can be analysed.
        $nodes = [];

        foreach (array_keys($project) as $path) {
            if (str_starts_with($path, 'app/') && ! str_contains($path, 'Unplaced')) {
                $nodes['App\\' . str_replace('/', '\\', substr($path, 4, -4)) . '::handle'] = ['file' => $path];
            }
        }

        $graph = new CodeGraph(
            array_map(static fn (string $node): array => ['source' => 'route::GET::/x', 'target' => $node, 'type' => 'call'], array_keys($nodes)),
            hasUnparseableFiles: false,
            nodeMetadata: $nodes,
        );

        $impact = UnreadFileImpact::assess(
            $changed,
            static fn (): TestReferenceIndex => $index,
            static fn (): CodeGraph => $graph,
            static fn (string $file): ?string => $project[$file] ?? null,
            $this->projectRoot,
            configKeys: $configKeys,
        );

        return ['selected' => array_keys($impact['selected']), 'vetoed' => $impact['vetoed'], 'readers' => array_keys($impact['readers']), 'withheld' => $impact['withheld'] ?? []];
    }

    #[Test]
    public function a_config_file_the_application_owns_reaches_the_code_and_the_tests_that_name_its_key(): void
    {
        $impact = $this->assess(['config/plans.php'], [
            'config/plans.php' => "<?php\nreturn ['basic' => ['price' => 10]];\n",
            self::READER => "<?php\nnamespace App\\Services;\nfinal class Pricing\n{\n    public function handle(): int { return config('plans.basic.price'); }\n}\n",
            'app/Services/Typed.php' => "<?php\nnamespace App\\Services;\nfinal class Typed\n{\n    public function handle(): int { return config()->integer(\"plans.{\$this->plan}.price\"); }\n}\n",
            'app/Services/Other.php' => "<?php\nnamespace App\\Services;\nfinal class Other\n{\n    public function handle(): string { return config('planning.mode'); }\n}\n",
            'tests/Feature/PlanTest.php' => "<?php\nconfig(['plans.basic.price' => 5]);\n",
            'tests/Feature/WholeFileTest.php' => "<?php\n\$all = config('plans');\n",
            'tests/Feature/UnrelatedTest.php' => "<?php\nconfig(['planning.mode' => 'x']);\n",
            'tests/Feature/WordTest.php' => "<?php\n\$menu = ['plans' => 'Plans'];\n",
            'tests/Feature/FacadeTest.php' => "<?php\n\$all = \\Config::get('plans');\n",
            'tests/Feature/RepositoryTest.php' => "<?php\n\$all = config()->array('plans');\n",
            'tests/Feature/InjectedTest.php' => "<?php\n\$all = \$this->config->get('plans');\n",
            'bootstrap/cache/config.php' => "<?php\nreturn ['plans' => ['basic' => 1], 'x' => 'plans.basic'];\n",
        ]);

        $this->assertSame([], $impact['vetoed']);
        $this->assertEqualsCanonicalizing(['tests/Feature/PlanTest.php', 'tests/Feature/WholeFileTest.php', 'tests/Feature/FacadeTest.php', 'tests/Feature/RepositoryTest.php', 'tests/Feature/InjectedTest.php'], $impact['selected']);
        $this->assertEqualsCanonicalizing([self::READER, 'app/Services/Typed.php'], $impact['readers']);
    }

    #[Test]
    public function a_config_file_with_known_changed_keys_reaches_only_what_reads_them(): void
    {
        $impact = $this->assess(['config/plans.php', 'config/shop.php'], [
            'tests/Feature/PlanTest.php' => "<?php\nconfig(['plans.ops.limit' => 5]);\n",
            'tests/Feature/ShopTest.php' => "<?php\nconfig(['shop.ops.limit' => 5]);\n",
            'tests/Feature/OtherKeyTest.php' => "<?php\nconfig(['plans.ledger.disk' => 'x', 'shop.ledger.disk' => 'x']);\n",
        ], ['config/plans.php' => ['ops.limit'], 'config/shop.php' => ['ops.limit']]);

        $this->assertSame([], $impact['vetoed']);
        $this->assertEqualsCanonicalizing(['tests/Feature/PlanTest.php', 'tests/Feature/ShopTest.php'], $impact['selected']);
    }

    #[Test]
    public function a_changed_key_named_only_in_a_comment_of_an_unplaced_file_withdraws_the_selection(): void
    {
        $impact = $this->assess(['config/plans.php'], [
            'tests/Feature/PlanTest.php' => "<?php\nconfig(['plans.ops.limit' => 5]);\n",
            'bootstrap/providers.php' => "<?php\n// reads 'plans.ops.mode' at boot\nreturn [];\n",
        ], ['config/plans.php' => ['ops.limit', 'ops.mode']]);

        $this->assertSame(['config/plans.php'], $impact['vetoed']);
    }

    #[Test]
    public function a_fixture_with_a_hash_in_its_name_is_still_answered(): void
    {
        $impact = $this->assess(['tests/Fixtures/reports/report#1.json'], [
            'tests/Feature/ReportTest.php' => "<?php\n\$json = file_get_contents(__DIR__ . '/../Fixtures/reports/report#1.json');\n",
        ], ['config/plans.php' => ['ops.limit']]);

        $this->assertSame([], $impact['vetoed']);
        $this->assertSame(['tests/Feature/ReportTest.php'], $impact['selected']);
    }

    #[Test]
    public function a_nested_config_file_is_read_by_its_dotted_key(): void
    {
        $impact = $this->assess(['config/sso/acme.php'], [
            self::READER => "<?php\nnamespace App\\Services;\nfinal class Pricing\n{\n    public function handle(): string { return config('sso.acme.entity'); }\n}\n",
        ]);

        $this->assertSame([self::READER], $impact['readers']);
    }

    /** @return Iterator<string, array{array<string, string>}> */
    public static function configFilesThatCannotBeMapped(): Iterator
    {
        $reader = "<?php\nnamespace App\\Services;\nfinal class Pricing\n{\n    public function handle(): int { return config('plans.basic'); }\n}\n";

        yield 'a package ships a config file of that name' => [[
            'vendor/acme/billing/config/plans.php' => "<?php\nreturn [];\n",
            self::READER => $reader,
        ]];
        yield 'a package provider merges its config under the key' => [[
            'vendor/acme/billing/src/BillingServiceProvider.php' => "<?php\n\$this->mergeConfigFrom(__DIR__ . '/../config/config.php', 'plans');\n",
            self::READER => $reader,
        ]];
        yield 'a package provider publishes to that name' => [[
            'vendor/acme/billing/src/BillingServiceProvider.php' => "<?php\n\$this->publishes([__DIR__ . '/../stubs/billing.php' => config_path('plans.php')]);\n",
            self::READER => $reader,
        ]];
        yield 'a class under another autoload path names the key' => [[
            self::READER => $reader,
            'composer.json' => '{"autoload": {"psr-4": {"Modules\\\\": "modules/"}}}',
            'modules/Billing/Plan.php' => "<?php\nnamespace Modules\\Billing;\nfinal class Plan\n{\n    public function price(): int { return config('plans.basic'); }\n}\n",
        ]];
        yield 'a Composer files entry names the key' => [[
            self::READER => $reader,
            'composer.json' => '{"autoload": {"files": ["helpers/plans.php"]}}',
            'helpers/plans.php' => "<?php\nfunction basicPlan(): int { return config('plans.basic'); }\n",
        ]];
        yield 'a view in a directory called cache names the key' => [[
            self::READER => $reader,
            'resources/views/cache/plans.blade.php' => "<p>{{ config('plans.basic') }}</p>\n",
        ]];
        yield 'nothing names the key' => [[
            self::READER => "<?php\nnamespace App\\Services;\nfinal class Pricing\n{\n    public function handle(): mixed { return config(\$this->key); }\n}\n",
        ]];
        yield 'a route file names the key' => [[
            self::READER => $reader,
            'routes/web.php' => "<?php\nRoute::get('/plans', fn () => config('plans.basic'));\n",
        ]];
        yield 'a view names the key' => [[
            self::READER => $reader,
            'resources/views/plans.blade.php' => "<p>{{ config('plans.basic') }}</p>\n",
        ]];
        yield 'another config file names the key' => [[
            self::READER => $reader,
            'config/billing.php' => "<?php\nreturn ['default' => config('plans.basic')];\n",
        ]];
        yield 'a test support file with no user names the key' => [[
            self::READER => $reader,
            'tests/Support/PlanHelpers.php' => "<?php\nfunction basicPlan(): array { return config('plans.basic'); }\n",
        ]];
    }

    #[Test]
    public function richters_own_config_file_reaches_no_test_when_nothing_names_it(): void
    {
        $impact = $this->assess(['config/richter.php'], [
            'config/richter.php' => "<?php\nreturn ['tests' => ['subprocess_scripts' => ['tests/Support/child.php']]];\n",
            'vendor/sandermuller/richter/config/richter.php' => "<?php\nreturn ['tests' => ['subprocess_scripts' => []]];\n",
            'tests/Feature/PlanTest.php' => "<?php\nit('prices', fn () => expect(config('plans.basic'))->toBe(10));\n",
        ]);

        $this->assertSame([], $impact['vetoed']);
        $this->assertSame([], $impact['selected']);
    }

    #[Test]
    public function richters_own_config_file_reaches_a_test_that_runs_a_richter_command(): void
    {
        $impact = $this->assess(['config/richter.php'], [
            'config/richter.php' => "<?php\nreturn ['tests' => ['subprocess_scripts' => ['tests/Support/child.php']]];\n",
            'vendor/sandermuller/richter/config/richter.php' => "<?php\nreturn ['tests' => ['subprocess_scripts' => []]];\n",
            'tests/Feature/SelectionTest.php' => "<?php\nit('selects', fn () => \$this->artisan('richter:affected-tests')->assertOk());\n",
        ]);

        $this->assertSame([], $impact['vetoed']);
        $this->assertSame(['tests/Feature/SelectionTest.php'], $impact['selected']);
    }

    /** @param  array<string, string>  $project */
    #[Test]
    #[DataProvider('configFilesThatCannotBeMapped')]
    public function a_config_file_whose_readers_cannot_all_be_named_withdraws_the_selection(array $project): void
    {
        $impact = $this->assess(['config/plans.php'], $project);

        $this->assertSame(['config/plans.php'], $impact['vetoed']);
        $this->assertSame([], $impact['selected']);
        $this->assertSame([], $impact['readers']);
    }

    #[Test]
    public function a_config_key_a_support_trait_names_reaches_the_tests_that_use_the_trait(): void
    {
        $impact = $this->assess(['config/plans.php'], [
            'tests/Support/UsesPlans.php' => "<?php\nnamespace Tests\\Support;\ntrait UsesPlans\n{\n    protected function basic(): array { return config('plans.basic'); }\n}\n",
            'tests/Feature/PlanTest.php' => "<?php\nnamespace Tests\\Feature;\nfinal class PlanTest\n{\n    use \\Tests\\Support\\UsesPlans;\n}\n",
        ]);

        $this->assertSame([], $impact['vetoed']);
        $this->assertSame(['tests/Feature/PlanTest.php'], $impact['selected']);
    }

    #[Test]
    public function a_seeder_reaches_the_tests_and_the_code_that_name_it(): void
    {
        $impact = $this->assess(['database/seeders/PlanSeeder.php'], [
            'database/seeders/PlanSeeder.php' => "<?php\nnamespace Database\\Seeders;\nfinal class PlanSeeder {}\n",
            'tests/Feature/PlanTest.php' => "<?php\nuse Database\\Seeders\\PlanSeeder;\n\$this->seed(PlanSeeder::class);\n",
            'tests/Feature/OtherTest.php' => "<?php\n\$this->seed(\\Database\\Seeders\\TagSeeder::class);\n",
            self::READER => "<?php\nnamespace App\\Services;\nfinal class Pricing\n{\n    public function handle(): void { \\Artisan::call('db:seed', ['--class' => \\Database\\Seeders\\PlanSeeder::class]); }\n}\n",
        ]);

        $this->assertSame([], $impact['vetoed']);
        $this->assertSame(['tests/Feature/PlanTest.php'], $impact['selected']);
        $this->assertSame([self::READER], $impact['readers']);
    }

    #[Test]
    public function a_seeder_the_default_seeder_calls_reaches_the_tests_that_seed_by_default(): void
    {
        $impact = $this->assess(['database/seeders/PlanSeeder.php'], [
            'database/seeders/PlanSeeder.php' => "<?php\nnamespace Database\\Seeders;\nfinal class PlanSeeder {}\n",
            'database/seeders/CatalogSeeder.php' => "<?php\nnamespace Database\\Seeders;\nfinal class CatalogSeeder\n{\n    public function run(): void { \$this->call(PlanSeeder::class); }\n}\n",
            'database/seeders/DatabaseSeeder.php' => "<?php\nnamespace Database\\Seeders;\nfinal class DatabaseSeeder\n{\n    public function run(): void { \$this->call([CatalogSeeder::class]); }\n}\n",
            'tests/Feature/SeededTest.php' => "<?php\nfinal class SeededTest\n{\n    protected \$seed = true;\n}\n",
            'tests/Feature/CallsSeedTest.php' => "<?php\n\$this->seed();\n",
            'tests/Feature/CatalogTest.php' => "<?php\n\$this->seed(\\Database\\Seeders\\CatalogSeeder::class);\n",
            'tests/Feature/PlainTest.php' => "<?php\n\$this->get('/');\n",
            // Words, not runs: a migration and a model that hold `seed` say nothing about a test.
            'database/migrations/2026_01_01_000000_add_seed.php' => "<?php\n\$table->boolean('reseed'); // run with --seed\n",
            'tests/Feature/RandomTest.php' => "<?php\n\$dice = new Dice(seed: true);\n",
        ]);

        $this->assertSame([], $impact['vetoed']);
        $this->assertEqualsCanonicalizing(['tests/Feature/SeededTest.php', 'tests/Feature/CallsSeedTest.php', 'tests/Feature/CatalogTest.php'], $impact['selected']);
    }

    #[Test]
    public function a_test_case_that_overrides_should_seed_runs_the_default_seeder(): void
    {
        $impact = $this->assess(['database/seeders/DatabaseSeeder.php'], [
            'database/seeders/DatabaseSeeder.php' => "<?php\nnamespace Database\\Seeders;\nfinal class DatabaseSeeder {}\n",
            'tests/Feature/SeededTest.php' => "<?php\nfinal class SeededTest\n{\n    protected function shouldSeed(): bool { return true; }\n}\n",
        ]);

        $this->assertSame(['tests/Feature/SeededTest.php'], $impact['selected']);
    }

    #[Test]
    public function a_fixture_reaches_the_tests_that_name_it_or_its_directory(): void
    {
        $impact = $this->assess(['tests/Fixtures/prices/basic.json'], [
            'tests/Feature/ByNameTest.php' => "<?php\n\$json = fixture('basic.json');\n",
            'tests/Feature/ByDirectoryTest.php' => "<?php\nforeach (glob(__DIR__ . '/../Fixtures/prices/*.json') as \$file) {}\n",
            'tests/Feature/OtherTest.php' => "<?php\n\$json = fixture('premium.json');\n",
        ]);

        $this->assertSame([], $impact['vetoed']);
        $this->assertEqualsCanonicalizing(['tests/Feature/ByNameTest.php', 'tests/Feature/ByDirectoryTest.php'], $impact['selected']);
    }

    #[Test]
    public function a_path_to_another_file_of_the_directory_does_not_name_the_changed_one(): void
    {
        $impact = $this->assess(['tests/Fixtures/prices/basic.json'], [
            'tests/Fixtures/prices/basic.json' => '{}',
            'tests/Fixtures/prices/premium.json' => '{}',
            'tests/Feature/BasicTest.php' => "<?php\n\$json = file_get_contents(base_path('tests/Fixtures/prices/basic.json'));\n",
            'tests/Feature/PremiumTest.php' => "<?php\n\$json = file_get_contents(base_path('tests/Fixtures/prices/premium.json'));\n",
            'tests/Feature/InterpolatedTest.php' => "<?php\n\$json = file_get_contents(__DIR__ . \"/../Fixtures/prices/{\$plan}.json\");\n",
            'tests/Feature/SplitTest.php' => "<?php\n\$json = file_get_contents(base_path('tests/Fixtures/prices/bas' . 'ic.json'));\n",
            'tests/Feature/FormattedTest.php' => "<?php\n\$json = file_get_contents(sprintf('tests/Fixtures/prices/%s.json', \$plan));\n",
            self::READER => "<?php\nnamespace App\\Services;\n// Its shape: tests/Fixtures/prices/premium.json.\nfinal class Pricing\n{\n    public function handle(): void {}\n}\n",
        ]);

        $this->assertSame([], $impact['vetoed']);
        $this->assertSame([], $impact['readers']);
        $this->assertEqualsCanonicalizing([
            'tests/Feature/BasicTest.php',
            'tests/Feature/InterpolatedTest.php',
            'tests/Feature/SplitTest.php',
            'tests/Feature/FormattedTest.php',
        ], $impact['selected']);
    }

    #[Test]
    public function a_path_to_a_file_of_the_directory_that_refers_to_the_changed_one_still_names_it(): void
    {
        $impact = $this->assess(['tests/Schemas/address.json'], [
            'tests/Schemas/address.json' => '{}',
            'tests/Schemas/shared/point.json' => '{"$ref": "../address.json"}',
            'tests/Schemas/order.json' => '{"$ref": "shared/point.json"}',
            'tests/Schemas/item.json' => '{}',
            'tests/Feature/AddressTest.php' => "<?php\n\$schema = base_path('tests/Schemas/address.json');\n",
            'tests/Feature/OrderTest.php' => "<?php\n\$schema = base_path('tests/Schemas/order.json');\n",
            'tests/Feature/ItemTest.php' => "<?php\n\$schema = base_path('tests/Schemas/item.json');\n",
        ]);

        $this->assertSame([], $impact['vetoed']);
        $this->assertEqualsCanonicalizing(['tests/Feature/AddressTest.php', 'tests/Feature/OrderTest.php'], $impact['selected']);
    }

    #[Test]
    public function every_path_into_the_directory_names_the_changed_file_when_the_data_files_are_too_large_to_read(): void
    {
        $impact = $this->assess(['tests/Fixtures/prices/basic.json'], [
            'tests/Fixtures/prices/basic.json' => '{}',
            'tests/Fixtures/prices/premium.json' => '{}',
            'tests/Fixtures/media/video.bin' => str_repeat('0', 32_000_001),
            'tests/Feature/PremiumTest.php' => "<?php\n\$json = file_get_contents(base_path('tests/Fixtures/prices/premium.json'));\n",
        ]);

        $this->assertSame(['tests/Feature/PremiumTest.php'], $impact['selected']);
    }

    #[Test]
    public function every_path_into_the_directory_names_the_changed_file_when_its_files_are_too_many_to_list(): void
    {
        $project = [
            'tests/Fixtures/prices/basic.json' => '{}',
            'tests/Feature/PremiumTest.php' => "<?php\n\$json = file_get_contents(base_path('tests/Fixtures/prices/premium-0.json'));\n",
        ];

        foreach (range(0, 99) as $i) {
            $project['tests/Fixtures/prices/premium-' . $i . str_repeat('x', 120) . '.json'] = '{}';
        }

        $project['tests/Fixtures/prices/premium-0.json'] = '{}';

        $impact = $this->assess(['tests/Fixtures/prices/basic.json'], $project);

        $this->assertSame(['tests/Feature/PremiumTest.php'], $impact['selected']);
    }

    #[Test]
    public function a_file_whose_name_begins_the_changed_one_does_not_hide_a_path_to_it(): void
    {
        $impact = $this->assess(['tests/Fixtures/prices/basic.json.dist'], [
            'tests/Fixtures/prices/basic.json' => '{}',
            'tests/Fixtures/prices/basic.json.dist' => '{}',
            'tests/Feature/SuffixTest.php' => "<?php\n\$json = file_get_contents(base_path('tests/Fixtures/prices/basic.json' . \$suffix));\n",
        ]);

        $this->assertSame([], $impact['vetoed']);
        $this->assertSame(['tests/Feature/SuffixTest.php'], $impact['selected']);
    }

    #[Test]
    public function a_fixture_a_support_file_with_top_level_code_reads_withdraws_the_selection(): void
    {
        $impact = $this->assess(['tests/Fixtures/prices/basic.json'], [
            'tests/Fixtures/prices/basic.json' => '{}',
            'tests/Support/worker.php' => "<?php\n\$json = file_get_contents(base_path('tests/Fixtures/prices/basic.json'));\necho \$json;\n",
        ]);

        $this->assertSame(['tests/Fixtures/prices/basic.json'], $impact['vetoed']);
    }

    #[Test]
    public function a_reader_that_names_a_fixture_only_in_a_comment_does_not_need_a_place(): void
    {
        $impact = $this->assess(['tests/Fixtures/prices/basic.json'], [
            'tests/Fixtures/prices/basic.json' => '{}',
            'config/pricing.php' => "<?php\n/*\n | The values below are pinned by tests/Fixtures/prices/basic.json.\n */\nreturn ['currency' => 'EUR']; // see 'tests/Fixtures/prices/basic.json'\n",
            self::READER => "<?php\nnamespace App\\Services;\n/** Shapes: tests/Fixtures/prices/basic.json. */\nfinal class Pricing\n{\n    public function handle(): void {}\n}\n",
            'tests/Feature/PriceTest.php' => "<?php\n\$json = file_get_contents(base_path('tests/Fixtures/prices/basic.json'));\n",
        ]);

        $this->assertSame([], $impact['vetoed']);
        $this->assertSame(['tests/Feature/PriceTest.php'], $impact['selected']);
        // A reader the graph can place stays one: analysing it as changed only adds tests.
        $this->assertSame([self::READER], $impact['readers']);
    }

    /** A test can still read it through a directory listing, which the scan does not find. */
    #[Test]
    public function a_fixture_named_only_in_comments_of_unplaced_files_withdraws_the_selection(): void
    {
        $impact = $this->assess(['tests/Fixtures/prices/basic.json'], [
            'tests/Fixtures/prices/basic.json' => '{}',
            'config/pricing.php' => "<?php\n// Pinned by tests/Fixtures/prices/basic.json.\nreturn ['currency' => 'EUR'];\n",
        ]);

        $this->assertSame(['tests/Fixtures/prices/basic.json'], $impact['vetoed']);
    }

    /** Code can read a docblock through reflection, so a mention there still counts. */
    #[Test]
    public function a_reader_the_graph_cannot_place_that_names_a_fixture_in_a_docblock_withdraws_the_selection(): void
    {
        $impact = $this->assess(['tests/Fixtures/prices/basic.json'], [
            'tests/Fixtures/prices/basic.json' => '{}',
            'config/pricing.php' => "<?php\n/** @schema tests/Fixtures/prices/basic.json */\nreturn ['currency' => 'EUR'];\n",
            'tests/Feature/PriceTest.php' => "<?php\n\$json = file_get_contents(base_path('tests/Fixtures/prices/basic.json'));\n",
        ]);

        $this->assertSame(['tests/Fixtures/prices/basic.json'], $impact['vetoed']);
    }

    #[Test]
    public function a_reader_the_graph_cannot_place_that_names_a_fixture_in_code_withdraws_the_selection(): void
    {
        $impact = $this->assess(['tests/Fixtures/prices/basic.json'], [
            'tests/Fixtures/prices/basic.json' => '{}',
            'config/pricing.php' => "<?php\n// The schema.\nreturn ['schema' => 'tests/Fixtures/prices/basic.json'];\n",
            'tests/Feature/PriceTest.php' => "<?php\n\$json = file_get_contents(base_path('tests/Fixtures/prices/basic.json'));\n",
        ]);

        $this->assertSame(['tests/Fixtures/prices/basic.json'], $impact['vetoed']);
    }

    #[Test]
    public function a_withdrawing_fixture_keeps_the_tests_it_reaches_and_the_files_that_blocked_them(): void
    {
        $impact = $this->assess(['tests/Fixtures/prices/basic.json'], [
            'tests/Fixtures/prices/basic.json' => '{}',
            'config/pricing.php' => "<?php\nreturn ['schema' => base_path('tests/Fixtures/prices/basic.json')];\n",
            'tests/Support/worker.php' => "<?php\n\$json = file_get_contents(base_path('tests/Fixtures/prices/basic.json'));\necho \$json;\n",
            'tests/Support/Prices.php' => "<?php\nfunction basicPrices(): array { return json_decode(file_get_contents(base_path('tests/Fixtures/prices/basic.json')), true); }\n",
            'tests/Feature/PriceTest.php' => "<?php\nit('reads', fn () => basicPrices());\n",
        ]);

        $this->assertSame(['tests/Fixtures/prices/basic.json'], $impact['vetoed']);
        $this->assertSame([], $impact['selected']);
        $this->assertSame(['tests/Feature/PriceTest.php' => [[
            'file' => 'tests/Fixtures/prices/basic.json',
            'via' => 'path',
            'blockers' => [['file' => 'config/pricing.php', 'cause' => 'reader'], ['file' => 'tests/Support/worker.php', 'cause' => 'support']],
        ]]], $impact['withheld']);
    }

    /** A script listed by its path that no file names runs in no test, so its read adds no test. */
    #[Test]
    public function a_fixture_a_script_no_test_starts_also_reads_reaches_the_tests_of_its_other_readers(): void
    {
        config()->set('richter.tests.subprocess_scripts', ['tests/Support/smoke.php']);

        $impact = $this->assess(['tests/Fixtures/prices/basic.json'], [
            'tests/Fixtures/prices/basic.json' => '{}',
            'tests/Support/smoke.php' => "<?php\n\$json = file_get_contents(base_path('tests/Fixtures/prices/basic.json'));\necho \$json;\n",
            'tests/Support/Prices.php' => "<?php\nfunction basicPrices(): array { return json_decode(file_get_contents(base_path('tests/Fixtures/prices/basic.json')), true); }\n",
            'tests/Feature/PriceTest.php' => "<?php\nit('reads', fn () => basicPrices());\n",
        ]);

        $this->assertSame([], $impact['vetoed']);
        $this->assertSame(['tests/Feature/PriceTest.php'], $impact['selected']);
    }

    #[Test]
    public function a_fixture_a_test_reads_and_a_script_no_test_starts_names_reaches_that_test(): void
    {
        config()->set('richter.tests.subprocess_scripts', ['tests/Support/smoke.php']);

        $impact = $this->assess(['tests/Fixtures/prices/basic.json'], [
            'tests/Fixtures/prices/basic.json' => '{}',
            'tests/Support/smoke.php' => "<?php\n\$json = file_get_contents(base_path('tests/Fixtures/prices/basic.json'));\necho \$json;\n",
            'tests/Feature/PriceTest.php' => "<?php\n\$json = file_get_contents(base_path('tests/Fixtures/prices/basic.json'));\n",
        ]);

        $this->assertSame([], $impact['vetoed']);
        $this->assertSame(['tests/Feature/PriceTest.php'], $impact['selected']);
    }

    #[Test]
    public function a_config_file_another_config_file_reads_with_a_space_before_the_call_withdraws_the_selection(): void
    {
        $impact = $this->assess(['config/pricing.php'], [
            'config/pricing.php' => "<?php\nreturn ['currency' => 'EUR'];\n",
            'config/billing.php' => "<?php\n// Built from config('pricing').\nreturn ['prices' => config ('pricing')];\n",
            'tests/Feature/PriceTest.php' => "<?php\nexpect(config('pricing.currency'))->toBe('EUR');\n",
        ]);

        $this->assertSame(['config/pricing.php'], $impact['vetoed']);
    }

    #[Test]
    public function a_config_file_another_config_file_reads_through_a_named_argument_withdraws_the_selection(): void
    {
        $impact = $this->assess(['config/pricing.php'], [
            'config/pricing.php' => "<?php\nreturn ['currency' => 'EUR'];\n",
            'config/billing.php' => "<?php\n// Built from config('pricing').\nreturn ['prices' => config(key: 'pricing')];\n",
            'tests/Feature/PriceTest.php' => "<?php\nexpect(config('pricing.currency'))->toBe('EUR');\n",
        ]);

        $this->assertSame(['config/pricing.php'], $impact['vetoed']);
    }

    #[Test]
    public function a_fixture_only_a_script_no_test_starts_reads_withdraws_the_selection(): void
    {
        config()->set('richter.tests.subprocess_scripts', ['tests/Support/smoke.php']);

        $impact = $this->assess(['tests/Fixtures/prices/basic.json'], [
            'tests/Fixtures/prices/basic.json' => '{}',
            'tests/Support/smoke.php' => "<?php\n\$json = file_get_contents(base_path('tests/Fixtures/prices/basic.json'));\necho \$json;\n",
        ]);

        $this->assertSame(['tests/Fixtures/prices/basic.json'], $impact['vetoed']);
    }

    #[Test]
    public function a_seeder_that_builds_through_a_changed_factory_carries_the_change_to_its_tests(): void
    {
        $index = new TestReferenceIndex();
        $project = [
            'database/seeders/DatabaseSeeder.php' => "<?php\nnamespace Database\\Seeders;\nuse App\\Models\\Post;\nfinal class DatabaseSeeder\n{\n    public function run(): void { Post::factory()->count(3)->create(); }\n}\n",
            'tests/Feature/SeededTest.php' => "<?php\n\$this->seed();\n",
            'tests/Feature/PlainTest.php' => "<?php\n\$this->get('/');\n",
        ];

        foreach ($project as $path => $source) {
            File::ensureDirectoryExists(dirname("{$this->projectRoot}/{$path}"));
            File::put("{$this->projectRoot}/{$path}", $source);

            if (str_starts_with($path, 'tests/')) {
                $index->addSource($source, $path);
            }
        }

        $impact = UnreadFileImpact::assess(
            ['database/factories/PostFactory.php'],
            static fn (): TestReferenceIndex => $index,
            static fn (): CodeGraph => new CodeGraph([], hasUnparseableFiles: false),
            static fn (string $file): string => "<?php\nnamespace Database\\Factories;\nfinal class PostFactory {}\n",
            $this->projectRoot,
        );

        $this->assertSame([], $impact['vetoed']);
        $this->assertSame(['tests/Feature/SeededTest.php' => [['file' => 'database/factories/PostFactory.php', 'via' => 'factory']]], $impact['selected']);
    }

    #[Test]
    public function a_seeder_nothing_runs_adds_nothing_and_withdraws_nothing(): void
    {
        $impact = $this->assess(['database/seeders/DemoSeeder.php'], [
            'database/seeders/DemoSeeder.php' => "<?php\nnamespace Database\\Seeders;\nfinal class DemoSeeder {}\n",
            'tests/Feature/PlainTest.php' => "<?php\n\$this->get('/');\n",
        ]);

        $this->assertSame(['selected' => [], 'vetoed' => [], 'readers' => [], 'withheld' => []], $impact);
    }

    /** @return Iterator<string, array{array<string, string>}> */
    public static function seedersThatCannotBeMapped(): Iterator
    {
        $default = "<?php\nnamespace Database\\Seeders;\nfinal class DatabaseSeeder\n{\n    public function run(): void { \$this->call(PlanSeeder::class); }\n}\n";

        yield 'a route file names it' => [['routes/console.php' => "<?php\nArtisan::command('demo', fn () => \$this->call(\\Database\\Seeders\\PlanSeeder::class));\n"]];
        yield 'a base test case seeds by default' => [[
            'database/seeders/DatabaseSeeder.php' => $default,
            'tests/TestCase.php' => "<?php\nnamespace Tests;\nabstract class TestCase\n{\n    protected \$seed = true;\n}\n",
        ]];
    }

    /** @param  array<string, string>  $project */
    #[Test]
    #[DataProvider('seedersThatCannotBeMapped')]
    public function a_seeder_whose_runs_cannot_all_be_named_withdraws_the_selection(array $project): void
    {
        $impact = $this->assess(['database/seeders/PlanSeeder.php'], $project + [
            'database/seeders/PlanSeeder.php' => "<?php\nnamespace Database\\Seeders;\nfinal class PlanSeeder {}\n",
        ]);

        $this->assertSame(['database/seeders/PlanSeeder.php'], $impact['vetoed']);
    }

    /** @return Iterator<string, array{string, array<string, string>, bool}> */
    public static function filesOutsideTheApplication(): Iterator
    {
        yield 'another service of a monorepo' => ['services/worker/main.go', [], false];
        yield 'a Dockerfile in the root' => ['Dockerfile', [], false];
        yield 'the example environment file' => ['.env.example', [], false];
        yield 'a tool config that is PHP' => ['ecs.php', [], false];
        yield 'a directory under resources nothing names' => ['resources/api-docs/openapi.json', [], false];
        yield 'a directory under resources that code names' => ['resources/api-docs/openapi.json', ['routes/web.php' => "<?php\nRoute::get('/docs', fn () => response()->file(resource_path('api-docs/openapi.json')));\n"], true];
        yield 'a file directly under resources that a test reads' => ['resources/countries.json', ['routes/web.php' => "<?php\nRoute::get('/c', fn () => file_get_contents(resource_path('countries.json')));\n"], true];
        yield 'a file directly under resources nothing names' => ['resources/countries.json', ['tests/Feature/WordTest.php' => "<?php\n\$dirs = ['resources' => 1];\n"], false];
        yield 'a fixture under tests nothing names' => ['tests/Fixtures/orders.json', [], true];
        yield 'PHP of a path-repository package' => ['packages/acme/billing/src/Invoice.php', [
            'packages/acme/billing/src/Invoice.php' => "<?php\nnamespace Acme\\Billing;\nfinal class Invoice {}\n",
            'vendor/composer/autoload_psr4.php' => "<?php\n\$baseDir = dirname(__DIR__, 2);\nreturn ['Acme\\\\Billing\\\\' => [\$baseDir . '/packages/acme/billing/src']];\n",
        ], true];
        yield 'an asset under public' => ['public/images/logo.png', [], false];
        yield 'the Vite manifest' => ['public/build/manifest.json', [], true];
        yield 'a root file code names' => ['VERSION', ['config/app.php' => "<?php\nreturn ['version' => trim(file_get_contents(base_path('VERSION')))];\n"], true];
        yield 'PHP under a Composer autoload path' => ['helpers/strings.php', ['composer.json' => '{"autoload": {"files": ["helpers/strings.php"], "psr-4": {"App\\\\": "app/"}}}'], true];
        yield 'PHP under a PSR-4 path outside app' => ['modules/Billing/Invoice.php', ['composer.json' => '{"autoload": {"psr-4": {"Modules\\\\": "modules/"}}}'], true];
        yield 'the Composer lock file' => ['composer.lock', [], true];
        yield 'the test runner config' => ['phpunit.xml', [], true];
        yield 'an environment file tests load' => ['.env.testing', [], true];
        yield 'a language file' => ['lang/nl.json', [], true];
        yield 'a config file that is not PHP' => ['config/routes.yaml', [], true];
        yield 'a bootstrap file' => ['bootstrap/providers.php', [], true];
        yield 'a schema dump' => ['database/schema/mysql-schema.sql', [], true];
    }

    /** @param  array<string, string>  $project */
    #[Test]
    #[DataProvider('filesOutsideTheApplication')]
    public function a_file_withdraws_the_selection_only_when_something_loads_or_names_it(string $file, array $project, bool $withdraws): void
    {
        $impact = $this->assess([$file], $project);

        $this->assertSame($withdraws ? [$file] : [], $impact['vetoed']);
        $this->assertSame([], $impact['selected']);
    }

    #[Test]
    public function a_file_outside_the_application_reaches_the_tests_and_the_code_that_name_its_directory(): void
    {
        // A test that reads a file of the repository is the test a change to that file can break.
        $impact = $this->assess(['starter-kits/basic/kit.json', 'services/worker/main.go'], [
            'tests/Feature/KitTest.php' => "<?php\nfile_get_contents(base_path('starter-kits/basic/kit.json'));\n",
            'tests/Feature/KitDirectoryTest.php' => "<?php\n\$kits = glob(base_path('starter-kits') . '/*');\n",
            'tests/Feature/WordOnlyTest.php' => "<?php\n\$list = ['starter-kits' => 3, 'services' => 2];\n",
            'tests/Feature/UrlTest.php' => "<?php\n\$this->get('https://example.test/starter-kits/basic');\n",
            'tests/Feature/RelativeTest.php' => "<?php\n\$kit = __DIR__ . '/../../starter-kits/basic/kit.json';\n",
            self::READER => "<?php\nnamespace App\\Services;\nfinal class Pricing\n{\n    public function handle(): string { return file_get_contents(base_path('starter-kits/basic/kit.json')); }\n}\n",
        ]);

        $this->assertSame([], $impact['vetoed']);
        $this->assertEqualsCanonicalizing(['tests/Feature/KitTest.php', 'tests/Feature/KitDirectoryTest.php', 'tests/Feature/RelativeTest.php'], $impact['selected']);
        $this->assertSame([self::READER], $impact['readers']);
    }

    #[Test]
    public function an_application_class_nothing_calls_is_a_reader_without_a_seed(): void
    {
        // No node means no edge names the class, so it reaches nothing. Its own tests still name it.
        $impact = $this->assess(['config/plans.php'], [
            'app/Services/Unplaced.php' => "<?php\nnamespace App\\Services;\nfinal class Unplaced\n{\n    public function handle(): int { return config('plans.basic'); }\n}\n",
        ]);

        $this->assertSame([], $impact['vetoed']);
        $this->assertSame(['app/Services/Unplaced.php'], $impact['readers']);

        $index = new TestReferenceIndex();
        $index->addSource("<?php\nuse App\\Services\\Unplaced;\n", 'tests/Unit/UnplacedTest.php');

        $selection = AffectedTests::select(
            ['coverage' => [], 'entryPoints' => [], 'lowConfidence' => false],
            [],
            $index,
            unresolvedDispatchSites: [],
            unread: ['selected' => [], 'vetoed' => [], 'readers' => ['app/Services/Unplaced.php' => [['file' => 'config/plans.php', 'via' => 'config']]]],
        );

        $this->assertTrue($selection['determinable']);
        $this->assertSame(['tests/Unit/UnplacedTest.php'], $selection['tests']);
    }

    #[Test]
    public function a_route_file_the_graph_holds_is_a_reader_too(): void
    {
        File::ensureDirectoryExists("{$this->projectRoot}/routes");
        File::put("{$this->projectRoot}/routes/web.php", "<?php\nRoute::get('/plans', fn () => config('plans.basic'));\n");

        $graph = new CodeGraph(
            [['source' => 'route::GET::/plans', 'target' => 'App\Services\Pricing::handle', 'type' => 'call']],
            hasUnparseableFiles: false,
            nodeMetadata: ['route::GET::/plans' => ['file' => 'routes/web.php']],
        );

        $impact = UnreadFileImpact::assess(
            ['config/plans.php'],
            static fn (): TestReferenceIndex => new TestReferenceIndex(),
            static fn (): CodeGraph => $graph,
            static fn (string $file): ?string => null,
            $this->projectRoot,
        );

        $this->assertSame([], $impact['vetoed']);
        $this->assertSame(['routes/web.php'], array_keys($impact['readers']));
    }

    #[Test]
    public function a_reader_is_analysed_as_changed_and_its_tests_are_named_as_such(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nuse App\\Services\\Pricing;\n", 'tests/Unit/PricingTest.php');

        $provenance = null;

        $selection = AffectedTests::select(
            ['coverage' => [self::READER => 'analyzed'], 'entryPoints' => [], 'lowConfidence' => false],
            [new ChangedFileSymbols(self::READER, 'App\Services\Pricing', [], cosmeticOnly: false, directSeeds: ['App\Services\Pricing::handle'])],
            $index,
            unresolvedDispatchSites: [],
            provenance: $provenance,
            unread: ['selected' => [], 'vetoed' => [], 'readers' => [self::READER => [['file' => 'config/plans.php', 'via' => 'config']]]],
        );

        $this->assertTrue($selection['determinable']);
        $this->assertSame(['tests/Unit/PricingTest.php'], $selection['tests']);
        $this->assertSame('reader', $provenance?->explain('tests/Unit/PricingTest.php', determinable: true)['reasons'][0]['origin'] ?? null);
    }
}
