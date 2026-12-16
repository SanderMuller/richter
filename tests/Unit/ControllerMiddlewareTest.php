<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Analysis\Hazard;
use SanderMuller\Richter\Analysis\HazardFindings;
use SanderMuller\Richter\Analysis\Hazards\HazardLanes;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Tests\Support\MiddlewareController;
use SanderMuller\Richter\Tests\TestCase;

/**
 * The guards a controller names in its static `middleware()` method or in an attribute, which Laravel
 * reads without any call in application code.
 */
final class ControllerMiddlewareTest extends TestCase
{
    private const string FILE = 'app/Http/Controllers/PostController.php';

    private const string HOOK = 'App\Http\Controllers\PostController::middleware';

    /** A controller with an `index` and a `store` action, whose `middleware()` returns the given list. */
    private function controller(string $list): string
    {
        return $this->source("    public static function middleware(): array\n    {\n        return [{$list}];\n    }\n");
    }

    private function source(string $members = '', string $implements = ' implements HasMiddleware', string $attribute = '', string $storeAttribute = ''): string
    {
        return <<<PHP
            <?php
            namespace App\\Http\\Controllers;

            use App\\Models\\Post;
            use Illuminate\\Auth\\Middleware\\Authenticate;
            use Illuminate\\Auth\\Middleware\\Authorize;
            use Illuminate\\Routing\\Attributes\\Controllers as Attributes;
            use Illuminate\\Routing\\Controllers\\HasMiddleware;
            use Illuminate\\Routing\\Controllers\\Middleware;

            {$attribute}
            final class PostController{$implements}
            {
            {$members}
                public function index(): void {}

                {$storeAttribute}
                public function store(): void {}
            }
            PHP;
    }

    /** @return list<Hazard> */
    private function hazards(string $head, string $base): array
    {
        return HazardLanes::for(self::FILE, isNew: false, headSrc: $head, baseSrc: $base)[0];
    }

    /**
     * What is left once the whole diff is known, so a guard that moved is settled as a report does it.
     *
     * @return list<string> `lane: evidence`
     */
    private function reported(string $head, string $base): array
    {
        [$hazards, $added] = HazardLanes::for(self::FILE, isNew: false, headSrc: $head, baseSrc: $base);
        $file = new ChangedFileSymbols(self::FILE, 'App\Http\Controllers\PostController', [], cosmeticOnly: false, hazards: $hazards, addedHazardTokens: $added);

        return array_map(static fn (Hazard $hazard): string => "{$hazard->lane}: {$hazard->evidence}", HazardFindings::for([$file], enabledOverride: true));
    }

    #[Test]
    public function a_guard_gone_from_the_static_middleware_method_is_tier_three(): void
    {
        $hazards = $this->hazards($this->controller("'log'"), $this->controller("'auth', 'log'"));

        $this->assertCount(1, $hazards);
        $this->assertSame(['auth', 3, 'CWE-306'], [$hazards[0]->lane, $hazards[0]->tier, $hazards[0]->cwe]);
        $this->assertSame(self::HOOK, $hazards[0]->member);
        $this->assertSame('the `auth` middleware is gone from the controller', $hazards[0]->evidence);
        $this->assertSame(['middleware:auth'], $hazards[0]->removedTokens);
    }

