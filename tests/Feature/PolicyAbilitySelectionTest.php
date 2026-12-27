<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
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

    private const string PAGE_TEST = 'tests/Feature/CratePageTest.php';

    private const string POLICY = 'app/Policies/CratePolicy.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->autoload('App\\Crating\\', 'app/Crating/');
        $this->autoload('App\\Policies\\', 'app/Policies/');
        $this->write('app/Models/Crate.php', $this->model('Crate'));
        $this->write('app/Models/Barrel.php', $this->model('Barrel'));
        $this->write('tests/Unit/CratePolicyTest.php', "<?php\nuse App\\Policies\\CratePolicy;\nit('decides', fn () => expect(new CratePolicy()->view())->toBeTrue()->and(new CratePolicy()->viewAny())->toBeTrue());\n");
        $this->write(self::PAGE_TEST, "<?php\nit('shows a crate', fn () => \$this->get(route('crates.show', 1))->assertOk());\n");
        $this->route();
        $this->controller('return (string) $crate->getKey();');
    }

    private function model(string $name, string $attribute = '', string $parent = '\\Illuminate\\Database\\Eloquent\\Model'): string
    {
        return "<?php\nnamespace App\\Models;\n\n{$attribute}\nclass {$name} extends {$parent}\n{\n}\n";
    }

    private function policy(string $answer = 'true', string $ability = 'view', string $class = 'CratePolicy', string $more = '', string $signature = ''): string
    {
        return "<?php\nnamespace App\\Policies;\n\nclass {$class}{$signature}\n{\n    public function {$ability}(): bool\n    {\n        return {$answer};\n    }\n{$more}}\n";
    }

    /** PHP keeps the first class it loads under a name, so a test that autoloads its controller gives it a name of its own. */
    private function route(string $chain = '', string $controller = 'CrateController'): void
    {
        $this->write('routes/web.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/crates/{crate}', [\\App\\Http\\Controllers\\{$controller}::class, 'show'])->name('crates.show'){$chain};\n");
        require base_path('routes/web.php');
    }

    private function controller(string $body, string $parameter = 'Crate $crate', string $members = '', string $attribute = '', string $signature = 'final class CrateController'): void
    {
        $class = explode(' ', Str::after($signature, 'class '))[0];
        $this->write("app/Http/Controllers/{$class}.php", "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\Barrel;\nuse App\\Models\\Crate;\nuse Illuminate\\Support\\Facades\\Auth;\nuse Illuminate\\Support\\Facades\\Gate;\n\n{$signature}\n{\n{$members}\n    {$attribute}\n    public function show({$parameter})\n    {\n        {$body}\n    }\n}\n");
    }

    /** Classes that hold the names of abilities, some of them next to the policies. */
    private function abilityNames(): void
    {
        $this->write('app/Crating/CrateAbility.php', "<?php\nnamespace App\\Crating;\n\nenum CrateAbility: string\n{\n    case View = 'view';\n    case ViewAny = 'view-any';\n    case Print = 'print';\n}\n");
        $this->write('app/Crating/CrateKeys.php', "<?php\nnamespace App\\Crating;\n\nfinal class CrateKeys\n{\n    public const string VIEW = 'view';\n\n    public const array ALL = ['print', CrateAbility::View];\n}\n");
        $this->write('app/Policies/PolicyAbility.php', "<?php\nnamespace App\\Policies;\n\nenum PolicyAbility: string\n{\n    case View = 'view';\n}\n");
        $this->write('app/Policies/SharedPolicy.php', "<?php\nnamespace App\\Policies;\n\nabstract class SharedPolicy\n{\n    public const string VIEW = 'view';\n\n    public function view(): bool\n    {\n        return false;\n    }\n}\n");
        $this->write('app/Policies/ShelfPolicy.php', "<?php\nnamespace App\\Policies;\n\nfinal class ShelfPolicy extends SharedPolicy\n{\n}\n");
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
        $this->write('app/Policies/BarrelPolicy.php', $this->policy(class: 'BarrelPolicy'));
        $this->abilityNames();
        $this->write('app/Crating/ClosedBox.php', "<?php\nnamespace App\\Crating;\n\nfinal class ClosedBox\n{\n    public \\App\\Models\\Barrel \$inside;\n}\n");
        $this->write('app/Crating/OpenBox.php', "<?php\nnamespace App\\Crating;\n\nfinal class OpenBox\n{\n    public \$inside;\n}\n");
        $this->write('app/Crating/Stackable.php', "<?php\nnamespace App\\Crating;\n\ninterface Stackable\n{\n}\n");
        $this->controller($check, members: "    public \$thing;\n    private function look() { return request()->route('crate'); }");

        $this->assertSelectsThePage($ability);
    }

    /** @return iterable<string, array{0: string, 1?: string}> */
    public static function checks(): iterable
    {
        yield 'authorize' => ["\$this->authorize('view', \$crate);"];
        yield 'authorize with a class' => ["\$this->authorize('viewAny', Crate::class);", 'viewAny'];
        yield 'an ability in kebab case' => ["\$this->authorize('view-any', Crate::class);", 'viewAny'];
        yield 'authorize for another user' => ["\$this->authorizeForUser(\$crate->owner, 'view', \$crate);"];
        yield 'the gate' => ["Gate::authorize('view', \$crate);"];
        yield 'the gate for another user' => ["if (Gate::forUser(\$crate->owner)->denies('view', \$crate)) { abort(403); }"];
        yield 'an object of the gate' => ["\$gate = app(\\Illuminate\\Contracts\\Auth\\Access\\Gate::class); \$gate->allows('view', \$crate);"];
        yield 'a user' => ["abort_unless(Auth::user()?->can('view', \$crate), 403);"];
        yield 'one of several abilities' => ["abort_unless(request()->user()->canAny(['print', 'view'], \$crate), 403);"];
        yield 'a model with more arguments' => ["Gate::inspect('view', [\$crate, 'top']);"];
        yield 'named arguments' => ["Gate::authorize(arguments: \$crate, ability: 'view');"];
        yield 'an ability that the code computes' => ['$this->authorize($crate->ability, $crate);'];
        yield 'a value with no known type' => ["\$found = request()->route('crate'); \$this->authorize('view', \$found);"];
        yield 'one of several computed abilities' => ["\$found = request()->route('crate'); \$this->authorize(\$crate->isOpen() ? 'view' : 'open', \$found);"];
        yield 'an ability in a match' => ["\$found = request()->route('crate'); Gate::authorize(match (true) { \$crate->isOpen() => 'view', default => \$crate->ability }, \$found);"];
        yield 'an ability next to one that the code computes' => ["\$found = request()->route('crate'); Gate::any(['view', \$crate->ability], \$found);"];
        yield 'an ability in an enum' => ["\$found = request()->route('crate'); \$this->authorize(\\App\\Crating\\CrateAbility::ViewAny, \$found);", 'viewAny'];
        yield 'a model that is only sometimes known' => ["\$found = request()->route('crate'); if (\$found instanceof Barrel) { return 1; } \$this->authorize('view', \$found);"];
        yield 'a model that is known in one branch' => ["\$found = request('b') ? new Barrel() : request()->route('crate'); \$this->authorize('view', \$found);"];
        yield 'an ability in the value of an enum' => ["\$found = request()->route('crate'); \$this->authorize(\\App\\Crating\\CrateAbility::ViewAny->value, \$found);", 'viewAny'];
        yield 'a model that a method without a type gives in one branch' => ["\$found = request('b') ? new Barrel() : \$this->look(); \$this->authorize('view', \$found);"];
        yield 'a model that a property without a type gives' => ["\$this->authorize('view', \$this->thing ?? new Barrel());"];
        yield 'arguments that are unpacked' => ["\$found = request()->route('crate'); \$this->authorize('view', ...[\$found]);"];
        yield 'an ability of the policy that the code computes' => ['policy($crate)->{$crate->ability}(Auth::user(), $crate);'];
        yield 'the policy itself' => ['abort_unless(policy($crate)->view(Auth::user(), $crate), 403);'];
        yield 'the policy from the gate' => ["abort_unless(Gate::getPolicyFor(request()->route('crate'))->view(), 403);"];
        yield 'an anonymous class' => ["return new class { public function show() { return Gate::allows('view', request()->route('crate')); } };"];
        yield 'abilities in a constant' => ['Gate::any(\App\Crating\CrateKeys::ALL, $crate);'];
        yield 'abilities in a constant for an unknown model' => ["Gate::any(\\App\\Crating\\CrateKeys::ALL, request()->route('crate'));"];
        yield 'an enum next to the policies' => ["Gate::authorize(\\App\\Policies\\PolicyAbility::View, request()->route('crate'));"];
        yield 'a constant of a policy that others extend' => ["Gate::authorize(\\App\\Policies\\SharedPolicy::VIEW, request()->route('crate'));"];
        yield 'one of two types without a policy' => ["(function (Barrel|\\App\\Crating\\Stackable \$item) { \$this->authorize('view', \$item); })(request()->route('crate'));"];
        yield 'a property that one of two classes gives no type' => ["(function (\\App\\Crating\\ClosedBox|\\App\\Crating\\OpenBox \$box) { \$this->authorize('view', \$box->inside); })(request()->route('crate'));"];
        yield 'in a closure' => ["return collect([1])->filter(fn (): bool => Gate::allows('view', \$crate));"];
    }

    #[Test]
    #[DataProvider('routeChecks')]
    public function a_changed_ability_selects_the_tests_of_a_route_that_checks_it(string $chain, string $signature = 'class PlainCrateController', string $members = ''): void
    {
        $this->autoload('App\\Http\\Controllers\\', 'app/Http/Controllers/');
        $this->autoload('App\\Models\\', 'app/Models/');
        $this->controller('return 1;', members: $members, signature: $signature);
        $class = explode(' ', Str::after($signature, 'class '))[0];
        Route::middlewareGroup('crate-pages', ['can:view,' . 'App\\Models\\Crate']);
        Route::aliasMiddleware('ability', Authorize::class);
        $this->route($chain, $class);
        $this->write('app/Policies/BarrelPolicy.php', $this->policy(class: 'BarrelPolicy'));

        $this->assertSelectsThePage();
    }

    /** @return iterable<string, array{0: string, 1?: string, 2?: string}> */
    public static function routeChecks(): iterable
    {
        yield 'can' => ["->can('view', 'crate')"];
        yield 'can with a class' => ["->can('view', \\App\\Models\\Crate::class)"];
        yield 'a group' => ["->middleware('crate-pages')"];
        yield 'another alias' => ["->middleware('ability:view,crate')"];
        yield 'middleware by class' => ["->middleware(\\Illuminate\\Auth\\Middleware\\Authorize::using('view', 'crate'))"];
        yield 'the constructor of the controller' => ['', 'class GuardedCrateController extends \\Illuminate\\Routing\\Controller', "    public function __construct() { \$this->middleware('can:view,crate'); }"];
        yield 'a constructor that fails' => ['', 'class FailingCrateController extends \\Illuminate\\Routing\\Controller', "    public function __construct() { \$this->middleware('can:view,' . Crate::class); throw new \\RuntimeException('built'); }"];
        yield 'middleware by class in the constructor' => ['', 'class UsingCrateController extends \\Illuminate\\Routing\\Controller', "    public function __construct() { \$this->middleware(['auth', \\Illuminate\\Auth\\Middleware\\Authorize::using('view', 'crate')]); }"];
        yield 'a resource controller' => ['', 'class ResourceCrateController extends \\Illuminate\\Routing\\Controller', "    use \\Illuminate\\Foundation\\Auth\\Access\\AuthorizesRequests;\n    public function __construct() { \$this->authorizeResource(Crate::class); }"];
        yield 'the list of the controller' => ['', 'class ListedCrateController implements \\Illuminate\\Routing\\Controllers\\HasMiddleware', "    public static function middleware(): array { return [new \\Illuminate\\Routing\\Controllers\\Middleware('can:view,crate')]; }"];
        yield 'a parameter with no known type' => ["->can('view', 'rack')"];
    }

    #[Test]
    #[DataProvider('viewChecks')]
    public function a_changed_ability_selects_the_tests_of_a_view_that_checks_it(string $check): void
    {
        $this->abilityNames();
        $this->controller("return view('crates.show', ['crate' => \$crate]);");
        $this->write('resources/views/crates/show.blade.php', "<div>\n{$check}\n</div>\n");

        $this->assertSelectsThePage();
    }

    /** @return iterable<string, array{string}> */
    public static function viewChecks(): iterable
    {
        yield 'can' => ["@can('view', \$crate) x @endcan"];
        yield 'cannot' => ['@cannot("view", $crate) x @endcannot'];
        yield 'canany' => ["@canany(['print', 'view'], \$crate) x @endcanany"];
        yield 'else' => ["@can('print') x @elsecan('view', \$crate) y @endcan"];
        yield 'a class' => ["@can('view', App\\Models\\Crate::class) x @endcan"];
        yield 'a class with other arguments' => ["@can('view', [\\App\\Models\\Crate::class, 1]) x @endcan"];
        yield 'an ability in a constant' => ['@can(App\\Crating\\CrateKeys::VIEW, $crate) x @endcan'];
        yield 'an ability in the value of an enum' => ['@can(App\Crating\CrateAbility::View->value, $crate) x @endcan'];
        yield 'abilities in an enum' => ['@canany([App\Crating\CrateAbility::Print, App\Crating\CrateAbility::View], $crate) x @endcanany'];
        yield 'abilities in a string and in an enum' => ['@canany(["print", App\Crating\CrateAbility::View], $crate) x @endcanany'];
        yield 'abilities in a constant' => ['@canany(App\Crating\CrateKeys::ALL, $crate) x @endcanany'];
        yield 'one of two abilities' => ['@can($crate->exists ? "view" : "print", $crate) x @endcan'];
        yield 'an ability that a call gives' => ['@can($crate->abilityFor([1, 2]), App\Models\Crate::class) x @endcan'];
        yield 'an enum next to the policies' => ['@can(App\Policies\PolicyAbility::View, $crate) x @endcan'];
        yield 'an ability that the view computes' => ['@can($ability, App\\Models\\Crate::class) x @endcan'];
        yield 'an expression' => ["{{ auth()->user()?->can('view', \$crate) ? 'x' : 'y' }}"];
    }

    #[Test]
    public function a_changed_ability_selects_the_tests_of_a_route_closure_that_checks_it(): void
    {
        $this->write('routes/web.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Gate;\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/crates/{crate}', function (string \$crate) {\n    Gate::authorize('view', \$crate);\n})->name('crates.show');\n");
        require base_path('routes/web.php');

        $this->assertSelectsThePage();
    }

    #[Test]
    public function a_middleware_class_that_cannot_load_does_not_stop_the_graph(): void
    {
        $this->autoload('App\\Http\\Middleware\\', 'app/Http/Middleware/');
        $this->autoload('App\\Http\\Controllers\\', 'app/Http/Controllers/');
        $this->controller('return 1;', signature: 'class BrokenCrateController');
        $this->write('app/Http/Middleware/OrphanMiddleware.php', "<?php\nnamespace App\\Http\\Middleware;\n\nclass OrphanMiddleware extends MissingMiddleware\n{\n}\n");
        $this->route("->middleware([\\App\\Http\\Middleware\\OrphanMiddleware::class . ':1,2', 'can:view,crate'])", 'BrokenCrateController');

        $this->assertSelectsThePage();
    }

    #[Test]
    public function an_ability_in_a_private_constant_selects_the_tests_of_a_check(): void
    {
        $this->autoload('App\\Http\\Controllers\\', 'app/Http/Controllers/');
        $this->controller("\\Illuminate\\Support\\Facades\\Gate::authorize(self::ABILITY, request()->route('crate'));", members: "    private const string ABILITY = 'view';", signature: 'class ConstantCrateController');
        $this->route(controller: 'ConstantCrateController');

        $this->assertSelectsThePage();
    }

    #[Test]
    public function a_constant_that_a_child_class_replaces_selects_the_tests_of_a_check(): void
    {
        $this->autoload('App\\Http\\Controllers\\', 'app/Http/Controllers/');
        $this->controller('\Illuminate\Support\Facades\Gate::authorize(static::ABILITY, $crate);', members: "    protected const string ABILITY = 'print';", signature: 'abstract class ParentCrateController');
        $this->write('app/Http/Controllers/ChildCrateController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nfinal class ChildCrateController extends ParentCrateController\n{\n    protected const string ABILITY = 'view';\n}\n");
        $this->route(controller: 'ChildCrateController');

        $this->assertSelectsThePage();
    }

    #[Test]
    public function a_group_of_the_kernel_is_known_when_a_provider_gives_the_can_alias(): void
    {
        $this->autoload('App\\Http\\Controllers\\', 'app/Http/Controllers/');
        $this->controller('return 1;', signature: 'class KernelCrateController');
        // As in a command: no request has built the kernel yet.
        $this->app?->offsetUnset(Kernel::class);
        $this->app?->singleton(Kernel::class, HttpKernel::class);
        $this->app?->afterResolving(Kernel::class, static fn (HttpKernel $kernel): HttpKernel => $kernel->setMiddlewareGroups(['crate-staff' => ['can:view,' . 'App\\Models\\Crate']]));
        Route::aliasMiddleware('can', Authorize::class);
        $this->route("->middleware('crate-staff')", 'KernelCrateController');

        $this->assertSelectsThePage();
    }

    #[Test]
    public function middleware_that_a_provider_adds_to_a_group_selects_the_tests_of_its_routes(): void
    {
        $this->autoload('App\\Http\\Controllers\\', 'app/Http/Controllers/');
        $this->controller('return 1;', signature: 'class PushedCrateController');
        Route::pushMiddlewareToGroup('web', 'can:view,' . 'App\\Models\\Crate');
        $this->route("->middleware('web')", 'PushedCrateController');

        $this->assertSelectsThePage();
    }

    #[Test]
    public function an_excluded_group_that_reaches_itself_does_not_stop_the_graph(): void
    {
        $this->autoload('App\\Http\\Controllers\\', 'app/Http/Controllers/');
        $this->controller("\\Illuminate\\Support\\Facades\\Gate::authorize('view', \$crate);", signature: 'class CircularCrateController');
        Route::middlewareGroup('round', ['trip']);
        Route::middlewareGroup('trip', ['round']);
        $this->route("->withoutMiddleware('round')", 'CircularCrateController');

        $this->assertSelectsThePage();
    }

    #[Test]
    public function middleware_that_a_route_excludes_selects_nothing(): void
    {
        $this->autoload('App\\Http\\Controllers\\', 'app/Http/Controllers/');
        $this->controller('return 1;', signature: 'class OpenCrateController');
        Route::middlewareGroup('crate-pages', ['can:view,' . 'App\\Models\\Crate']);
        $this->route("->middleware('crate-pages')->withoutMiddleware('crate-pages')", 'OpenCrateController');
        $this->change([self::POLICY => [$this->policy('false'), $this->policy('true')]]);

        $this->assertSame(['tests/Unit/CratePolicyTest.php'], $this->select()['tests']);
    }

    #[Test]
    public function an_ability_that_another_ability_asks_for_selects_the_tests_of_a_check(): void
    {
        $this->controller("Gate::authorize('edit', request()->route('crate'));");
        // Another caller of the changed method, so that its class does not stand in for it.
        $this->write('app/Crating/Peek.php', "<?php\nnamespace App\\Crating;\n\nfinal class Peek\n{\n    public function show(\$found): bool\n    {\n        return \\Illuminate\\Support\\Facades\\Gate::allows('view', \$found);\n    }\n}\n");
        $edit = "    public function edit(\$user, \$crate): bool\n    {\n        return \$user->can('view', \$crate);\n    }\n";
        $this->change([self::POLICY => [$this->policy('false', more: $edit), $this->policy('true', more: $edit)]]);

        $this->assertContains(self::PAGE_TEST, $this->select()['tests']);
    }

    #[Test]
    #[DataProvider('modelsWithAType')]
    public function an_ability_under_the_name_that_an_alias_gives_selects_the_tests_of_a_check(string $model): void
    {
        $this->controller("{$model} \$this->authorize('view', \$crate);", $model === '' ? 'Crate $crate' : '');
        $this->write(self::POLICY, "<?php\nnamespace App\\Policies;\n\nclass CratePolicy\n{\n    use ReadsCrates { read as view; }\n}\n");
        $trait = static fn (string $answer): string => "<?php\nnamespace App\\Policies;\n\ntrait ReadsCrates\n{\n    public function read(): bool\n    {\n        return {$answer};\n    }\n}\n";
        $this->change(['app/Policies/ReadsCrates.php' => [$trait('false'), $trait('true')]]);

        $this->assertContains(self::PAGE_TEST, $this->select()['tests']);
    }

    #[Test]
    #[DataProvider('modelsWithAType')]
    public function an_ability_in_a_trait_next_to_a_trait_of_a_package_selects_the_tests_of_a_check(string $model): void
    {
        $this->controller("{$model} \$this->authorize('view', \$crate);", $model === '' ? 'Crate $crate' : '');
        $this->write(self::POLICY, "<?php\nnamespace App\\Policies;\n\nclass CratePolicy\n{\n    use \\Illuminate\\Auth\\Access\\HandlesAuthorization;\n    use ShowsCrates;\n}\n");
        $trait = static fn (string $answer): string => "<?php\nnamespace App\\Policies;\n\ntrait ShowsCrates\n{\n    public function view(): bool\n    {\n        return {$answer};\n    }\n}\n";
        $this->change(['app/Policies/ShowsCrates.php' => [$trait('false'), $trait('true')]]);

        $this->assertContains(self::PAGE_TEST, $this->select()['tests']);
    }

    #[Test]
    public function a_form_request_that_checks_an_ability_links_the_controller_that_takes_it(): void
    {
        $this->autoload('App\\Http\\Requests\\', 'app/Http/Requests/');
        $this->write('app/Http/Requests/ShowCrateRequest.php', "<?php\nnamespace App\\Http\\Requests;\n\nfinal class ShowCrateRequest extends \\Illuminate\\Foundation\\Http\\FormRequest\n{\n    public function authorize(): bool\n    {\n        return \$this->user()->can('view', \$this->route('crate'));\n    }\n}\n");
        $this->controller('return 1;', '\\App\\Http\\Requests\\ShowCrateRequest $request, Crate $crate');

        $this->assertSelectsThePage();
    }

    #[Test]
    public function an_ability_that_the_action_names_is_found_without_a_string(): void
    {
        $this->controller('$found = request()->route(\'crate\'); $this->authorize($found);');

        $this->assertSelectsThePage();
    }

    #[Test]
    #[DataProvider('policies')]
    public function the_policy_of_a_model_is_found_in_each_way_laravel_finds_it(string $file, string $class, string $attribute = '', string $provider = ''): void
    {
        $namespace = str_replace('/', '\\', ucfirst(dirname($file)));
        $source = static fn (string $answer): string => "<?php\nnamespace {$namespace};\n\nclass {$class}\n{\n    public function view(): bool\n    {\n        return {$answer};\n    }\n}\n";
        $this->write('app/Models/Crate.php', $this->model('Crate', $attribute));

        if ($provider !== '') {
            $this->write('app/Providers/CrateServiceProvider.php', "<?php\nnamespace App\\Providers;\n\nfinal class CrateServiceProvider extends \\Illuminate\\Support\\ServiceProvider\n{\n    public function boot(): void\n    {\n        {$provider}\n    }\n}\n");
        }

        $this->controller("\$this->authorize('view', \$crate);");
        $this->change([$file => [$source('false'), $source('true')]]);

        $this->assertContains(self::PAGE_TEST, $this->select()['tests']);
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: string, 3?: string}> */
    public static function policies(): iterable
    {
        yield 'by an attribute' => ['app/Crating/CrateRules.php', 'CrateRules', '#[\\Illuminate\\Database\\Eloquent\\Attributes\\UsePolicy(\\App\\Crating\\CrateRules::class)]'];
        yield 'by a call' => ['app/Crating/CrateAccess.php', 'CrateAccess', '', '\\Illuminate\\Support\\Facades\\Gate::policy(\\App\\Models\\Crate::class, \\App\\Crating\\CrateAccess::class);'];
        yield 'by its name in another namespace' => ['app/Crating/CratePolicy.php', 'CratePolicy'];
    }

    #[Test]
    public function a_check_on_a_parent_model_reaches_the_policy_of_a_child(): void
    {
        $this->write('app/Models/TallCrate.php', $this->model('TallCrate', parent: 'Crate'));
        $this->controller("\$this->authorize('view', \$crate);");
        $this->change(['app/Policies/TallCratePolicy.php' => [$this->policy('false', class: 'TallCratePolicy'), $this->policy('true', class: 'TallCratePolicy')]]);

        $this->assertContains(self::PAGE_TEST, $this->select()['tests']);
    }

    #[Test]
    #[DataProvider('modelsWithAType')]
    public function code_that_runs_with_every_ability_selects_the_tests_of_a_check(string $model): void
    {
        $this->controller("{$model} \$this->authorize('view', \$crate);", $model === '' ? 'Crate $crate' : '');
        $more = static fn (string $answer): string => "    public function before(): ?bool\n    {\n        return {$answer};\n    }\n";
        $this->change([self::POLICY => [$this->policy(more: $more('null')), $this->policy(more: $more('true'))]]);

        $this->assertContains(self::PAGE_TEST, $this->select()['tests']);
    }

    /** @return iterable<string, array{string}> */
    public static function modelsWithAType(): iterable
    {
        yield 'a typed model' => [''];
        yield 'a model with no known type' => ["\$crate = request()->route('crate');"];
    }

    #[Test]
    #[DataProvider('modelsWithAType')]
    public function an_ability_in_a_parent_of_the_policy_selects_the_tests_of_a_check(string $model): void
    {
        $this->controller("{$model} \$this->authorize('view', \$crate);", $model === '' ? 'Crate $crate' : '');
        $this->write(self::POLICY, "<?php\nnamespace App\\Policies;\n\nclass CratePolicy extends BaseRules\n{\n}\n");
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
        yield 'by its name' => ["Gate::authorize('printAll', request()->route('crate'));", 2];
        yield 'in kebab case' => ["\$this->authorize('print-all', request()->route('crate'));", 2];
        yield 'by the action' => ["\$found = request()->route('crate'); \$this->authorize(\$found);", 2];
        yield 'in a list in a constant' => ["return 1; } private const array NAMES = ['open', 'printAll']; private function ask() { Gate::any(self::NAMES, request()->route('crate'));", 2];
        yield 'on a policy in a variable' => ["\$policy = Gate::getPolicyFor(request()->route('crate')); return \$policy->printAll();", 2];
        yield 'after a long list' => ['return 1; } private const array LABELS = [' . str_repeat("'label' => 'Some text', ", 400) . "]; private function ask() { Gate::authorize('printAll', request()->route('crate'));", 2];
        yield 'in the name of an enum case' => ["return 1; } } enum CrateMark { case printAll; function ask() { return Gate::allows(self::printAll, request()->route('crate'));", 2];
        yield 'another ability' => ["\$this->authorize('view', \$crate); \$name = 'printAll';", 0];
    }

    #[Test]
    public function a_removed_before_method_needs_the_full_suite_when_code_checks_an_ability(): void
    {
        $this->controller("Gate::authorize('view', request()->route('crate'));");
        $before = "    public function before(): ?bool\n    {\n        return null;\n    }\n";
        $this->rewrite([self::POLICY => [$this->policy(more: $before), $this->policy()]]);

        $this->assertSame(2, $this->select()['exit']);
    }

    #[Test]
    public function a_removed_ability_of_a_policy_with_another_name_needs_the_full_suite(): void
    {
        $this->write('app/Models/Crate.php', $this->model('Crate', '#[\\Illuminate\\Database\\Eloquent\\Attributes\\UsePolicy(\\App\\Crating\\CrateRights::class)]'));
        $this->controller("Gate::authorize('printAll', request()->route('crate'));");
        $rights = static fn (string $ability): string => "<?php\nnamespace App\\Crating;\n\nclass CrateRights\n{\n    public function view(): bool\n    {\n        return true;\n    }\n{$ability}}\n";
        $this->rewrite(['app/Crating/CrateRights.php' => [$rights("    public function printAll(): bool\n    {\n        return true;\n    }\n"), $rights('')]]);

        $this->assertSame(2, $this->select()['exit']);
    }

    #[Test]
    #[DataProvider('holders')]
    public function a_removed_ability_in_a_class_that_a_policy_uses_needs_the_full_suite(string $file, string $kind, string $signature, string $use): void
    {
        $this->controller("Gate::authorize('printAll', request()->route('crate'));");
        $this->write(self::POLICY, $this->policy(more: $use, signature: $signature));
        $this->write('app/Crating/OuterRights.php', "<?php\nnamespace App\\Crating;\n\ntrait OuterRights\n{\n    use InnerRights;\n}\n");
        $name = basename($file, '.php');
        $source = static fn (string $ability): string => "<?php\nnamespace App\\Crating;\n\n{$kind} {$name}\n{\n    public function open(): bool\n    {\n        return true;\n    }\n{$ability}}\n";
        $this->rewrite([$file => [$source("    public function printAll(): bool\n    {\n        return true;\n    }\n"), $source('')]]);

        $this->assertSame(2, $this->select()['exit']);
    }

    #[Test]
    public function a_removed_method_that_the_policy_itself_calls_needs_the_full_suite(): void
    {
        $this->controller("Gate::authorize('view', request()->route('crate'));");
        $this->write(self::POLICY, $this->policy('$this->printAll()', more: "    use \\App\\Crating\\CrateRights;\n"));
        $trait = static fn (string $method): string => "<?php\nnamespace App\\Crating;\n\ntrait CrateRights\n{\n    public function open(): bool\n    {\n        return true;\n    }\n{$method}}\n";
        $this->rewrite(['app/Crating/CrateRights.php' => [$trait("    public function printAll(): bool\n    {\n        return true;\n    }\n"), $trait('')]]);

        $this->assertSame(2, $this->select()['exit']);
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function holders(): iterable
    {
        yield 'a parent' => ['app/Crating/BaseRights.php', 'class', ' extends \App\Crating\BaseRights', ''];
        yield 'a trait in a trait' => ['app/Crating/InnerRights.php', 'trait', '', "    use \\App\\Crating\\OuterRights;\n"];
    }

    #[Test]
    #[DataProvider('otherChecks')]
    public function a_check_that_cannot_run_the_policy_selects_nothing(string $check): void
    {
        $this->write('app/Policies/BarrelPolicy.php', $this->policy(class: 'BarrelPolicy'));
        $this->controller($check);
        $this->change([self::POLICY => [$this->policy('false'), $this->policy('true')]]);

        $this->assertSame(['tests/Unit/CratePolicyTest.php'], $this->select()['tests']);
    }

    /** @return iterable<string, array{string}> */
    public static function otherChecks(): iterable
    {
        yield 'another model' => ['$this->authorize(\'view\', new Barrel());'];
        yield 'no model' => ["Gate::authorize('view');"];
        yield 'another ability on an unknown model' => ["\$this->authorize('print', request()->route('crate'));"];
        yield 'an ability that the policy does not have' => ["\$this->authorize('print', \$crate);"];
        yield 'an amount' => ['$crate->terminal->authorize(100, $crate);'];
        yield 'a method of the same name' => ["\$crate->check('labels', \$crate);"];
    }
}
