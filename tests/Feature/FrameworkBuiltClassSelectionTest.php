<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\FakesGit;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A changed class that the framework or a package builds, with no edge leading to it: a child model
 * a parent's query returns, or an action a provider registers by class name. The tests that run it
 * cannot be found, so the selection is not determinable.
 */
final class FrameworkBuiltClassSelectionTest extends TestCase
{
    use FakesGit;

    /** @var list<string> */
    private array $written = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->written) as $file) {
            File::delete(base_path($file));
        }

        foreach (['app/Actions', 'app/Services', 'app/Http/Requests', 'app/Collections', 'app/Support'] as $dir) {
            File::deleteDirectory(base_path($dir));
        }

        parent::tearDown();
    }

    private function write(string $file, string $source): void
    {
        File::ensureDirectoryExists(dirname(base_path($file)));
        File::put(base_path($file), $source);
        $this->written[] = $file;
    }

    /** @param  array<string, array{0: string, 1: string}>  $changes  file => [base, head]; each pair differs in one line */
    private function change(array $changes): void
    {
        $diff = '';

        foreach ($changes as $file => [$base, $head]) {
            $this->write($file, $head);
            $baseLines = explode("\n", $base);
            $headLines = explode("\n", $head);
            $line = 0;

            while ($baseLines[$line] === $headLines[$line]) {
                ++$line;
            }

            $number = $line + 1;
            $diff .= "diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n@@ -{$number},1 +{$number},1 @@\n-{$baseLines[$line]}\n+{$headLines[$line]}\n";
        }

        $bases = array_map(static fn (array $pair): string => $pair[0], $changes);

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*show*' => static function (PendingProcess $process) use ($bases): ProcessResult {
                $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

                foreach ($bases as $file => $base) {
                    if (str_contains($command, $file)) {
                        return Process::result($base);
                    }
                }

                return Process::result(errorOutput: 'bad object', exitCode: 128);
            },
            '*status*' => Process::result(''),
            '*diff*' => Process::result($diff),
        ]);
    }

    /** @param  list<array{0: string, 1: string, 2: string}>  $routes  uri, action source, name */
    private function routes(array $routes): void
    {
        $web = "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\n";

        foreach ($routes as [$uri, $action, $name]) {
            $web .= "Route::get('{$uri}', {$action})->name('{$name}');\n";
            Route::get($uri, static fn (): string => '')->name($name);
        }

        $this->write('routes/web.php', $web);
    }

    /** @return array{exit: int, tests: list<string>, reasons: list<string>} */
    private function select(): array
    {
        $this->withoutMockingConsoleOutput();
        $exit = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--json' => true, '--no-cache' => true]);
        $output = Artisan::output();
        $document = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($document);
        $this->assertIsArray($document['tests'] ?? null);
        $this->assertIsArray($document['reasons'] ?? null);

        return [
            'exit' => $exit,
            'tests' => array_values(array_filter($document['tests'], is_string(...))),
            'reasons' => array_values(array_filter($document['reasons'], is_string(...))),
        ];
    }

    /** A garage page that loads its vehicles, some of which are cars. */
    private function garage(): void
    {
        $this->write('app/Models/Vehicle.php', "<?php\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Model;\n\nclass Vehicle extends Model\n{\n}\n");
        $this->write('app/Models/Garage.php', "<?php\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Model;\nuse Illuminate\\Database\\Eloquent\\Relations\\HasMany;\n\nfinal class Garage extends Model\n{\n    public function vehicles(): HasMany\n    {\n        return \$this->hasMany(Vehicle::class);\n    }\n}\n");
        $this->write('app/Http/Controllers/GarageController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\Garage;\n\nfinal class GarageController\n{\n    public function show(Garage \$garage): string\n    {\n        return (string) \$garage->vehicles->count();\n    }\n}\n");
        $this->routes([['/garages/{garage}', "[\\App\\Http\\Controllers\\GarageController::class, 'show']", 'garages.show']]);
        $this->write('tests/Feature/GaragePageTest.php', "<?php\nit('shows a garage', fn () => \$this->get(route('garages.show', 1))->assertOk());\n");
    }

    private function car(string $column): string
    {
        return "<?php\nnamespace App\\Models;\n\nfinal class Car extends Vehicle\n{\n    protected static function booted(): void\n    {\n        static::addGlobalScope('road', fn (\$query) => \$query->where('{$column}', true));\n    }\n}\n";
    }

    private function action(string $key): string
    {
        return "<?php\nnamespace App\\Actions;\n\nuse Illuminate\\Contracts\\Support\\Responsable;\n\nfinal class ShowWelcome implements Responsable\n{\n    public function toResponse(\$request): string\n    {\n        return '{$key}';\n    }\n}\n";
    }

    private function registeredAction(): void
    {
        $this->write('app/Providers/WelcomeServiceProvider.php', "<?php\nnamespace App\\Providers;\n\nuse App\\Actions\\ShowWelcome;\nuse Illuminate\\Support\\ServiceProvider;\n\nfinal class WelcomeServiceProvider extends ServiceProvider\n{\n    public function register(): void\n    {\n        \$this->app->instance('welcome.action', ShowWelcome::class);\n    }\n}\n");
        $this->write('tests/Feature/WelcomeTest.php', "<?php\nit('welcomes', fn () => \$this->get('/welcome')->assertSee('hello'));\n");
    }

    #[Test]
    public function a_child_model_a_parent_query_builds_withdraws_the_selection(): void
    {
        $this->garage();
        $this->change(['app/Models/Car.php' => [$this->car('roadworthy'), $this->car('insured')]]);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('app/Models/Car.php', implode("\n", $result['reasons']));
    }

    #[Test]
    public function an_added_hook_on_a_child_model_withdraws_the_selection(): void
    {
        // Car inherited booted() until now, so adding one is a change the framework runs, not an addition.
        $this->garage();
        $car = static fn (string $member): string => "<?php\nnamespace App\\Models;\n\nfinal class Car extends Vehicle\n{\n{$member}\n}\n";
        $this->change(['app/Models/Car.php' => [$car('    // every vehicle'), $car("    protected static function booted(): void { static::addGlobalScope('road', fn (\$query) => \$query->where('roadworthy', true)); }")]]);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('app/Models/Car.php', implode("\n", $result['reasons']));
    }

    #[Test]
    public function an_action_a_provider_registers_by_class_name_withdraws_the_selection(): void
    {
        $this->registeredAction();
        $this->change(['app/Actions/ShowWelcome.php' => [$this->action('hello'), $this->action('hi')]]);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('app/Actions/ShowWelcome.php', implode("\n", $result['reasons']));
    }

    #[Test]
    public function a_reached_file_in_the_same_diff_does_not_lift_the_veto(): void
    {
        $this->garage();
        $this->registeredAction();
        $this->write('app/Models/Car.php', $this->car('roadworthy'));
        $controller = static fn (string $body): string => "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\Garage;\n\nfinal class GarageController\n{\n    public function show(Garage \$garage): string\n    {\n        return {$body};\n    }\n}\n";
        $this->change([
            'app/Http/Controllers/GarageController.php' => [$controller('(string) $garage->vehicles->count()'), $controller("'vehicles: ' . \$garage->vehicles->count()")],
            'app/Actions/ShowWelcome.php' => [$this->action('hello'), $this->action('hi')],
        ]);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertSame(['tests/Feature/GaragePageTest.php'], $result['tests']);
        $this->assertStringContainsString('app/Actions/ShowWelcome.php', implode("\n", $result['reasons']));
        $this->assertStringNotContainsString('GarageController', implode("\n", $result['reasons']));
    }

    #[Test]
    public function a_route_key_name_behind_a_closure_route_withdraws_the_selection(): void
    {
        $this->routes([['/posts/{post}', 'static fn (\\App\\Models\\Post $post): string => (string) $post->getKey()', 'posts.show']]);
        $this->write('tests/Feature/PostPageTest.php', "<?php\nit('shows a post', fn () => \$this->get(route('posts.show', 1))->assertOk());\n");
        $model = static fn (string $key): string => "<?php\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Model;\n\nfinal class Post extends Model\n{\n    public function getRouteKeyName(): string\n    {\n        return '{$key}';\n    }\n}\n";
        $this->change(['app/Models/Post.php' => [$model('id'), $model('slug')]]);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('app/Models/Post.php', implode("\n", $result['reasons']));
    }

    #[Test]
    public function a_model_a_test_imports_stays_determinable(): void
    {
        $this->write('tests/Unit/CarTest.php', "<?php\nuse App\\Models\\Car;\nit('is a car', fn () => expect(new Car())->toBeInstanceOf(Car::class));\n");
        $this->garage();
        $this->change(['app/Models/Car.php' => [$this->car('roadworthy'), $this->car('insured')]]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Unit/CarTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_plain_class_nothing_reaches_stays_determinable(): void
    {
        // Placed through a caller that nothing reaches either: code like this is taken as unused.
        $this->write('app/Services/Helper.php', "<?php\nnamespace App\\Services;\n\nfinal class Helper\n{\n    public function run(): string\n    {\n        return new Unused()->value();\n    }\n}\n");
        $service = static fn (string $value): string => "<?php\nnamespace App\\Services;\n\nfinal class Unused\n{\n    public function value(): string\n    {\n        return '{$value}';\n    }\n}\n";
        $this->change(['app/Services/Unused.php' => [$service('a'), $service('b')]]);

        $this->assertSame(['exit' => 0, 'tests' => [], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_framework_class_behind_an_untested_route_stays_determinable(): void
    {
        // Reached, so richter sees every way in, and no test runs it.
        $this->write('app/Http/Controllers/PostController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Http\\Requests\\StorePostRequest;\n\nfinal class PostController\n{\n    public function store(StorePostRequest \$request): string\n    {\n        return 'ok';\n    }\n}\n");
        $this->routes([['/posts', "[\\App\\Http\\Controllers\\PostController::class, 'store']", 'posts.store']]);
        $request = static fn (string $rule): string => "<?php\nnamespace App\\Http\\Requests;\n\nuse Illuminate\\Foundation\\Http\\FormRequest;\n\nfinal class StorePostRequest extends FormRequest\n{\n    public function rules(): array\n    {\n        return ['title' => '{$rule}'];\n    }\n}\n";
        $this->change(['app/Http/Requests/StorePostRequest.php' => [$request('max:100'), $request('max:50')]]);

        $this->assertSame(['exit' => 0, 'tests' => [], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_class_app_code_builds_with_a_named_constructor_stays_determinable(): void
    {
        // A collection the app builds itself: the framework is not its only builder.
        $this->write('app/Services/Catalog.php', "<?php\nnamespace App\\Services;\n\nuse App\\Collections\\TagCollection;\n\nfinal class Catalog\n{\n    public function tags(): TagCollection\n    {\n        return TagCollection::defaults();\n    }\n}\n");
        $collection = static fn (string $tag): string => "<?php\nnamespace App\\Collections;\n\nuse Illuminate\\Support\\Collection;\n\nfinal class TagCollection extends Collection\n{\n    public static function defaults(): self\n    {\n        return new self(['{$tag}']);\n    }\n}\n";
        $this->change(['app/Collections/TagCollection.php' => [$collection('news'), $collection('sport')]]);
        require_once base_path('app/Collections/TagCollection.php');

        $this->assertSame(['exit' => 0, 'tests' => [], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_class_app_code_builds_with_new_stays_determinable(): void
    {
        $this->write('app/Services/Greeter.php', "<?php\nnamespace App\\Services;\n\nuse App\\Support\\WelcomePage;\n\nfinal class Greeter\n{\n    public function page(): WelcomePage\n    {\n        return new WelcomePage('hello');\n    }\n}\n");
        $page = static fn (string $suffix): string => "<?php\nnamespace App\\Support;\n\nuse Illuminate\\Contracts\\Support\\Responsable;\n\nfinal class WelcomePage implements Responsable\n{\n    public function __construct(private string \$text) {}\n\n    public function toResponse(\$request): string\n    {\n        return \$this->text . '{$suffix}';\n    }\n}\n";
        $this->change(['app/Support/WelcomePage.php' => [$page('!'), $page('?')]]);
        // The tracers draw `new` and static-call edges only to a class they can load, as in a running app.
        require_once base_path('app/Support/WelcomePage.php');

        $this->assertSame(['exit' => 0, 'tests' => [], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_static_call_to_an_inherited_framework_method_does_not_lift_the_veto(): void
    {
        $this->write('app/Services/Catalog.php', "<?php\nnamespace App\\Services;\n\nuse App\\Collections\\TagCollection;\n\nfinal class Catalog\n{\n    public function tags(): TagCollection\n    {\n        return TagCollection::make(['news']);\n    }\n}\n");
        $collection = static fn (string $tag): string => "<?php\nnamespace App\\Collections;\n\nuse Illuminate\\Support\\Collection;\n\nfinal class TagCollection extends Collection\n{\n    public function featured(): self\n    {\n        return self::defaults();\n    }\n\n    public static function defaults(): self\n    {\n        return new self(['{$tag}']);\n    }\n}\n";
        $this->change(['app/Collections/TagCollection.php' => [$collection('news'), $collection('sport')]]);
        // Loaded, so the static call is drawn as it is in a running app.
        require_once base_path('app/Collections/TagCollection.php');

        $this->assertSame(2, $this->select()['exit']);
    }
}