    /** @return Iterator<string, array{string, string, list<string>}> base list, head list, evidence */
    public static function lists(): Iterator
    {
        yield 'in a Middleware object' => ["new Middleware('auth')", '', ['the `auth` middleware is gone from the controller']];
        yield 'as a class name' => ['Authenticate::class', '', ['the `auth` middleware is gone from the controller']];
        yield 'one of several in one object' => ["new Middleware(['auth', 'verified'])", "new Middleware('auth')", ['the `verified` middleware is gone from the controller']];
        yield 'from a builder' => ["Authorize::using('update', Post::class)", '', ['the `can:update,App\Models\Post` middleware is gone from the controller']];
        yield 'another ability' => ["'can:update,post'", "'can:view,post'", ['the `can:update,post` middleware is gone from the controller']];
        yield 'narrowed to one action' => ["'auth'", "new Middleware('auth', only: ['index'])", ['the `auth` middleware no longer runs for `store`']];
        yield 'narrowed with an exception' => ["new Middleware('auth')", "new Middleware('auth', except: ['store'])", ['the `auth` middleware no longer runs for `store`']];
        yield 'narrowed by position' => ["'auth'", "new Middleware('auth', null, ['store'])", ['the `auth` middleware no longer runs for `store`']];
        yield 'narrowed by a call' => ["'auth'", "new Middleware('auth')->only('index')", ['the `auth` middleware no longer runs for `store`']];
        yield 'moved to another action' => ["new Middleware('auth', only: ['store'])", "new Middleware('auth', only: ['index'])", ['the `auth` middleware no longer runs for `store`']];
        yield 'a limit raised' => ["'throttle:60,1'", "'throttle:120,1'", ['the rate limit on the controller rose from `throttle:60,1` to `throttle:120,1`']];
        yield 'a guard beside a spread both sides have' => ["...parent::middleware(), 'auth'", '...parent::middleware()', ['the `auth` middleware is gone from the controller']];

        yield 'another form of the same guard' => ["'auth'", 'new Middleware(Authenticate::class)', []];
        yield 'another driver' => ["'auth'", "'auth:sanctum'", []];
        yield 'widened to every action' => ["new Middleware('auth', only: ['store'])", "'auth'", []];
        yield 'the same actions written another way' => ["'auth'", "new Middleware('auth', only: ['index', 'store'])", []];
        yield 'split over two objects' => ["'auth'", "new Middleware('auth', only: ['index']), new Middleware('auth', only: ['store'])", []];
        yield 'a stale action name cleaned up' => ["new Middleware('auth', only: ['store', 'archive'])", "new Middleware('auth', only: ['store'])", []];
        yield 'an empty exception' => ["new Middleware('auth', only: ['store'])", "new Middleware('auth', only: ['store'], except: [])", []];
        yield 'a limit lowered' => ["'throttle:60,1'", "'throttle:30,1'", []];
        yield 'no guard' => ["'log', fn (\$request, \$next) => \$next(\$request)", '', []];

        // What the head gained and richter cannot read may be the guard in another form.
        yield 'a spread the head gained' => ["'auth'", '...self::guards()', []];
        yield 'a constant the head gained' => ["'auth'", 'self::GUARD', []];
        yield 'a call the head gained' => ["'auth'", 'Guards::forPosts()', []];
        yield 'actions from a constant' => ["'auth'", "new Middleware('auth', only: self::WRITES)", []];
    }

    /** @param  list<string>  $evidence */
    #[Test]
    #[DataProvider('lists')]
    public function the_guards_are_compared_per_action(string $base, string $head, array $evidence): void
    {
        $this->assertSame($evidence, array_column($this->hazards($this->controller($head), $this->controller($base)), 'evidence'));
    }

    #[Test]
    public function a_method_richter_cannot_read_in_full_claims_no_removal(): void
    {
        $head = $this->source("    public static function middleware(): array\n    {\n        \$list = ['auth'];\n        return \$list;\n    }\n");

        $this->assertSame([], $this->hazards($head, $this->controller("'auth'")));
    }

    #[Test]
    public function a_base_richter_cannot_read_in_full_gains_nothing(): void
    {
        $base = $this->source("    public static function middleware(): array\n    {\n        \$list = ['auth'];\n        return \$list;\n    }\n");

        $this->assertSame([], HazardLanes::for(self::FILE, isNew: false, headSrc: $this->controller("'auth'"), baseSrc: $base)[1]);
        $this->assertSame(['middleware:auth'], HazardLanes::for(self::FILE, isNew: false, headSrc: $this->controller("'auth'"), baseSrc: $this->controller(''))[1]);
    }

    #[Test]
    public function a_controller_without_actions_of_its_own_is_compared(): void
    {
        $empty = static fn (string $list): string => "<?php\nnamespace App\\Http\\Controllers;\nuse Illuminate\\Routing\\Controllers\\{HasMiddleware, Middleware};\nclass PostController implements HasMiddleware\n{\n    public static function middleware(): array { return [{$list}]; }\n}\n";

        $this->assertSame(['the `auth` middleware is gone from the controller'], array_column($this->hazards($empty(''), $empty("'auth'")), 'evidence'));
        $this->assertSame(['the `auth` middleware no longer runs for every action'], array_column($this->hazards($empty("new Middleware('auth', only: ['index'])"), $empty("'auth'")), 'evidence'));
    }

    #[Test]
    public function a_parent_that_does_not_load_claims_no_removal(): void
    {
        $base = $this->controller("'auth'");
        $head = str_replace(' implements HasMiddleware', ' extends GuardedController', $base);

        $this->assertSame([], $this->hazards($head, $base));
    }

    #[Test]
    public function an_action_that_the_diff_renames_lost_no_guard(): void
    {
        $base = $this->controller("new Middleware('auth', only: ['store'])");
        $head = str_replace('store', 'save', $base);

        $this->assertSame([], array_filter($this->hazards($head, $base), static fn (Hazard $hazard): bool => $hazard->lane === 'auth'));
    }

