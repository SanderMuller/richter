<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use App\Console\Commands\CodeDetectChangesCommand;
use App\Tools\RawCommand;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Iterator;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use SanderMuller\Richter\Analysis\TestReferenceIndex;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Tests\TestCase;

final class TestReferenceIndexTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The index resolves a command node's class through the console kernel — register the
        // fixture command it looks up.
        Artisan::registerCommand(new CodeDetectChangesCommand());
    }

    /** @param  Router  $router */
    #[Override]
    protected function defineRoutes($router): void
    {
        $router->get('/login', static fn (): string => 'login')->name('login');
    }

    private function index(string $testSource): TestReferenceIndex
    {
        $index = new TestReferenceIndex();
        $index->addSource($testSource);

        return $index;
    }

    #[Test]
    public function a_class_driven_surface_is_referenced_through_its_handler_edge(): void
    {
        // `livewire(SomePage::class)` names neither a route name nor a literal URI, so name-and-URI
        // matching alone grades a Filament page unreferenced while a test does exercise it. Following
        // the route to the class that handles it is what closes that gap.
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nuse App\\Filament\\Pages\\ReportsPage;\nclass ReportsPageTest { public function test_it(): void { livewire(ReportsPage::class); } }\n", 'tests/Feature/ReportsPageTest.php');
        $index->useGraph(new CodeGraph([
            ['source' => 'route::GET::/admin/reports', 'target' => 'App\Filament\Pages\ReportsPage', 'type' => 'filament-route-to-page'],
        ], hasUnparseableFiles: false));

        $this->assertTrue($index->hasReference('route::GET::/admin/reports'));
        $this->assertSame(['tests/Feature/ReportsPageTest.php'], $index->testsReferencing('route::GET::/admin/reports'));
    }

    #[Test]
    public function a_command_class_listed_as_its_own_entry_point_is_referenced_by_its_artisan_name(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nit('detects', fn () => \$this->artisan('code:detect-changes'));\n", 'tests/Feature/DetectTest.php');

        $this->assertTrue($index->hasReference(CodeDetectChangesCommand::class));
        $this->assertSame(['tests/Feature/DetectTest.php'], $index->testsReferencing(CodeDetectChangesCommand::class));
    }

    #[Test]
    public function a_command_class_is_referenced_by_a_test_that_runs_it_by_an_alias(): void
    {
        $command = Artisan::all()['code:detect-changes'];
        $command->setAliases(['code:changes']);
        Artisan::registerCommand($command);

        $index = new TestReferenceIndex();
        $index->addSource("<?php\nit('detects', fn () => \$this->artisan('code:changes'));\n", 'tests/Feature/AliasTest.php');

        $this->assertSame(['tests/Feature/AliasTest.php'], $index->testsReferencing(CodeDetectChangesCommand::class));
        $this->assertSame(['tests/Feature/AliasTest.php'], $index->testsReferencing('command::code:detect-changes'));
    }

    #[Test]
    public function a_symfony_command_outside_the_commands_directory_is_referenced_by_its_name(): void
    {
        Artisan::registerCommand(new RawCommand('tools:raw'));

        $index = new TestReferenceIndex();
        $index->addSource("<?php\nit('runs', fn () => \$this->artisan('tools:raw'));\n", 'tests/Feature/RawTest.php');

        $this->assertSame(['tests/Feature/RawTest.php'], $index->testsReferencing(RawCommand::class));
    }

    #[Test]
    public function an_entry_class_that_fails_to_load_is_not_answered(): void
    {
        $loader = static function (string $class): void {
            if ($class === 'App\\Listeners\\BrokenListener') {
                throw new RuntimeException('parent class missing');
            }
        };
        spl_autoload_register($loader);

        try {
            $this->assertNull(new TestReferenceIndex()->hasReference('App\Listeners\BrokenListener'));
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    #[Test]
    public function a_command_class_the_console_does_not_know_is_not_answered(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nit('runs', fn () => true);\n", 'tests/Feature/OtherTest.php');

        $this->assertNull($index->hasReference('App\\Console\\Commands\\UnregisteredCommand'));
    }

    #[Test]
    public function the_project_index_is_bound_to_the_graph_and_records_project_relative_paths(): void
    {
        // The one production constructor: scan `tests/`, record each file as a test runner names it,
        // and attach the graph before anything reads the index.
        $root = sys_get_temp_dir() . '/richter-index-' . bin2hex(random_bytes(6));
        mkdir($root . '/tests/Feature', 0o777, true);
        file_put_contents($root . '/tests/Feature/ReportsPageTest.php', "<?php\nuse App\\Filament\\Pages\\ReportsPage;\nclass ReportsPageTest { public function test_it(): void { livewire(ReportsPage::class); } }\n");
        $app = $this->app;
        $this->assertInstanceOf(Application::class, $app);
        $app->setBasePath($root);

        try {
            $index = TestReferenceIndex::forProject(new CodeGraph([
                ['source' => 'route::GET::/admin/reports', 'target' => 'App\Filament\Pages\ReportsPage', 'type' => 'filament-route-to-page'],
            ], hasUnparseableFiles: false));
        } finally {
            $this->deleteTree($root);
        }

        $this->assertTrue($index->hasReference('route::GET::/admin/reports'));
        $this->assertSame(['tests/Feature/ReportsPageTest.php'], $index->testsReferencing('route::GET::/admin/reports'));
    }

    #[Test]
    public function a_filament_resource_route_resolves_over_two_hops(): void
    {
        // A resource route arrives as `filament-route-to-resource` and needs the second hop to reach
        // the page class — one hop would leave it unreferenced.
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nuse App\\Filament\\Resources\\PostResource\\Pages\\EditPost;\nclass EditPostTest { public function test_it(): void {} }\n", 'tests/Feature/EditPostTest.php');
        $index->useGraph(new CodeGraph([
            ['source' => 'route::GET::/admin/posts/{record}/edit', 'target' => 'App\Filament\Resources\PostResource', 'type' => 'filament-route-to-resource'],
            ['source' => 'App\Filament\Resources\PostResource', 'target' => 'App\Filament\Resources\PostResource\Pages\EditPost', 'type' => 'filament-resource-to-page'],
        ], hasUnparseableFiles: false));

        $this->assertTrue($index->hasReference('route::GET::/admin/posts/{record}/edit'));
    }

    #[Test]
    public function a_fixture_importing_the_handler_does_not_make_the_route_referenced(): void
    {
        // Raising recall must not lower precision: `fromTests()` indexes every PHP file under tests/,
        // and letting a fixture grade a surface "referenced" would open a false LOW.
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nuse App\\Filament\\Pages\\ReportsPage;\nclass ReportsPageFactory {}\n", 'tests/Fixtures/ReportsPageFactory.php');
        $index->useGraph(new CodeGraph([
            ['source' => 'route::GET::/admin/reports', 'target' => 'App\Filament\Pages\ReportsPage', 'type' => 'filament-route-to-page'],
        ], hasUnparseableFiles: false));

        $this->assertFalse($index->hasReference('route::GET::/admin/reports'));

        // The boolean and the file list answer different questions, and both must stay honest. The
        // fixture is not coverage, so the boolean is false — but it IS a reference, so the list keeps
        // it: a caller selecting tests has to see that the references cannot be mapped to a runnable
        // test, rather than read an empty list as "nothing references this" and stay determinable.
        $this->assertSame(['tests/Fixtures/ReportsPageFactory.php'], $index->testsReferencing('route::GET::/admin/reports'));
    }

    #[Test]
    public function the_handler_fallback_never_runs_without_a_graph(): void
    {
        // The index is built from tests/ alone and stays useful without a graph — a caller that has
        // one hands it over, and one that does not gets the name-and-URI answer unchanged.
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nuse App\\Filament\\Pages\\ReportsPage;\nclass ReportsPageTest {}\n", 'tests/Feature/ReportsPageTest.php');

        $this->assertFalse($index->hasReference('route::GET::/admin/reports'));
    }

    #[Test]
    public function a_test_calling_a_route_url_helper_references_the_route(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource('<?php $this->get($user->loginUrl())->assertOk();', 'tests/Feature/LoginTest.php');
        $index->addSource('<?php $this->get($user->profileUrl());', 'tests/Feature/ProfileTest.php');
        $index->useGraph(new CodeGraph([], hasUnparseableFiles: false, routeUrlHelpers: ['loginUrl' => ['login'], 'logoutUrl' => ['logout']]));

        $this->assertSame(['tests/Feature/LoginTest.php'], $index->testsReferencing('route::GET::/login'));
    }

    #[Test]
    public function a_method_call_counts_only_on_something_other_than_the_test_itself(): void
    {
        // `$this->`, `self::`, `static::` and `parent::` name the test case, so a call there cannot
        // be the app method of the same name.
        $index = new TestReferenceIndex();
        $index->addSource('<?php $post->publish();', 'tests/Feature/InstanceTest.php');
        $index->addSource('<?php $post?->publish();', 'tests/Feature/NullsafeTest.php');
        $index->addSource('<?php $this->makePost()->publish();', 'tests/Feature/ChainedTest.php');
        $index->addSource('<?php Publisher::publish();', 'tests/Feature/StaticTest.php');
        $index->addSource('<?php $this->publish(); $this?->publish();', 'tests/Feature/OwnMethodTest.php');
        $index->addSource('<?php self::publish(); static::publish(); parent::publish();', 'tests/Feature/OwnStaticTest.php');
        $index->addSource('<?php $post->publish();');

        $this->assertSame([
            'tests/Feature/ChainedTest.php',
            'tests/Feature/InstanceTest.php',
            'tests/Feature/NullsafeTest.php',
            'tests/Feature/StaticTest.php',
        ], $index->testsCalling('publish'));
        $this->assertSame([], $index->testsCalling('archive'));
    }

    #[Test]
    public function a_test_that_names_a_factory_class_counts_for_the_model_it_builds(): void
    {
        // `PostFactory` does not load here, so the default naming pairs it with `Post`. A name under
        // `Database\Factories\` that is no factory of a model counts for nothing.
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nuse Database\\Factories\\PostFactory;\nPostFactory::new()->create();\n", 'tests/Feature/FactoryOnlyTest.php');
        $index->addSource("<?php\n\\Database\\Factories\\PostFactory::new();\n", 'tests/Feature/QualifiedTest.php');
        $index->addSource("<?php\nuse Database\\Factories\\Concerns\\HasPublishedState;\n", 'tests/Feature/ConcernTest.php');
        $index->addSource("<?php\nuse Database\\Factories\\TagFactory;\n", 'tests/Feature/NoModelTest.php');

        $this->assertSame(['tests/Feature/FactoryOnlyTest.php', 'tests/Feature/QualifiedTest.php'], $index->testsNamingFactoryOf('App\Models\Post'));
        $this->assertSame([], $index->testsNamingFactoryOf('App\Models\Comment'));
    }

    #[Test]
    public function a_route_url_helper_no_test_calls_references_nothing(): void
    {
        $index = $this->index('<?php $this->get($user->profileUrl());');
        $index->useGraph(new CodeGraph([], hasUnparseableFiles: false, routeUrlHelpers: ['loginUrl' => ['login']]));

        $this->assertFalse($index->hasReference('route::GET::/login'));
    }

    #[Test]
    #[TestWith(["URL::signedRoute('login')", true])]
    #[TestWith(["url()->temporarySignedRoute('login', now()->addHour())", true])]
    #[TestWith(["\$name = 'login'; URL::signedRoute(\$name)", true])]
    #[TestWith(["\$response->assertRedirectToRoute('login')", false])]
    #[TestWith(["\$response->assertRedirectToSignedRoute('login')", false])]
    public function a_test_that_signs_the_url_of_a_route_references_the_route(string $code, bool $references): void
    {
        $this->assertSame($references, $this->index("<?php\nit('opens', fn () => {$code});")->hasReference('route::GET::/login'));
    }

    #[Test]
    public function a_test_that_takes_the_route_name_from_a_data_provider_references_the_route(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nfunction pages(): array { return [['login', 'Sign in']]; }\n\$this->get(route(\$page))->assertSee(\$title);", 'tests/Feature/PagesTest.php');

        $this->assertSame(['tests/Feature/PagesTest.php'], $index->testsReferencing('route::GET::/login'));
    }

    #[Test]
    public function a_route_name_literal_in_a_test_that_builds_no_url_from_a_variable_references_nothing(): void
    {
        $index = $this->index("<?php \$this->assertSame('login', \$tab->key());");

        $this->assertFalse($index->hasReference('route::GET::/login'));
    }

    #[Test]
    public function an_api_docs_export_test_is_selected_for_a_route_under_the_api_path_without_referencing_it(): void
    {
        config()->set('scramble.api_path', 'v2');
        $index = new TestReferenceIndex();
        $index->addSource("<?php \$this->artisan('scramble:export', ['--path' => \$path]);", 'tests/Feature/ApiDocsTest.php');

        $this->assertSame(['tests/Feature/ApiDocsTest.php'], $index->testsSelecting('route::GET::/v2/posts'));
        $this->assertSame(['tests/Feature/ApiDocsTest.php'], $index->testsSelecting('route::GET::/v2'));
        $this->assertSame([], $index->testsSelecting('route::GET::/v20/posts'));
        $this->assertSame([], $index->testsSelecting('route::GET::/login'));
        $this->assertFalse($index->hasReference('route::GET::/v2/posts'));
    }

    #[Test]
    public function a_route_hit_by_literal_uri_is_referenced(): void
    {
        $index = $this->index('<?php $this->get("/errors/log");');

        $this->assertTrue($index->hasReference('route::GET::/errors/log'));
    }

    #[Test]
    public function a_parameterised_route_matches_a_substituted_test_uri(): void
    {
        $index = $this->index("<?php \$this->get('/posts/123/reviews/456');");

        $this->assertTrue($index->hasReference('route::GET::/posts/{post}/reviews/{review}'));
    }

    #[Test]
    public function a_query_string_in_the_test_uri_is_ignored(): void
    {
        $index = $this->index('<?php $this->get("/errors/log?verbose=1");');

        $this->assertTrue($index->hasReference('route::GET::/errors/log'));
    }

    /** @return Iterator<string, array{string, bool}> the code of a test, and whether it can request `/{page}` */
    public static function strings(): Iterator
    {
        yield 'a property in the path' => ['$this->get("/{$post->id}");', true];
        yield 'a property without braces' => ['$this->get("/$post->id");', true];
        yield 'an array key with quotes' => ['$this->get("/{$data[\'id\']}");', true];
        yield 'an array key with quotes in the query' => ['$this->get("/1?tab={$data[\'tab\']}");', true];
        yield 'a tag in the path' => ["\$this->get('/<script>');", true];
        yield 'a link with escaped quotes' => ['$this->assertStringContainsString("href=\"/1\"", $html);', true];
        yield 'an attribute in a regex' => ["preg_match('/name=\"([^\"]+)\"/', \$html);", false];
        yield 'a tag that ends after an attribute' => ["Blade::render('<x-card :post=\"\$post\"/>');", false];
        yield 'the start of a regex' => ["preg_match('/^' . \$slug . '$/', \$url);", false];
        yield 'a regex with an escape' => ["preg_match('/\\bslug-' . \$id . '/', \$text);", false];
    }

    #[Test]
    #[DataProvider('strings')]
    public function only_a_string_that_can_be_a_uri_references_a_route(string $code, bool $references): void
    {
        $this->assertSame($references, $this->index("<?php {$code}")->hasReference('route::GET::/{page}'));
    }

    #[Test]
    public function an_unreferenced_route_reports_false(): void
    {
        $this->assertFalse($this->index('<?php $x = 1;')->hasReference('route::GET::/errors/log'));
    }

    /** A schedule node as Brain ids it: an opaque hash, plus the edge to what it runs. */
    private function scheduleGraph(string $hash, string ...$commands): CodeGraph
    {
        $edges = [];

        foreach ($commands as $command) {
            $edges[] = ['source' => $hash, 'target' => $command, 'type' => 'schedule-to-command'];
        }

        return new CodeGraph($edges, hasUnparseableFiles: false);
    }

    #[Test]
    public function a_schedule_resolves_through_the_command_it_runs(): void
    {
        // A `schedule::` id is `md5(type.target.frequency)` — nothing can be read out of the text, so
        // the graph edge is the only way through. A test driving the command drives the schedule.
        $index = $this->index("<?php \$this->artisan('code:detect-changes');");
        $index->useGraph($this->scheduleGraph('schedule::7b1c0a', 'command::code:detect-changes'));

        $this->assertTrue($index->hasReference('schedule::7b1c0a'));
    }

    #[Test]
    public function a_schedule_whose_command_nothing_drives_is_unreferenced(): void
    {
        $index = $this->index('<?php $this->artisan("something:else");');
        $index->useGraph($this->scheduleGraph('schedule::7b1c0a', 'command::code:detect-changes'));

        $this->assertFalse($index->hasReference('schedule::7b1c0a'));
    }

    #[Test]
    public function a_schedule_reaching_no_command_is_unchecked(): void
    {
        // A scheduled closure, or a schedule the graph could not follow. Answering "no test
        // references it" would claim something about a surface never resolved at all.
        $index = $this->index("<?php \$this->artisan('code:detect-changes');");
        $index->useGraph($this->scheduleGraph('schedule::7b1c0a'));

        $this->assertNull($index->hasReference('schedule::7b1c0a'));
    }

    #[Test]
    public function a_schedule_without_a_graph_is_unchecked(): void
    {
        // The hash says nothing on its own, so with no graph there is nothing to resolve against.
        $index = $this->index("<?php \$this->artisan('code:detect-changes');");

        $this->assertNull($index->hasReference('schedule::7b1c0a'));
    }

    #[Test]
    public function a_schedule_running_several_commands_needs_only_one_driven(): void
    {
        $index = $this->index("<?php \$this->artisan('code:detect-changes');");
        $index->useGraph($this->scheduleGraph('schedule::7b1c0a', 'command::code:detect-changes', 'command::post:seed-views'));

        $this->assertTrue($index->hasReference('schedule::7b1c0a'));
    }

    #[Test]
    public function a_command_referenced_by_artisan_name_is_referenced(): void
    {
        $index = $this->index("<?php \$this->artisan('post:seed-views');");

        $this->assertTrue($index->hasReference('command::post:seed-views {--without-relations : Seed views without relations}'));
    }

    #[Test]
    public function an_unreferenced_command_reports_false(): void
    {
        $this->assertFalse($this->index('<?php $x = 1;')->hasReference('command::definitely:not-referenced'));
    }

    #[Test]
    public function a_command_referenced_via_artisan_facade_call_is_referenced(): void
    {
        $index = $this->index("<?php Artisan::call('post:seed-views');");

        $this->assertTrue($index->hasReference('command::post:seed-views {--without-relations : x}'));
    }

    #[Test]
    public function a_command_referenced_only_by_its_class_import_is_referenced(): void
    {
        $index = $this->index("<?php\nuse App\Console\Commands\CodeDetectChangesCommand;\n");

        $this->assertTrue($index->hasReference('command::code:detect-changes {--base=origin/develop : x}'));
    }

    #[Test]
    public function a_grouped_class_import_is_expanded_per_member(): void
    {
        $index = $this->index("<?php\nuse App\Console\Commands\{SomeOtherCommand, CodeDetectChangesCommand};\n");

        $this->assertTrue($index->hasReference('command::code:detect-changes {--base=origin/develop : x}'));
    }

    #[Test]
    public function an_aliased_import_keys_on_the_fqcn_not_the_alias(): void
    {
        $index = $this->index("<?php\nuse App\Console\Commands\CodeDetectChangesCommand as DetectCmd;\n");

        $this->assertTrue($index->hasReference('command::code:detect-changes {--base=origin/develop : x}'));
    }

    #[Test]
    public function a_grouped_aliased_import_keys_on_the_fqcn(): void
    {
        $index = $this->index("<?php\nuse App\Console\Commands\{CodeDetectChangesCommand as DetectCmd};\n");

        $this->assertTrue($index->hasReference('command::code:detect-changes {--base=origin/develop : x}'));
        $this->assertNotTrue($index->hasReference('App\Console\Commands\DetectCmd'));
    }

    #[Test]
    public function a_command_referenced_via_artisan_queue_is_referenced(): void
    {
        $index = $this->index("<?php Artisan::queue('post:seed-views');");

        $this->assertTrue($index->hasReference('command::post:seed-views {--without-relations : x}'));
    }

    #[Test]
    public function a_schedule_node_cannot_be_checked(): void
    {
        $this->assertNull($this->index('<?php')->hasReference('schedule::something'));
    }

    #[Test]
    public function a_self_listed_entry_point_class_matches_a_test_class_import(): void
    {
        $index = $this->index("<?php\nuse App\Listeners\Saml\SamlLoginListener;\n");

        $this->assertTrue($index->hasReference('App\Listeners\Saml\SamlLoginListener'));
        $this->assertFalse($index->hasReference('App\Listeners\Saml\OtherListener'));
    }

    #[Test]
    public function a_route_referenced_by_route_name_is_referenced(): void
    {
        // The `login` route is a stable named app route.
        $uri = '/' . ltrim((string) parse_url(route('login'), PHP_URL_PATH), '/');

        $index = $this->index("<?php \$this->get(route('login'));");

        $this->assertTrue($index->hasReference("route::GET::{$uri}"));
    }

    #[Test]
    public function tests_referencing_returns_the_files_a_route_reference_came_from(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource('<?php $this->get("/errors/log");', 'tests/Feature/ErrorLogTest.php');
        $index->addSource('<?php $this->get("/errors/log?verbose=1");', 'tests/Feature/VerboseTest.php');
        $index->addSource('<?php $x = 1;', 'tests/Feature/UnrelatedTest.php');

        $this->assertSame(
            ['tests/Feature/ErrorLogTest.php', 'tests/Feature/VerboseTest.php'],
            $index->testsReferencing('route::GET::/errors/log'),
        );
    }

    #[Test]
    public function tests_referencing_shares_has_references_tri_state(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource('<?php $x = 1;', 'tests/Feature/UnrelatedTest.php');

        $this->assertSame([], $index->testsReferencing('route::GET::/errors/log'));
        $this->assertNull($index->testsReferencing('schedule::something'));
    }

    #[Test]
    public function a_source_without_a_file_counts_for_the_boolean_but_contributes_no_path(): void
    {
        $index = $this->index('<?php $this->get("/errors/log");');

        $this->assertTrue($index->hasReference('route::GET::/errors/log'));
        $this->assertSame([], $index->testsReferencing('route::GET::/errors/log'));
    }

    #[Test]
    public function tests_importing_lists_the_files_importing_a_class(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nuse App\Models\Post;\n", 'tests/Unit/PostTest.php');
        $index->addSource("<?php\nuse App\Models\Post;\nuse App\Models\Review;\n", 'tests/Feature/PostFlowTest.php');

        $this->assertSame(['tests/Unit/PostTest.php', 'tests/Feature/PostFlowTest.php'], $index->testsImporting('App\Models\Post'));
        $this->assertSame(['tests/Feature/PostFlowTest.php'], $index->testsImporting('\App\Models\Review'));
        $this->assertSame([], $index->testsImporting('App\Models\Unknown'));
    }

    #[Test]
    public function a_qualified_in_body_reference_counts_without_an_import(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource('<?php $x = \App\Services\X::class; new \App\Jobs\ImportJob();', 'tests/Unit/DirectRefTest.php');

        $this->assertSame(['tests/Unit/DirectRefTest.php'], $index->testsImporting('App\Services\X'));
        $this->assertSame(['tests/Unit/DirectRefTest.php'], $index->testsImporting('App\Jobs\ImportJob'));
    }

    #[Test]
    public function a_livewire_component_test_references_the_component_entry_point(): void
    {
        // `Livewire::test(Settings::class)` needs no bespoke pattern: the component class reference
        // (import or qualified) is what the index keys on, exactly like any entry-point class.
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nuse App\Livewire\Settings;\nLivewire::test(Settings::class)->call('save');", 'tests/Feature/SettingsTest.php');

        $this->assertTrue($index->hasReference('App\Livewire\Settings'));
        $this->assertSame(['tests/Feature/SettingsTest.php'], $index->testsReferencing('App\Livewire\Settings'));
    }

    #[Test]
    public function a_filament_helper_test_references_the_resource_entry_point(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php livewire(\App\Filament\Resources\PostResource::class)->callTableAction('delete');", 'tests/Feature/PostResourceTest.php');

        $this->assertTrue($index->hasReference('App\Filament\Resources\PostResource'));
        $this->assertSame(['tests/Feature/PostResourceTest.php'], $index->testsReferencing('App\Filament\Resources\PostResource'));
    }

    #[Test]
    public function a_relatively_qualified_page_class_pins_its_current_recording(): void
    {
        // Filament pages are often referenced relative to an imported resource class:
        // `PostResource\Pages\ListPosts::class` resolves through the import at runtime, but the
        // in-body class-reference regex anchors on a literal `App\` prefix, so this relative form
        // is NOT recorded — only the imported resource class itself is.
        $index = new TestReferenceIndex();
        $index->addSource(
            "<?php\nuse App\Filament\Resources\PostResource;\nlivewire(PostResource\Pages\ListPosts::class)->assertSuccessful();",
            'tests/Feature/ListPostsTest.php',
        );

        $this->assertSame(['tests/Feature/ListPostsTest.php'], $index->testsImporting('App\Filament\Resources\PostResource'));
        $this->assertSame([], $index->testsImporting('App\Filament\Resources\PostResource\Pages\ListPosts'));
    }

    #[Test]
    public function a_string_named_livewire_component_maps_to_its_conventional_class(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php Livewire::test('admin.dashboard')->assertSuccessful();", 'tests/Feature/AdminDashboardTest.php');

        $this->assertSame(['tests/Feature/AdminDashboardTest.php'], $index->testsImporting('App\Livewire\Admin\Dashboard'));
    }

    #[Test]
    public function a_kebab_case_string_named_component_maps_to_its_conventional_class(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php livewire('show-posts')->assertSuccessful();", 'tests/Feature/ShowPostsTest.php');

        $this->assertSame(['tests/Feature/ShowPostsTest.php'], $index->testsImporting('App\Livewire\ShowPosts'));
    }

    #[Test]
    public function a_variable_named_livewire_component_records_nothing_new(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource('<?php Livewire::test($component)->assertSuccessful();', 'tests/Feature/DynamicComponentTest.php');

        $this->assertSame([], $index->testsImporting('App\Livewire\Component'));
    }

    #[Test]
    public function the_same_file_is_recorded_once_per_reference(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource('<?php $this->get("/errors/log"); $this->get("/errors/log");', 'tests/Feature/ErrorLogTest.php');

        $this->assertSame(['tests/Feature/ErrorLogTest.php'], $index->testsReferencing('route::GET::/errors/log'));
    }

    #[Test]
    public function a_file_whose_only_assertion_is_a_shallow_status_check_is_assertion_weak(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource('<?php $this->get("/errors/log"); $response->assertOk();', 'tests/Feature/ErrorLogTest.php');

        $this->assertTrue($index->referencedWithoutBehaviouralAssertion('route::GET::/errors/log'));
    }

    #[Test]
    public function a_file_with_zero_assertions_referencing_a_class_is_assertion_weak(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource("<?php\nuse App\Listeners\Saml\SamlLoginListener;\n", 'tests/Unit/SamlLoginListenerTest.php');

        $this->assertTrue($index->referencedWithoutBehaviouralAssertion('App\Listeners\Saml\SamlLoginListener'));
    }

    #[Test]
    public function a_behavioural_assertion_anywhere_in_the_file_disqualifies_it(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource(
            '<?php $this->get("/errors/log"); $response->assertOk(); $this->assertDatabaseHas("logs", ["level" => "error"]);',
            'tests/Feature/ErrorLogTest.php',
        );

        $this->assertFalse($index->referencedWithoutBehaviouralAssertion('route::GET::/errors/log'));
    }

    #[Test]
    public function a_custom_assert_ish_helper_is_unknown_and_not_assertion_weak(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource('<?php $this->get("/posts/1"); $this->assertPostPublished($post);', 'tests/Feature/PostTest.php');

        $this->assertFalse($index->referencedWithoutBehaviouralAssertion('route::GET::/posts/{post}'));
    }

    #[Test]
    public function assert_true_is_weak_only_with_a_literal_argument(): void
    {
        $nonLiteral = new TestReferenceIndex();
        $nonLiteral->addSource('<?php $this->get("/posts/1"); $this->assertTrue($post->published);', 'tests/Feature/PostTest.php');

        $this->assertFalse($nonLiteral->referencedWithoutBehaviouralAssertion('route::GET::/posts/{post}'));

        $literal = new TestReferenceIndex();
        $literal->addSource('<?php $this->get("/posts/1"); $this->assertTrue(true);', 'tests/Feature/PostTest.php');

        $this->assertTrue($literal->referencedWithoutBehaviouralAssertion('route::GET::/posts/{post}'));
    }

    #[Test]
    public function a_pest_style_bare_expect_call_is_not_assertion_weak(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource('<?php $this->get("/posts/1"); expect($post->status)->toBe("published");', 'tests/Feature/PostTest.php');

        $this->assertFalse($index->referencedWithoutBehaviouralAssertion('route::GET::/posts/{post}'));
    }

    #[Test]
    public function an_arrow_function_pest_expect_is_not_assertion_weak(): void
    {
        // No space between `=>` and `expect(` — the method-call exclusion must not swallow it.
        $index = new TestReferenceIndex();
        $index->addSource('<?php $this->get("/posts/1"); $check = fn () =>expect($post->status)->toBe("published");', 'tests/Feature/PostTest.php');

        $this->assertFalse($index->referencedWithoutBehaviouralAssertion('route::GET::/posts/{post}'));
    }

    #[Test]
    public function an_authorization_status_assertion_is_not_assertion_weak(): void
    {
        // For an access-control test the status check IS the behavioural claim — tagging it
        // "proves nothing" would be the false reassurance the certainty rule forbids.
        $index = new TestReferenceIndex();
        $index->addSource('<?php $this->get("/posts/1"); $response->assertForbidden();', 'tests/Feature/PostTest.php');

        $this->assertFalse($index->referencedWithoutBehaviouralAssertion('route::GET::/posts/{post}'));
    }

    #[Test]
    public function assert_status_is_weak_only_in_its_literal_smoke_form(): void
    {
        $smoke = new TestReferenceIndex();
        $smoke->addSource('<?php $this->get("/posts/1"); $response->assertStatus(200);', 'tests/Feature/PostTest.php');

        $this->assertTrue($smoke->referencedWithoutBehaviouralAssertion('route::GET::/posts/{post}'));

        $authz = new TestReferenceIndex();
        $authz->addSource('<?php $this->get("/posts/1"); $response->assertStatus(403);', 'tests/Feature/PostTest.php');

        $this->assertFalse($authz->referencedWithoutBehaviouralAssertion('route::GET::/posts/{post}'));
    }

    #[Test]
    public function all_referencing_files_must_grade_weak_for_the_sub_tag_to_apply(): void
    {
        $index = new TestReferenceIndex();
        $index->addSource('<?php $this->get("/posts/1"); $response->assertOk();', 'tests/Feature/ShallowTest.php');
        $index->addSource('<?php $this->get("/posts/1"); $this->assertDatabaseHas("posts", ["id" => 1]);', 'tests/Feature/RichTest.php');

        $this->assertFalse($index->referencedWithoutBehaviouralAssertion('route::GET::/posts/{post}'));
    }

    #[Test]
    public function a_fileless_reference_is_not_assertion_weak(): void
    {
        $index = $this->index('<?php $this->get("/errors/log"); $response->assertOk();');

        $this->assertTrue($index->hasReference('route::GET::/errors/log'));
        $this->assertFalse($index->referencedWithoutBehaviouralAssertion('route::GET::/errors/log'));
    }

    #[Test]
    public function the_runnable_file_scan_counts_only_conventionally_named_tests(): void
    {
        // The denominator behind `affected-tests`' share. It applies `runnableOnly()`'s rule, so a
        // helper, a trait or a base case under tests/ is not part of the suite size — a share
        // computed against those would understate every selection.
        $root = sys_get_temp_dir() . '/richter-runnable-' . bin2hex(random_bytes(8));
        @mkdir($root . '/tests/Feature', 0777, true);
        @mkdir($root . '/tests/Support', 0777, true);
        file_put_contents($root . '/tests/Feature/PostTest.php', "<?php\n");
        file_put_contents($root . '/tests/Support/InteractsWithPosts.php', "<?php\n");
        file_put_contents($root . '/tests/Feature/TestCase.php', "<?php\n");

        $files = TestReferenceIndex::runnableFiles($root . '/tests', $root);

        $this->assertSame(['tests/Feature/PostTest.php'], $files);

        foreach ((array) glob($root . '/tests/*/*.php') as $leftover) {
            if (is_string($leftover)) {
                File::delete($leftover);
            }
        }

        foreach ([$root . '/tests/Feature', $root . '/tests/Support', $root . '/tests', $root] as $directory) {
            rmdir($directory);
        }
    }

    #[Test]
    public function the_runnable_file_scan_answers_an_absent_tests_directory_with_nothing(): void
    {
        $this->assertSame([], TestReferenceIndex::runnableFiles(sys_get_temp_dir() . '/richter-no-such-dir-' . bin2hex(random_bytes(8))));
    }
}
