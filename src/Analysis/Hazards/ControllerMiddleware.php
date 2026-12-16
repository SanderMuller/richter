<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis\Hazards;

use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Attribute;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;
use PhpParser\PrettyPrinter\Standard;
use SanderMuller\Richter\Analysis\Hazard;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\LoadableClass;

/**
 * The guards a controller names for its actions without calling them: the static `middleware()` of a
 * `HasMiddleware` controller, and Laravel 13's `#[Middleware]` and `#[Authorize]` attributes.
 *
 * **Compared per action**, because `only` and `except` decide where a guard runs. A guard that gains
 * `only: ['index']` is still in the list and no longer protects `store`. An action only one side
 * declares is left out: a new one had no guard to lose, and a deleted one can no longer be reached.
 *
 * Both forms are read as one set, so a guard that moves between them is no removal. A controller
 * constructor's `$this->middleware()` is {@see GuardCalls}'s.
 *
 * **What the head gained and this cannot read may be the guard in another form**: a spread, a constant,
 * a helper, a list built in steps. Then nothing is claimed for the class. The same expression on both
 * sides moved nothing, so `...parent::middleware()` does not stop the comparison.
 *
 * Not read: what a parent controller or a trait names, and `#[WithoutMiddleware]`.
 *
 * @internal
 *
 * @phpstan-type Entry array{tokens: list<string>, only: list<string>|null, except: list<string>}
 */
final class ControllerMiddleware
{
    private const string HOOK = 'middleware';

    /** As a controller writes it in its own list, so the two read as the same thing. */
    private const string PARENT_HOOK = 'parent::middleware()';

    /** Named as strings: Laravel 12, which this package supports, does not ship them. */
    private const string MIDDLEWARE_ATTRIBUTE = 'Illuminate\Routing\Attributes\Controllers\Middleware';

    private const string AUTHORIZE_ATTRIBUTE = 'Illuminate\Routing\Attributes\Controllers\Authorize';

    /** Stands for every action of a controller that declares none itself. */
    private const string ANY_ACTION = '*';

    /** @var list<Entry> */
    private array $entries = [];

    /** @var list<string> what could not be read, as source */
    private array $unread = [];

    private function __construct(private readonly ClassLike $class)
    {
        if (self::runsHook($class)) {
            $this->readHook($class->getMethod(self::HOOK));
        } elseif (self::mayRunParentHook($class)) {
            $this->unread[] = self::PARENT_HOOK;
        }

        $this->readAttributes($class, null);

        foreach ($class->getMethods() as $method) {
            $this->readAttributes($method, [$method->name->toString()]);
        }
    }

    /**
     * The guards that no longer run for an action both sides have.
     *
     * @return list<Hazard>
     */
    public static function lost(string $fqcn, ClassLike $headClass, ClassLike $baseClass): array
    {
        $base = new self($baseClass);
        $head = new self($headClass);

        if ($base->tokens() === [] || array_diff($head->unread, $base->unread) !== []) {
            return [];
        }

        $lost = [];
        $rates = [];

        foreach (self::actions($head, $base) as $action) {
            $before = $base->tokensOn($action);
            $after = $head->tokensOn($action);

            foreach (GuardMiddleware::removals(array_values(array_diff($before, $after)), $after) as $token) {
                $lost[$token][] = $action;
            }

            $looser = GuardMiddleware::looserThrottle($before, $after);

            if ($looser !== null) {
                $rates[implode("\0", $looser)] = $looser;
            }
        }

        $hook = $baseClass->getMethod(self::HOOK) instanceof ClassMethod;
        $member = $hook ? "{$fqcn}::" . self::HOOK : $fqcn;
        $hookStays = $headClass->getMethod(self::HOOK) instanceof ClassMethod;
        $whenMoved = $hook && ! $hookStays ? new Hazard('contract', 2, null, $member, 'the public method is gone') : null;
        $hazards = [];

        foreach ($lost as $token => $actions) {
            $evidence = match (true) {
                $hookStays && self::runsHook($baseClass) && ! self::runsHook($headClass) => 'no longer runs, because the controller does not implement `HasMiddleware` any more',
                in_array(self::ANY_ACTION, $actions, strict: true) && in_array($token, $head->tokens(), strict: true) => 'no longer runs for every action',
                in_array($token, $head->tokens(), strict: true) => 'no longer runs for `' . implode('`, `', $actions) . '`',
                default => 'is gone from the controller',
            };
            $hazards[] = new Hazard('auth', 3, GuardMiddleware::cweFor($token), $member, 'the `' . self::written($token) . "` middleware {$evidence}", [$token], whenMoved: $whenMoved);
        }

        foreach ($rates as [$before, $after]) {
            $hazards[] = new Hazard('auth', 2, 'CWE-770', $member, sprintf('the rate limit on the controller rose from `%s` to `%s`', self::written($before), self::written($after)), [$before]);
        }

        return $hazards;
    }