    #[Test]
    public function deleting_the_method_reports_the_guard_once(): void
    {
        $this->assertSame(
            ['auth: the `auth` middleware is gone from the controller'],
            $this->reported($this->source(implements: ''), $this->controller("'auth'")),
        );
    }

    #[Test]
    public function deleting_a_method_without_guards_stays_a_contract_break(): void
    {
        $this->assertSame(['contract: the public method is gone'], $this->reported($this->source(implements: ''), $this->controller("'log'")));
    }

    #[Test]
    public function dropping_the_interface_drops_the_guards(): void
    {
        $base = $this->controller("'auth'");

        $this->assertSame(
            ['the `auth` middleware no longer runs, because the controller does not implement `HasMiddleware` any more'],
            array_column($this->hazards(str_replace(' implements HasMiddleware', '', $base), $base), 'evidence'),
        );
    }

    #[Test]
    public function the_interface_can_come_from_the_parent(): void
    {
        $parent = ' extends \\' . MiddlewareController::class;
        $base = str_replace(' implements HasMiddleware', $parent, $this->controller("'auth'"));
        $head = str_replace("'auth'", '', $base);

        $this->assertCount(1, $this->hazards($head, $base));
    }

    #[Test]
    public function an_action_the_parent_declares_is_compared(): void
    {
        $parent = ' extends \\' . MiddlewareController::class;
        $base = str_replace(' implements HasMiddleware', $parent, $this->controller("new Middleware('auth', only: ['restore', 'store'])"));

        $this->assertSame(
            ['the `auth` middleware no longer runs for `restore`'],
            array_column($this->hazards(str_replace("'restore', ", '', $base), $base), 'evidence'),
        );
    }

    #[Test]
    public function a_controller_that_falls_back_to_its_parent_claims_no_removal(): void
    {
        $parent = ' extends \\' . MiddlewareController::class;
        $base = str_replace(' implements HasMiddleware', $parent, $this->controller("'auth'"));

        $this->assertSame(['contract: the public method is gone'], $this->reported($this->source(implements: $parent), $base));
    }

    #[Test]
    public function a_static_middleware_method_that_laravel_does_not_call_is_no_guard(): void
    {
        $base = str_replace(' implements HasMiddleware', '', $this->controller("'auth'"));

        $this->assertSame([], $this->hazards(str_replace("'auth'", '', $base), $base));
    }

    #[Test]
    public function a_guard_that_moves_from_the_constructor_is_no_removal(): void
    {
        $constructor = static fn (string $body): string => "    public function __construct()\n    {\n        {$body}\n    }\n";
        $base = $this->source($constructor("\$this->middleware('auth'); \$this->boot();"), implements: ' extends Controller');
        $head = $this->source($constructor('$this->boot();') . "    public static function middleware(): array\n    {\n        return ['auth'];\n    }\n", implements: ' extends Controller implements HasMiddleware');

        $this->assertSame([], $this->reported($head, $base));
    }

    /** @return Iterator<string, array{string, string}> class attribute, attribute of `store` */
    public static function attributes(): Iterator
    {
        yield 'on the class' => ["#[Attributes\\Middleware('can:update,post')]", ''];
        yield 'on the action' => ['', "#[Attributes\\Middleware('can:update,post')]"];
        yield 'as an ability' => ['', "#[Attributes\\Authorize('update', 'post')]"];
        yield 'as an ability with a list' => ["#[Attributes\\Authorize('update', ['post'], only: ['store'])]", ''];
    }

    #[Test]
    #[DataProvider('attributes')]
    public function a_guard_that_moves_to_an_attribute_is_no_removal(string $onClass, string $onStore): void
    {
        $base = $this->controller("new Middleware('can:update,post', only: ['store'])");
        $head = $this->source(implements: '', attribute: $onClass, storeAttribute: $onStore);

        $this->assertSame([], array_filter($this->reported($head, $base), static fn (string $row): bool => str_starts_with($row, 'auth')));
    }

    #[Test]
    #[DataProvider('attributes')]
    public function a_guard_gone_from_an_attribute_is_tier_three(string $onClass, string $onStore): void
    {
        $hazards = $this->hazards($this->source(implements: ''), $this->source(implements: '', attribute: $onClass, storeAttribute: $onStore));

        $this->assertSame(['the `can:update,post` middleware is gone from the controller'], array_column($hazards, 'evidence'));
        $this->assertSame('App\Http\Controllers\PostController', $hazards[0]->member);
    }

    #[Test]
    public function an_attribute_on_one_action_does_not_cover_the_others(): void
    {
        $head = $this->source(implements: '', storeAttribute: "#[Attributes\\Middleware('auth')]");

        $this->assertSame(
            ['auth: the `auth` middleware no longer runs for `index`'],
            $this->reported($head, $this->controller("'auth'")),
        );
    }
}
