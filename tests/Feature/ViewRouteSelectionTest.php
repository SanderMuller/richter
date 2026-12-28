<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Graph\CodeGraphBuilder;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A package controller can render a view of the app: `Route::view()`, a page of Laravel Fortify. No app
 * code leads from such a route to its view, nor from a view to a Livewire component that is itself a view.
 */
final class ViewRouteSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    private const string RULE = "<?php\nnamespace App\\Vaults;\n\nfinal class VaultRule\n{\n    public static function label(): bool\n    {\n        return true;\n    }\n}\n";

    private const string RULE_VIEW = '{{ \App\Vaults\VaultRule::label() }}';

    private const string EDIT_FORM = "<?php\nnew class extends \\Livewire\\Component {\n    public function rules(): array\n    {\n        return [\\App\\Vaults\\VaultRule::label()];\n    }\n} ?>\n<form></form>\n";

    private const string PAGE_TEST = "<?php\nit('opens', fn () => \$this->get('/vaults')->assertOk());\n";

    private const string UNPLACED = 'changed file(s) could not be placed in the graph (UNRESOLVED): app/Vaults/VaultRule.php';

    #[Test]
    public function a_changed_middleware_selects_the_tests_of_a_view_route(): void
    {
        $middleware = "<?php\nnamespace App\\Http\\Middleware;\n\nfinal class EnsureVaultKey\n{\n    public function handle(mixed \$request, \\Closure \$next): mixed\n    {\n        return true;\n    }\n}\n";
        $this->write('resources/views/vaults.blade.php', '<p>vaults</p>');
        $this->write('tests/Feature/VaultPageTest.php', self::PAGE_TEST);
        $this->write('tests/Feature/PackagedVaultPageTest.php', "<?php\nit('opens', fn () => \$this->get('/packaged-vaults')->assertOk());\n");
        $this->write('tests/Feature/OpenVaultPageTest.php', "<?php\nit('opens', fn () => \$this->get('/open-vaults')->assertOk());\n");
        $this->routes("Route::middleware(\\App\\Http\\Middleware\\EnsureVaultKey::class)->group(function () {\n    Route::view('/vaults', 'vaults');\n    Route::view('/packaged-vaults', 'package::vaults');\n    Route::view('/open-vaults', 'vaults')->withoutMiddleware(\\App\\Http\\Middleware\\EnsureVaultKey::class);\n});");
        $this->change(['app/Http/Middleware/EnsureVaultKey.php' => [$middleware, str_replace('return true', 'return false', $middleware)]]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/PackagedVaultPageTest.php', 'tests/Feature/VaultPageTest.php'], 'reasons' => []], $this->select());
    }

    /** The package is not installed here, so the test registers the route as its `Route::inertia()` macro does. */
    #[Test]
    public function a_changed_middleware_selects_the_tests_of_an_inertia_route(): void
    {
        $middleware = "<?php\nnamespace App\\Http\\Middleware;\n\nfinal class EnsureVaultPass\n{\n    public function handle(mixed \$request, \\Closure \$next): mixed\n    {\n        return true;\n    }\n}\n";
        $this->write('tests/Feature/VaultPageTest.php', self::PAGE_TEST);
        $this->write('routes/vaults.php', "<?php\nuse Illuminate\\Support\\Facades\\Route;\nRoute::inertia('/vaults', 'Vaults')->middleware(['auth', \\App\\Http\\Middleware\\EnsureVaultPass::class]);\n");
        Route::match(['GET', 'HEAD'], '/vaults', '\Inertia\Controller@__invoke')->defaults('component', 'Vaults')->defaults('props', [])->middleware(['auth', 'App\Http\Middleware\EnsureVaultPass']);
        $this->change(['app/Http/Middleware/EnsureVaultPass.php' => [$middleware, str_replace('return true', 'return false', $middleware)]]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/VaultPageTest.php'], 'reasons' => []], $this->select());
        $this->assertSame('authed', new CodeGraphBuilder()->build()->securityOf('route::GET::/vaults')['exposure'] ?? null);
    }

    #[Test]
    public function a_view_route_has_the_exposure_and_the_feature_flags_of_its_middleware(): void
    {
        $this->write('resources/views/vaults.blade.php', '<p>vaults</p>');
        $this->routes("Route::view('/vaults', 'vaults')->middleware('auth');\nRoute::view('/open-vaults', 'vaults');\nRoute::view('/flagged-vaults', 'vaults')->middleware('Laravel\\Pennant\\Middleware\\EnsureFeaturesAreActive:vaults');\nRoute::domain('a.test')->group(fn () => Route::view('/shared-vaults', 'vaults')->middleware('auth'));\nRoute::domain('b.test')->group(fn () => Route::view('/shared-vaults', 'vaults'));");
        $graph = new CodeGraphBuilder()->build();

        $this->assertSame('authed', $graph->securityOf('route::GET::/vaults')['exposure'] ?? null);
        $this->assertSame('public', $graph->securityOf('route::GET::/open-vaults')['exposure'] ?? null);
        $this->assertSame(['vaults'], $graph->gatesOf('route::GET::/flagged-vaults'));
        // One of the two routes has no guard, so the node that they share must not say that it has one.
        $this->assertNull($graph->securityOf('route::GET::/shared-vaults'));
    }

    /** @return Iterator<string, array{string}> */
    public static function fortifyViews(): Iterator
    {
        yield 'a name' => ["Fortify::resetPasswordView('vaults');"];
        yield 'a closure' => ["Fortify::resetPasswordView(fn (\$request) => view('vaults', ['request' => \$request]));"];
        yield 'a prefix' => ["Fortify::viewPrefix('vaults.');"];
    }

    #[DataProvider('fortifyViews')]
    #[Test]
    public function the_view_of_a_fortify_page_is_reached_from_its_route(string $registration): void
    {
        $this->fortifyPage($registration);
        $this->routes("Route::get('/vaults', 'Laravel\\Fortify\\Http\\Controllers\\NewPasswordController@create');");

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/VaultPageTest.php'], 'reasons' => []], $this->select());
    }

    /** Fortify registers no route for a feature that is off, so nothing is seen to render the view. */
    #[Test]
    public function the_view_of_a_fortify_page_without_a_route_is_not_reached(): void
    {
        $this->fortifyPage("Fortify::resetPasswordView('vaults');");

        $this->assertSame(['exit' => 2, 'tests' => [], 'reasons' => [self::UNPLACED]], $this->select());
        $this->assertSame([], new CodeGraphBuilder()->build()->nodesContaining('NewPasswordController'));
    }

    /** @return Iterator<string, array{string, string}> the file of the component, and the code that embeds it */
    public static function componentViews(): Iterator
    {
        yield 'in the Livewire directory' => ['livewire/vault/edit-form', '<livewire:vault.edit-form />'];
        yield 'in the components directory' => ['components/vault/edit-form', '<livewire:vault.edit-form :vault="$vault" />'];
        yield 'by directive' => ['livewire/vault/edit-form', "@livewire('vault.edit-form')"];
        yield 'with a bolt in the file name' => ['components/vault/⚡edit-form', '<livewire:vault.edit-form />'];
        yield 'as the index of a directory' => ['livewire/vault/edit-form/index', '<livewire:vault.edit-form />'];
        yield 'with the name of its directory' => ['livewire/vault/edit-form/edit-form', '<livewire:vault.edit-form />'];
    }

    #[DataProvider('componentViews')]
    #[Test]
    public function a_component_that_is_a_view_selects_the_tests_of_its_page_and_of_itself(string $file, string $embed): void
    {
        $this->vaultPage($file, $embed);
        $this->write('tests/Feature/VaultFormTest.php', "<?php\nit('saves', fn () => Livewire::actingAs(\$user)->test('vault.edit-form')->call('save'));\n");
        $this->write('tests/Feature/VaultFormNamesTest.php', "<?php\nit('mounts', fn (string \$name) => Livewire::test(\$name)->assertOk())->with(['vault.edit-form']);\n");
        $this->write('tests/Feature/OtherFormTest.php', "<?php\nit('saves', fn () => Livewire::test('vault.other-form')->call('save'));\n");

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/VaultFormNamesTest.php', 'tests/Feature/VaultFormTest.php', 'tests/Feature/VaultPageTest.php'], 'reasons' => []], $this->select());
    }

    /** A plain word is the name of many things, so it counts only where a view is rendered. */
    #[Test]
    public function a_component_with_a_plain_name_selects_only_the_tests_that_render_it(): void
    {
        $this->vaultPage('livewire/vault', '<livewire:vault />');
        $this->write('tests/Support/MountsVault.php', "<?php\nnamespace Tests\\Support;\ntrait MountsVault\n{\n    public function vault(): mixed\n    {\n        return Livewire::test('vault');\n    }\n}\n");
        $this->write('tests/Feature/VaultTraitTest.php', "<?php\nnamespace Tests\\Feature;\nuse Tests\\Support\\MountsVault;\nfinal class VaultTraitTest\n{\n    use MountsVault;\n}\n");
        $this->write('tests/Feature/VaultTagTest.php', "<?php\nit('renders', fn () => \$this->blade('<livewire:vault />'));\n");
        $this->write('tests/Feature/VaultWordTest.php', "<?php\ntest('vault', fn () => expect('vault')->toBe('vault'));\n");

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/VaultPageTest.php', 'tests/Feature/VaultTagTest.php', 'tests/Feature/VaultTraitTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_test_that_renders_a_reached_view_by_name_is_selected(): void
    {
        $this->vaultPage('livewire/vault/edit-form', '<livewire:vault.edit-form />');
        $this->write('tests/Feature/VaultViewTest.php', "<?php\nit('renders', fn () => \$this->view('vaults')->assertSee('a'));\n");

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/VaultPageTest.php', 'tests/Feature/VaultViewTest.php'], 'reasons' => []], $this->select());
        $this->assertStringContainsString('it names view::blade__vaults, which the change reaches', $this->explain('tests/Feature/VaultViewTest.php'));
    }

    /** @return Iterator<string, array{string, string}> */
    public static function unplacedComponents(): Iterator
    {
        yield 'embedded in a view that nothing renders' => ["Route::view('/other', 'other');", self::EDIT_FORM];
        yield 'a view that is no component' => ["Route::view('/vaults', 'vaults');", self::RULE_VIEW];
    }

    #[DataProvider('unplacedComponents')]
    #[Test]
    public function a_class_that_only_an_unreached_component_view_uses_is_not_placed(string $route, string $component): void
    {
        $this->vaultPage('livewire/vault/edit-form', '<livewire:vault.edit-form />', $route, $component);

        $this->assertSame(['exit' => 2, 'tests' => [], 'reasons' => [self::UNPLACED]], $this->select());
    }

    private function vaultPage(string $component, string $embed, string $route = "Route::view('/vaults', 'vaults');", string $source = self::EDIT_FORM): void
    {
        $this->write('resources/views/vaults.blade.php', $embed);
        $this->write("resources/views/{$component}.blade.php", $source);
        $this->write('tests/Feature/VaultPageTest.php', self::PAGE_TEST);
        $this->routes($route);
        $this->changeRule();
    }

    private function fortifyPage(string $registration): void
    {
        $this->write('app/Providers/VaultServiceProvider.php', "<?php\nnamespace App\\Providers;\n\nuse Laravel\\Fortify\\Fortify;\n\nfinal class VaultServiceProvider\n{\n    public function boot(): void\n    {\n        {$registration}\n    }\n}\n");
        $this->write(str_contains($registration, 'Prefix') ? 'resources/views/vaults/reset-password.blade.php' : 'resources/views/vaults.blade.php', self::RULE_VIEW);
        $this->write('tests/Feature/VaultPageTest.php', self::PAGE_TEST);
        $this->changeRule();
    }

    private function changeRule(): void
    {
        $this->autoload('App\Vaults\\', 'app/Vaults/');
        $this->change(['app/Vaults/VaultRule.php' => [self::RULE, str_replace('return true', 'return false', self::RULE)]]);
    }

    private function routes(string $source): void
    {
        $this->write('routes/vaults.php', "<?php\nuse Illuminate\\Support\\Facades\\Route;\n{$source}\n");
        Route::group([], base_path('routes/vaults.php'));
    }
}