    /** The written form a guard token stands for: `middleware:throttle:60,1` is `throttle:60,1`. */
    private static function written(string $token): string
    {
        return substr($token, strlen('middleware:'));
    }

    /**
     * The guards the head names and the base did not, for a guard that moved here from elsewhere. A base
     * whose own list could not be read may have had them already, so it gains nothing.
     *
     * @return list<string>
     */
    public static function gained(ClassLike $headClass, ?ClassLike $baseClass): array
    {
        $head = new self($headClass);
        $base = $baseClass instanceof ClassLike ? new self($baseClass) : null;

        return array_diff($base->unread ?? [], $head->unread, [self::PARENT_HOOK]) === [] ? array_values(array_diff($head->tokens(), $base?->tokens() ?? [])) : [];
    }

    /**
     * The actions to compare: every public method both sides declare, and every name an `only` or
     * `except` holds that a parent or a trait declares. A name nobody declares is a stale one, and
     * cleaning it up loses nothing.
     *
     * @return list<string>
     */
    private static function actions(self $head, self $base): array
    {
        $inHead = self::declaredActions($head->class);
        $inBase = self::declaredActions($base->class);
        $named = [];

        foreach ([...$base->entries, ...$head->entries] as $entry) {
            $named = [...$named, ...($entry['only'] ?? []), ...$entry['except']];
        }

        $inherited = array_filter(array_diff($named, $inBase, $inHead), static fn (string $action): bool => array_any(
            AppFiles::inheritsFrom($head->class),
            static fn (string $name): bool => (LoadableClass::exists($name) || trait_exists($name, autoload: false)) && method_exists($name, $action),
        ));
        $actions = array_values(array_unique([...array_intersect($inBase, $inHead), ...$inherited]));

        return $inBase === [] && $inHead === [] ? [...$actions, self::ANY_ACTION] : $actions;
    }

