<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\FakesGit;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A route whose action takes a model binds that model through methods the router calls, such as
 * `resolveRouteBinding()` and `getRouteKeyName()`. No app code calls them, so a change to one must
 * still select the tests that request the route.
 */
final class RouteModelBindingSelectionTest extends TestCase
{
    use FakesGit;

    private const string CONTROLLER = 'app/Http/Controllers/PostController.php';

    private const string MODEL = 'app/Models/Post.php';

    /** @var list<string> */
    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Brain reads the route from the file; the test index maps `route('posts.show')` through the router.
        Route::get('/posts/{post}', ['App\\Http\\Controllers\\PostController', 'show'])->name('posts.show');
        $this->write('routes/web.php', "<?php\n\nuse App\\Http\\Controllers\\PostController;\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/posts/{post}', [PostController::class, 'show'])->name('posts.show');\n");
        $this->write(self::CONTROLLER, $this->controller('(string) $post->getKey()'));
        $this->write('tests/Feature/PostPageTest.php', "<?php\nit('shows a post', fn () => \$this->get(route('posts.show', 1))->assertOk());\n");
    }

    protected function tearDown(): void
    {
        foreach ($this->written as $file) {
            File::delete(base_path($file));
        }

        File::deleteDirectory(base_path('app/Models/Concerns'));

        parent::tearDown();
    }

    private function write(string $file, string $source): void
    {
        File::ensureDirectoryExists(dirname(base_path($file)));
        File::put(base_path($file), $source);
        $this->written[] = $file;
    }

    private function controller(string $body): string
    {
        return "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\Post;\n\nfinal class PostController\n{\n    public function show(Post \$post): string\n    {\n        return {$body};\n    }\n}\n";
    }

    private function model(string $member, string $uses = ''): string
    {
        return "<?php\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Model;\n\nfinal class Post extends Model\n{\n{$uses}{$member}}\n";
    }

    /** Line 10 of the file changes from `$base` to `$head`, which differ only there. */
    private function change(string $file, string $base, string $head): void
    {
        $this->write($file, $head);
        $baseLines = explode("\n", $base);
        $headLines = explode("\n", $head);
        $line = 0;

        while ($baseLines[$line] === $headLines[$line]) {
            ++$line;
        }

        $number = $line + 1;
        $diff = "diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n@@ -{$number},1 +{$number},1 @@\n-{$baseLines[$line]}\n+{$headLines[$line]}\n";

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*show*' => Process::result($base),
            '*status*' => Process::result(''),
            '*diff*' => Process::result($diff),
        ]);
    }

    /** @return array{exit: int, tests: list<string>} */
    private function select(): array
    {
        $this->withoutMockingConsoleOutput();
        $exit = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--json' => true, '--no-cache' => true]);
        $output = Artisan::output();
        $document = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($document);
        $this->assertIsArray($document['tests'] ?? null);

        return ['exit' => $exit, 'tests' => array_values(array_filter($document['tests'], is_string(...)))];
    }

    #[Test]
    public function a_change_to_the_action_selects_the_test_that_requests_the_route(): void
    {
        $this->write(self::MODEL, $this->model(''));
        $this->change(self::CONTROLLER, $this->controller('(string) $post->getKey()'), $this->controller("'post ' . \$post->getKey()"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/PostPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_route_binding_query_selects_the_test_that_requests_the_route(): void
    {
        $method = static fn (string $column): string => "    public function resolveRouteBinding(\$value, \$field = null): ?self\n    {\n        return self::query()->where('{$column}', \$value)->first();\n    }\n";
        $this->change(self::MODEL, $this->model($method('id')), $this->model($method('slug')));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/PostPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_route_key_name_selects_the_test_that_requests_the_route(): void
    {
        $method = static fn (string $key): string => "    public function getRouteKeyName(): string\n    {\n        return '{$key}';\n    }\n";
        $this->change(self::MODEL, $this->model($method('id')), $this->model($method('slug')));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/PostPageTest.php']], $this->select());
    }

    #[Test]
    public function an_added_route_key_name_selects_the_test_that_requests_the_route(): void
    {
        // The model inherited getRouteKeyName() until now, so the new one changes every binding of it.
        $this->change(self::MODEL, $this->model("    // keyed by id\n"), $this->model("    public function getRouteKeyName(): string { return 'slug'; }\n"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/PostPageTest.php']], $this->select());
    }

    #[Test]
    public function a_route_key_name_added_to_a_trait_selects_the_test_that_requests_the_route(): void
    {
        $this->write(self::MODEL, $this->model('', "    use Concerns\\HasSlug;\n"));
        $trait = static fn (string $member): string => "<?php\nnamespace App\\Models\\Concerns;\n\ntrait HasSlug\n{\n{$member}\n}\n";
        $this->change('app/Models/Concerns/HasSlug.php', $trait('    // keyed by id'), $trait("    public function getRouteKeyName(): string { return 'slug'; }"));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/PostPageTest.php']], $this->select());
    }

    #[Test]
    public function a_route_key_name_a_trait_declares_selects_the_test_that_requests_the_route(): void
    {
        $this->write(self::MODEL, $this->model('', "    use Concerns\\HasSlug;\n"));
        $trait = static fn (string $key): string => "<?php\nnamespace App\\Models\\Concerns;\n\ntrait HasSlug\n{\n    public function getRouteKeyName(): string\n    {\n        return '{$key}';\n    }\n}\n";
        $this->change('app/Models/Concerns/HasSlug.php', $trait('id'), $trait('slug'));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/PostPageTest.php']], $this->select());
    }

    #[Test]
    public function a_changed_child_route_binding_query_selects_the_test_that_requests_the_route(): void
    {
        $method = static fn (string $column): string => "    protected function resolveChildRouteBindingQuery(\$childType, \$value, \$field)\n    {\n        return parent::resolveChildRouteBindingQuery(\$childType, \$value, '{$column}');\n    }\n";
        $this->change(self::MODEL, $this->model($method('id')), $this->model($method('slug')));

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/PostPageTest.php']], $this->select());
    }
}
