<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * Laravel finds the policy method from the ability that a check names. No app code calls the method, but
 * a change to it must select the tests that run the check.
 */
final class PolicyAbilitySelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    private const string PAGE_TEST = 'tests/Feature/ShelfPageTest.php';

    private const string POLICY = 'app/Policies/ShelfPolicy.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->autoload('App\\Shelving\\', 'app/Shelving/');
        $this->autoload('App\\Policies\\', 'app/Policies/');
        $this->write('app/Models/Shelf.php', $this->model('Shelf'));
        $this->write('app/Models/Box.php', $this->model('Box'));
        $this->write('tests/Unit/ShelfPolicyTest.php', "<?php\nuse App\\Policies\\ShelfPolicy;\nit('decides', fn () => expect(new ShelfPolicy()->view())->toBeTrue()->and(new ShelfPolicy()->viewAny())->toBeTrue());\n");
        $this->write(self::PAGE_TEST, "<?php\nit('shows a shelf', fn () => \$this->get(route('shelves.show', 1))->assertOk());\n");
        $this->route();
        $this->controller('return (string) $shelf->getKey();');
    }

    private function model(string $name, string $attribute = '', string $parent = '\\Illuminate\\Database\\Eloquent\\Model'): string
    {
        return "<?php\nnamespace App\\Models;\n\n{$attribute}\nclass {$name} extends {$parent}\n{\n}\n";
    }

    private function policy(string $answer = 'true', string $ability = 'view', string $class = 'ShelfPolicy', string $more = '', string $signature = ''): string
    {
        return "<?php\nnamespace App\\Policies;\n\nclass {$class}{$signature}\n{\n    public function {$ability}(): bool\n    {\n        return {$answer};\n    }\n{$more}}\n";
    }

    /** PHP keeps the first class it loads under a name, so a test that autoloads its controller gives it a name of its own. */
    private function route(string $chain = '', string $controller = 'ShelfController'): void
    {
        $this->write('routes/web.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/shelves/{shelf}', [\\App\\Http\\Controllers\\{$controller}::class, 'show'])->name('shelves.show'){$chain};\n");
        require base_path('routes/web.php');
    }

    private function controller(string $body, string $parameter = 'Shelf $shelf', string $members = '', string $attribute = '', string $signature = 'final class ShelfController'): void
    {
        $class = explode(' ', Str::after($signature, 'class '))[0];
        $this->write("app/Http/Controllers/{$class}.php", "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\Box;\nuse App\\Models\\Shelf;\nuse Illuminate\\Support\\Facades\\Auth;\nuse Illuminate\\Support\\Facades\\Gate;\n\n{$signature}\n{\n{$members}\n    {$attribute}\n    public function show({$parameter})\n    {\n        {$body}\n    }\n}\n");
    }

    private function assertSelectsThePage(string $ability = 'view'): void
    {
        $this->change([self::POLICY => [$this->policy('false', $ability), $this->policy('true', $ability)]]);
        $result = $this->select();

        $this->assertContains(self::PAGE_TEST, $result['tests']);
        $this->assertSame(0, $result['exit'], implode("\n", $result['reasons']));
    }

    #[Test]
    #[DataProvider('checks')]
    public function a_changed_ability_selects_the_tests_of_the_code_that_checks_it(string $check, string $ability = 'view'): void
    {
        $this->write('app/Policies/BoxPolicy.php', $this->policy(class: 'BoxPolicy'));
        $this->write('app/Shelving/ShelfAbility.php', "<?php\nnamespace App\\Shelving;\n\nenum ShelfAbility: string\n{\n    case ViewAny = 'view-any';\n}\n");
        $this->controller($check, members: "    public \$thing;\n    private function look() { return request()->route('shelf'); }");

        $this->assertSelectsThePage($ability);
    }

    /** @return iterable<string, array{0: string, 1?: string}> */
    public static function checks(): iterable
    {
        yield 'authorize' => ["\$this->authorize('view', \$shelf);"];
        yield 'authorize with a class' => ["\$this->authorize('viewAny', Shelf::class);", 'viewAny'];
        yield 'an ability in kebab case' => ["\$this->authorize('view-any', Shelf::class);", 'viewAny'];
        yield 'authorize for another user' => ["\$this->authorizeForUser(\$shelf->owner, 'view', \$shelf);"];
        yield 'the gate' => ["Gate::authorize('view', \$shelf);"];
        yield 'the gate for another user' => ["if (Gate::forUser(\$shelf->owner)->denies('view', \$shelf)) { abort(403); }"];
        yield 'an object of the gate' => ["\$gate = app(\\Illuminate\\Contracts\\Auth\\Access\\Gate::class); \$gate->allows('view', \$shelf);"];
        yield 'a user' => ["abort_unless(Auth::user()?->can('view', \$shelf), 403);"];
        yield 'one of several abilities' => ["abort_unless(request()->user()->canAny(['print', 'view'], \$shelf), 403);"];
        yield 'a model with more arguments' => ["Gate::inspect('view', [\$shelf, 'top']);"];
        yield 'named arguments' => ["Gate::authorize(arguments: \$shelf, ability: 'view');"];
        yield 'an ability that the code computes' => ['$this->authorize($shelf->ability, $shelf);'];
        yield 'a value with no known type' => ["\$found = request()->route('shelf'); \$this->authorize('view', \$found);"];
        yield 'one of several computed abilities' => ["\$found = request()->route('shelf'); \$this->authorize(\$shelf->isOpen() ? 'view' : 'open', \$found);"];
        yield 'an ability in a match' => ["\$found = request()->route('shelf'); Gate::authorize(match (true) { \$shelf->isOpen() => 'view', default => \$shelf->ability }, \$found);"];
        yield 'an ability next to one that the code computes' => ["\$found = request()->route('shelf'); Gate::any(['view', \$shelf->ability], \$found);"];
        yield 'an ability in an enum' => ["\$found = request()->route('shelf'); \$this->authorize(\\App\\Shelving\\ShelfAbility::ViewAny, \$found);", 'viewAny'];
        yield 'a model that is only sometimes known' => ["\$found = request()->route('shelf'); if (\$found instanceof Box) { return 1; } \$this->authorize('view', \$found);"];
        yield 'a model that is known in one branch' => ["\$found = request('b') ? new Box() : request()->route('shelf'); \$this->authorize('view', \$found);"];
        yield 'an ability in the value of an enum' => ["\$found = request()->route('shelf'); \$this->authorize(\\App\\Shelving\\ShelfAbility::ViewAny->value, \$found);", 'viewAny'];
        yield 'a model that a method without a type gives in one branch' => ["\$found = request('b') ? new Box() : \$this->look(); \$this->authorize('view', \$found);"];
        yield 'a model that a property without a type gives' => ["\$this->authorize('view', \$this->thing ?? new Box());"];
        yield 'the policy itself' => ['abort_unless(policy($shelf)->view(Auth::user(), $shelf), 403);'];
        yield 'the policy from the gate' => ["abort_unless(Gate::getPolicyFor(request()->route('shelf'))->view(), 403);"];
        yield 'an anonymous class' => ["return new class { public function show() { return Gate::allows('view', request()->route('shelf')); } };"];
        yield 'in a closure' => ["return collect([1])->filter(fn (): bool => Gate::allows('view', \$shelf));"];
    }

    #[Test]
    #[DataProvider('routeChecks')]
    public function a_changed_ability_selects_the_tests_of_a_route_that_checks_it(string $chain, string $signature = 'class PlainShelfController', string $members = ''): void
    {
        $this->autoload('App\\Http\\Controllers\\', 'app/Http/Controllers/');
        $this->autoload('App\\Models\\', 'app/Models/');
        $this->controller('return 1;', members: $members, signature: $signature);
        $class = explode(' ', Str::after($signature, 'class '))[0];
        Route::middlewareGroup('shelf-pages', ['can:view,' . 'App\\Models\\Shelf']);
        Route::aliasMiddleware('ability', Authorize::class);
        $this->route($chain, $class);
        $this->write('app/Policies/BoxPolicy.php', $this->policy(class: 'BoxPolicy'));

        $this->assertSelectsThePage();
    }

    /** @return iterable<string, array{0: string, 1?: string, 2?: string}> */
    public static function routeChecks(): iterable
    {
        yield 'can' => ["->can('view', 'shelf')"];
        yield 'can with a class' => ["->can('view', \\App\\Models\\Shelf::class)"];
        yield 'a group' => ["->middleware('shelf-pages')"];
        yield 'another alias' => ["->middleware('ability:view,shelf')"];
        yield 'middleware by class' => ["->middleware(\\Illuminate\\Auth\\Middleware\\Authorize::using('view', 'shelf'))"];
        yield 'the constructor of the controller' => ['', 'class GuardedShelfController extends \\Illuminate\\Routing\\Controller', "    public function __construct() { \$this->middleware('can:view,shelf'); }"];
        yield 'a constructor that fails' => ['', 'class FailingShelfController extends \\Illuminate\\Routing\\Controller', "    public function __construct() { \$this->middleware('can:view,' . Shelf::class); throw new \\RuntimeException('built'); }"];
        yield 'middleware by class in the constructor' => ['', 'class UsingShelfController extends \\Illuminate\\Routing\\Controller', "    public function __construct() { \$this->middleware(['auth', \\Illuminate\\Auth\\Middleware\\Authorize::using('view', 'shelf')]); }"];
        yield 'a resource controller' => ['', 'class ResourceShelfController extends \\Illuminate\\Routing\\Controller', "    use \\Illuminate\\Foundation\\Auth\\Access\\AuthorizesRequests;\n    public function __construct() { \$this->authorizeResource(Shelf::class); }"];
        yield 'the list of the controller' => ['', 'class ListedShelfController implements \\Illuminate\\Routing\\Controllers\\HasMiddleware', "    public static function middleware(): array { return [new \\Illuminate\\Routing\\Controllers\\Middleware('can:view,shelf')]; }"];
        yield 'a parameter with no known type' => ["->can('view', 'rack')"];
    }

    #[Test]
    #[DataProvider('viewChecks')]
    public function a_changed_ability_selects_the_tests_of_a_view_that_checks_it(string $check): void
    {
        $this->write('app/Shelving/ShelfKeys.php', "<?php\nnamespace App\\Shelving;\n\nfinal class ShelfKeys\n{\n    public const string VIEW = 'view';\n}\n");
        $this->controller("return view('shelves.show', ['shelf' => \$shelf]);");
        $this->write('resources/views/shelves/show.blade.php', "<div>\n{$check}\n</div>\n");

        $this->assertSelectsThePage();
    }

    /** @return iterable<string, array{string}> */
    public static function viewChecks(): iterable
    {
        yield 'can' => ["@can('view', \$shelf) x @endcan"];
        yield 'cannot' => ['@cannot("view", $shelf) x @endcannot'];
        yield 'canany' => ["@canany(['print', 'view'], \$shelf) x @endcanany"];
        yield 'else' => ["@can('print') x @elsecan('view', \$shelf) y @endcan"];
        yield 'a class' => ["@can('view', App\\Models\\Shelf::class) x @endcan"];
        yield 'a class with other arguments' => ["@can('view', [\\App\\Models\\Shelf::class, 1]) x @endcan"];
        yield 'an ability in a constant' => ['@can(App\\Shelving\\ShelfKeys::VIEW, $shelf) x @endcan'];
        yield 'an ability that the view computes' => ['@can($ability, App\\Models\\Shelf::class) x @endcan'];
        yield 'an expression' => ["{{ auth()->user()?->can('view', \$shelf) ? 'x' : 'y' }}"];
    }

    #[Test]
    public function a_changed_ability_selects_the_tests_of_a_route_closure_that_checks_it(): void
    {
        $this->write('routes/web.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Gate;\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/shelves/{shelf}', function (string \$shelf) {\n    Gate::authorize('view', \$shelf);\n})->name('shelves.show');\n");
        require base_path('routes/web.php');

        $this->assertSelectsThePage();
    }

    #[Test]
    public function a_middleware_class_that_cannot_load_does_not_stop_the_graph(): void
    {
        $this->autoload('App\\Http\\Middleware\\', 'app/Http/Middleware/');
        $this->autoload('App\\Http\\Controllers\\', 'app/Http/Controllers/');
        $this->controller('return 1;', signature: 'class BrokenShelfController');
        $this->write('app/Http/Middleware/OrphanMiddleware.php', "<?php\nnamespace App\\Http\\Middleware;\n\nclass OrphanMiddleware extends MissingMiddleware\n{\n}\n");
        $this->route("->middleware([\\App\\Http\\Middleware\\OrphanMiddleware::class . ':1,2', 'can:view,shelf'])", 'BrokenShelfController');

        $this->assertSelectsThePage();
    }

    #[Test]
    public function an_ability_in_a_private_constant_selects_the_tests_of_a_check(): void
    {
        $this->autoload('App\\Http\\Controllers\\', 'app/Http/Controllers/');
        $this->controller("\\Illuminate\\Support\\Facades\\Gate::authorize(self::ABILITY, request()->route('shelf'));", members: "    private const string ABILITY = 'view';", signature: 'class ConstantShelfController');
        $this->route(controller: 'ConstantShelfController');

        $this->assertSelectsThePage();
    }

    #[Test]
    public function middleware_that_a_provider_adds_to_a_group_selects_the_tests_of_its_routes(): void
    {
        $this->autoload('App\\Http\\Controllers\\', 'app/Http/Controllers/');
        $this->controller('return 1;', signature: 'class PushedShelfController');
        Route::pushMiddlewareToGroup('web', 'can:view,' . 'App\\Models\\Shelf');
        $this->route("->middleware('web')", 'PushedShelfController');

        $this->assertSelectsThePage();
    }

    #[Test]
    public function middleware_that_a_route_excludes_selects_nothing(): void
    {
        $this->autoload('App\\Http\\Controllers\\', 'app/Http/Controllers/');
        $this->controller('return 1;', signature: 'class OpenShelfController');
        Route::middlewareGroup('shelf-pages', ['can:view,' . 'App\\Models\\Shelf']);
        $this->route("->middleware('shelf-pages')->withoutMiddleware('shelf-pages')", 'OpenShelfController');
        $this->change([self::POLICY => [$this->policy('false'), $this->policy('true')]]);

        $this->assertSame(['tests/Unit/ShelfPolicyTest.php'], $this->select()['tests']);
    }

    #[Test]
    public function an_ability_that_another_ability_asks_for_selects_the_tests_of_a_check(): void
    {
        $this->controller("Gate::authorize('edit', request()->route('shelf'));");
        // Another caller of the changed method, so that its class does not stand in for it.
        $this->write('app/Shelving/Peek.php', "<?php\nnamespace App\\Shelving;\n\nfinal class Peek\n{\n    public function show(\$found): bool\n    {\n        return \\Illuminate\\Support\\Facades\\Gate::allows('view', \$found);\n    }\n}\n");
        $edit = "    public function edit(\$user, \$shelf): bool\n    {\n        return \$user->can('view', \$shelf);\n    }\n";
        $this->change([self::POLICY => [$this->policy('false', more: $edit), $this->policy('true', more: $edit)]]);

        $this->assertContains(self::PAGE_TEST, $this->select()['tests']);
    }

    #[Test]
    #[DataProvider('modelsWithAType')]
    public function an_ability_under_the_name_that_an_alias_gives_selects_the_tests_of_a_check(string $model): void
    {
        $this->controller("{$model} \$this->authorize('view', \$shelf);", $model === '' ? 'Shelf $shelf' : '');
        $this->write(self::POLICY, "<?php\nnamespace App\\Policies;\n\nclass ShelfPolicy\n{\n    use ReadsShelves { read as view; }\n}\n");
        $trait = static fn (string $answer): string => "<?php\nnamespace App\\Policies;\n\ntrait ReadsShelves\n{\n    public function read(): bool\n    {\n        return {$answer};\n    }\n}\n";
        $this->change(['app/Policies/ReadsShelves.php' => [$trait('false'), $trait('true')]]);

        $this->assertContains(self::PAGE_TEST, $this->select()['tests']);
    }

    #[Test]
    #[DataProvider('modelsWithAType')]
    public function an_ability_in_a_trait_next_to_a_trait_of_a_package_selects_the_tests_of_a_check(string $model): void
    {
        $this->controller("{$model} \$this->authorize('view', \$shelf);", $model === '' ? 'Shelf $shelf' : '');
        $this->write(self::POLICY, "<?php\nnamespace App\\Policies;\n\nclass ShelfPolicy\n{\n    use \\Illuminate\\Auth\\Access\\HandlesAuthorization;\n    use ShowsShelves;\n}\n");
        $trait = static fn (string $answer): string => "<?php\nnamespace App\\Policies;\n\ntrait ShowsShelves\n{\n    public function view(): bool\n    {\n        return {$answer};\n    }\n}\n";
        $this->change(['app/Policies/ShowsShelves.php' => [$trait('false'), $trait('true')]]);

        $this->assertContains(self::PAGE_TEST, $this->select()['tests']);
    }

    #[Test]
    public function a_form_request_that_checks_an_ability_links_the_controller_that_takes_it(): void
    {
        $this->autoload('App\\Http\\Requests\\', 'app/Http/Requests/');
        $this->write('app/Http/Requests/ShowShelfRequest.php', "<?php\nnamespace App\\Http\\Requests;\n\nfinal class ShowShelfRequest extends \\Illuminate\\Foundation\\Http\\FormRequest\n{\n    public function authorize(): bool\n    {\n        return \$this->user()->can('view', \$this->route('shelf'));\n    }\n}\n");
        $this->controller('return 1;', '\\App\\Http\\Requests\\ShowShelfRequest $request, Shelf $shelf');

        $this->assertSelectsThePage();
    }

    #[Test]
    public function an_ability_that_the_action_names_is_found_without_a_string(): void
    {
        $this->controller('$found = request()->route(\'shelf\'); $this->authorize($found);');

        $this->assertSelectsThePage();
    }

    #[Test]
    #[DataProvider('policies')]
    public function the_policy_of_a_model_is_found_in_each_way_laravel_finds_it(string $file, string $class, string $attribute = '', string $provider = ''): void
    {
        $namespace = str_replace('/', '\\', ucfirst(dirname($file)));
        $source = static fn (string $answer): string => "<?php\nnamespace {$namespace};\n\nclass {$class}\n{\n    public function view(): bool\n    {\n        return {$answer};\n    }\n}\n";
        $this->write('app/Models/Shelf.php', $this->model('Shelf', $attribute));

        if ($provider !== '') {
            $this->write('app/Providers/ShelfServiceProvider.php', "<?php\nnamespace App\\Providers;\n\nfinal class ShelfServiceProvider extends \\Illuminate\\Support\\ServiceProvider\n{\n    public function boot(): void\n    {\n        {$provider}\n    }\n}\n");
        }

        $this->controller("\$this->authorize('view', \$shelf);");
        $this->change([$file => [$source('false'), $source('true')]]);

        $this->assertContains(self::PAGE_TEST, $this->select()['tests']);
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: string, 3?: string}> */
    public static function policies(): iterable
    {
        yield 'by an attribute' => ['app/Shelving/ShelfRules.php', 'ShelfRules', '#[\\Illuminate\\Database\\Eloquent\\Attributes\\UsePolicy(\\App\\Shelving\\ShelfRules::class)]'];
        yield 'by a call' => ['app/Shelving/ShelfAccess.php', 'ShelfAccess', '', '\\Illuminate\\Support\\Facades\\Gate::policy(\\App\\Models\\Shelf::class, \\App\\Shelving\\ShelfAccess::class);'];
        yield 'by its name in another namespace' => ['app/Shelving/ShelfPolicy.php', 'ShelfPolicy'];
    }

    #[Test]
    public function a_check_on_a_parent_model_reaches_the_policy_of_a_child(): void
    {
        $this->write('app/Models/TallShelf.php', $this->model('TallShelf', parent: 'Shelf'));
        $this->controller("\$this->authorize('view', \$shelf);");
        $this->change(['app/Policies/TallShelfPolicy.php' => [$this->policy('false', class: 'TallShelfPolicy'), $this->policy('true', class: 'TallShelfPolicy')]]);

        $this->assertContains(self::PAGE_TEST, $this->select()['tests']);
    }

    #[Test]
    #[DataProvider('modelsWithAType')]
    public function code_that_runs_with_every_ability_selects_the_tests_of_a_check(string $model): void
    {
        $this->controller("{$model} \$this->authorize('view', \$shelf);", $model === '' ? 'Shelf $shelf' : '');
        $more = static fn (string $answer): string => "    public function before(): ?bool\n    {\n        return {$answer};\n    }\n";
        $this->change([self::POLICY => [$this->policy(more: $more('null')), $this->policy(more: $more('true'))]]);

        $this->assertContains(self::PAGE_TEST, $this->select()['tests']);
    }

    /** @return iterable<string, array{string}> */
    public static function modelsWithAType(): iterable
    {
        yield 'a typed model' => [''];
        yield 'a model with no known type' => ["\$shelf = request()->route('shelf');"];
    }

    #[Test]
    #[DataProvider('modelsWithAType')]
    public function an_ability_in_a_parent_of_the_policy_selects_the_tests_of_a_check(string $model): void
    {
        $this->controller("{$model} \$this->authorize('view', \$shelf);", $model === '' ? 'Shelf $shelf' : '');
        $this->write(self::POLICY, "<?php\nnamespace App\\Policies;\n\nclass ShelfPolicy extends BaseRules\n{\n}\n");
        $this->change(['app/Policies/BaseRules.php' => [$this->policy('false', class: 'BaseRules'), $this->policy('true', class: 'BaseRules')]]);

        $this->assertContains(self::PAGE_TEST, $this->select()['tests']);
    }

    #[Test]
    #[DataProvider('checksOfARemovedAbility')]
    public function a_removed_ability_that_code_still_asks_for_needs_the_full_suite(string $check, int $exit): void
    {
        $this->controller($check);
        $method = static fn (string $name): string => "    public function {$name}(): bool\n    {\n        return true;\n    }\n";
        $this->rewrite([self::POLICY => [$this->policy(ability: 'printAll', more: $method('view')), $this->policy(ability: 'view')]]);

        $this->assertSame($exit, $this->select()['exit']);
    }

    /** @return iterable<string, array{string, int}> */
    public static function checksOfARemovedAbility(): iterable
    {
        yield 'by its name' => ["Gate::authorize('printAll', request()->route('shelf'));", 2];
        yield 'in kebab case' => ["\$this->authorize('print-all', request()->route('shelf'));", 2];
        yield 'by the action' => ["\$found = request()->route('shelf'); \$this->authorize(\$found);", 2];
        yield 'another ability' => ["\$this->authorize('view', \$shelf); \$name = 'printAll';", 0];
    }

    #[Test]
    public function a_removed_ability_of_a_policy_with_another_name_needs_the_full_suite(): void
    {
        $this->write('app/Models/Shelf.php', $this->model('Shelf', '#[\\Illuminate\\Database\\Eloquent\\Attributes\\UsePolicy(\\App\\Shelving\\ShelfRights::class)]'));
        $this->controller("Gate::authorize('printAll', request()->route('shelf'));");
        $rights = static fn (string $ability): string => "<?php\nnamespace App\\Shelving;\n\nclass ShelfRights\n{\n    public function view(): bool\n    {\n        return true;\n    }\n{$ability}}\n";
        $this->rewrite(['app/Shelving/ShelfRights.php' => [$rights("    public function printAll(): bool\n    {\n        return true;\n    }\n"), $rights('')]]);

        $this->assertSame(2, $this->select()['exit']);
    }

    #[Test]
    #[DataProvider('otherChecks')]
    public function a_check_that_cannot_run_the_policy_selects_nothing(string $check): void
    {
        $this->write('app/Policies/BoxPolicy.php', $this->policy(class: 'BoxPolicy'));
        $this->controller($check);
        $this->change([self::POLICY => [$this->policy('false'), $this->policy('true')]]);

        $this->assertSame(['tests/Unit/ShelfPolicyTest.php'], $this->select()['tests']);
    }

    /** @return iterable<string, array{string}> */
    public static function otherChecks(): iterable
    {
        yield 'another model' => ['$this->authorize(\'view\', new Box());'];
        yield 'no model' => ["Gate::authorize('view');"];
        yield 'another ability on an unknown model' => ["\$this->authorize('print', request()->route('shelf'));"];
        yield 'an ability that the policy does not have' => ["\$this->authorize('print', \$shelf);"];
        yield 'an amount' => ['$shelf->terminal->authorize(100, $shelf);'];
        yield 'a method of the same name' => ["\$shelf->check('labels', \$shelf);"];
    }
}