    /** @return list<string> */
    private static function declaredActions(ClassLike $class): array
    {
        $names = [];

        foreach ($class->getMethods() as $method) {
            $name = $method->name->toString();

            if ($method->isPublic() && ! $method->isStatic() && ($name === '__invoke' || ! str_starts_with($name, '__'))) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** Whether Laravel reads the static `middleware()` this class declares. */
    private static function runsHook(ClassLike $class): bool
    {
        return $class->getMethod(self::HOOK)?->isStatic() === true && self::isAsked($class);
    }

    /** Whether the guards can come from a parent: the class has no method of its own, or its parent does not load. */
    private static function mayRunParentHook(ClassLike $class): bool
    {
        $parent = HazardSource::parentOf($class);

        return $parent !== null && (! LoadableClass::exists($parent) || (! $class->getMethod(self::HOOK) instanceof ClassMethod && self::isAsked($class)));
    }

    /**
     * Whether Laravel asks this class for its middleware: the class, a parent or an interface of its own
     * is a `HasMiddleware`. Those are loaded, because their files are not part of the comparison.
     */
    private static function isAsked(ClassLike $class): bool
    {
        return $class instanceof Class_ && array_any(
            AppFiles::inheritsFrom($class),
            static fn (string $name): bool => LoadableClass::exists($name) && is_a($name, HasMiddleware::class, allow_string: true),
        );
    }

    /** @return list<string> */
    private function tokens(): array
    {
        return array_values(array_unique(array_merge([], ...array_column($this->entries, 'tokens'))));
    }

    /** @return list<string> */
    private function tokensOn(string $action): array
    {
        $running = array_filter($this->entries, static fn (array $entry): bool => ($entry['only'] === null || in_array($action, $entry['only'], strict: true))
            && ! in_array($action, $entry['except'], strict: true));

        return array_values(array_unique(array_merge([], ...array_column($running, 'tokens'))));
    }

    private function readHook(?ClassMethod $method): void
    {
        $statements = $method->stmts ?? [];
        $only = count($statements) === 1 ? $statements[0] : null;

        if (! $only instanceof Return_ || ! $only->expr instanceof Array_) {
            $this->unread[] = new Standard()->prettyPrint($statements);

            return;
        }

        foreach ($only->expr->items as $item) {
            if ($item->unpack) {
                $this->unread[] = new Standard()->prettyPrintExpr($item->value);
            } else {
                $this->readItem($item->value);
            }
        }
    }

    /** One item of the list: a middleware as written, or a `Middleware` object with its actions. */
    private function readItem(Expr $item): void
    {
        $calls = [];
        $object = $item;

        while ($object instanceof MethodCall && $object->name instanceof Identifier) {
            $calls[$object->name->toString()] ??= $object->args[0] ?? null;
            $object = $object->var;
        }

        if (! $object instanceof New_ || ! $object->class instanceof Name || AppFiles::resolveName($object->class) !== Middleware::class) {
            $this->add($item, $item, null, null);

            return;
        }

        $arguments = [...self::arguments($object->args, [self::HOOK, 'only', 'except']), ...array_map(static fn (mixed $arg): ?Expr => $arg instanceof Arg ? $arg->value : null, $calls)];

        $this->add($item, $arguments[self::HOOK] ?? null, $arguments['only'] ?? null, $arguments['except'] ?? null);
    }

    /** @param  list<string>|null  $actions  the action the attribute is on, or null for the class */
    private function readAttributes(ClassLike|ClassMethod $node, ?array $actions): void
    {
        foreach ($node->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                $this->readAttribute($attribute, $actions);
            }
        }
    }

    /** @param  list<string>|null  $actions */
    private function readAttribute(Attribute $attribute, ?array $actions): void
    {
        $name = AppFiles::resolveName($attribute->name);

        if ($name === self::MIDDLEWARE_ATTRIBUTE) {
            $arguments = self::arguments($attribute->args, [self::HOOK, 'only', 'except']);
            $middleware = $arguments[self::HOOK] ?? null;
        } elseif ($name === self::AUTHORIZE_ATTRIBUTE) {
            $arguments = self::arguments($attribute->args, ['ability', 'models', 'only', 'except']);
            $middleware = self::authorize($arguments['ability'] ?? null, $arguments['models'] ?? null);
        } else {
            return;
        }

        $this->add($middleware, $middleware, $arguments['only'] ?? null, $arguments['except'] ?? null, $actions);
    }

    /** `#[Authorize('update', Post::class)]` as the middleware Laravel builds from it. */
    private static function authorize(?Expr $ability, ?Expr $models): ?Expr
    {
        if (! $ability instanceof Expr) {
            return null;
        }

        $models = $models instanceof Array_ ? array_map(static fn (ArrayItem $item): Expr => $item->value, $models->items) : array_filter([$models]);

        return new StaticCall(new FullyQualified(Authorize::class), 'using', array_map(static fn (Expr $argument): Arg => new Arg($argument), [$ability, ...$models]));
    }

    /** @param  list<string>|null  $actions  where an attribute on a method applies, whatever its `only` says */
    private function add(?Expr $written, ?Expr $middleware, ?Expr $only, ?Expr $except, ?array $actions = null): void
    {
        $onlyActions = self::names($only);
        $exceptActions = self::names($except);

        if (! $middleware instanceof Expr || ! self::isReadable($middleware) || $onlyActions === false || $exceptActions === false) {
            $this->unread[] = $written instanceof Expr ? new Standard()->prettyPrintExpr($written) : '';

            return;
        }

        $this->entries[] = [
            'tokens' => GuardMiddleware::tokensIn($middleware),
            'only' => $actions ?? $onlyActions,
            'except' => $exceptActions ?? [],
        ];
    }

    /**
     * Whether every name in one middleware argument is written out. A call that builds a guard richter
     * knows is; any other can answer with any name.
     */
    private static function isReadable(Expr $middleware): bool
    {
        return match (true) {
            $middleware instanceof Array_ => array_all($middleware->items, static fn (ArrayItem $item): bool => ! $item->unpack && self::isReadable($item->value)),
            $middleware instanceof ClassConstFetch => $middleware->name instanceof Identifier && $middleware->name->toString() === 'class' && $middleware->class instanceof Name,
            $middleware instanceof StaticCall => GuardMiddleware::tokensIn($middleware) !== [],
            default => $middleware instanceof String_ || $middleware instanceof Closure || $middleware instanceof ArrowFunction,
        };
    }

    /**
     * The actions an `only` or `except` names, null where it names none, and false where one of them is
     * not written out.
     *
     * @return list<string>|false|null
     */
    private static function names(?Expr $expr): array|false|null
    {
        if (! $expr instanceof Expr || ($expr instanceof ConstFetch && $expr->name->toLowerString() === 'null')) {
            return null;
        }

        $names = [];

        foreach ($expr instanceof Array_ ? array_map(static fn (ArrayItem $item): Expr => $item->value, $expr->items) : [$expr] as $value) {
            if (! $value instanceof String_) {
                return false;
            }

            $names[] = $value->value;
        }

        return $names;
    }

    /**
     * The arguments of one call by parameter name, whether written by position or by name.
     *
     * @param  array<mixed>  $args
     * @param  list<string>  $parameters
     * @return array<string, Expr>
     */
    private static function arguments(array $args, array $parameters): array
    {
        $values = [];

        foreach (array_values($args) as $position => $arg) {
            $name = $arg instanceof Arg ? ($arg->name?->toString() ?? $parameters[$position] ?? null) : null;

            if ($arg instanceof Arg && $name !== null) {
                $values[$name] = $arg->value;
            }
        }

        return $values;
    }
}
