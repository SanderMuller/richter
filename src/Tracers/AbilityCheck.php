<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Support\AppFiles;

/**
 * One call that asks Laravel for an ability on a model: `$this->authorize('view', $post)`,
 * `$user->can(...)`, `Gate::allows(...)`. A check without a model is skipped: Laravel looks up no policy for it.
 *
 * @internal
 */
final readonly class AbilityCheck
{
    /** Stands for an ability whose name the code does not show. */
    public const string ANY = '*';

    /** The calls whose name says that they check an ability, on any receiver. */
    private const array CHECKS = ['authorize', 'authorizeForUser', 'can', 'cannot', 'cant', 'canAny'];

    /** Calls of the gate. Another object can have a method of that name, so there an unknown ability does not count. */
    private const array GATE_CHECKS = ['allows', 'denies', 'check', 'any', 'none', 'inspect', 'raw'];

    /** What `authorize($post)` and `authorizeResource()` ask for in each action of a resource controller. */
    private const array RESOURCE_ABILITIES = ['index' => 'viewAny', 'show' => 'view', 'create' => 'create', 'store' => 'create', 'edit' => 'update', 'update' => 'update', 'destroy' => 'delete'];

    /** @param  non-empty-list<string>  $abilities  each a policy method, a constant such as `App\Enums\Ability::View`, or {@see ANY} */
    private function __construct(public array $abilities, public Expr $model) {}

    /**
     * @param  string  $inClass  the named class around the call
     * @param  string  $inMethod  its method around the call, which `authorize($post)` takes its ability from
     * @return list<self>
     */
    public static function in(MethodCall|NullsafeMethodCall|StaticCall $call, string $inClass, string $inMethod): array
    {
        $name = $call->name instanceof Identifier ? $call->name->toString() : '';
        $first = ($call->getRawArgs()[0] ?? null) instanceof Arg ? $call->getRawArgs()[0]->value : null;
        $policyOf = self::policyLookup($call);

        $check = match (true) {
            $policyOf instanceof Expr => new self([$name === '' ? self::ANY : $name], $policyOf),
            $name === 'authorizeResource' && $first instanceof Expr => new self(array_values(array_unique(self::RESOURCE_ABILITIES)), self::withoutExtra($first) ?? $first),
            in_array($name, [...self::CHECKS, ...self::GATE_CHECKS], strict: true), $name === 'using' && self::isOn($call, [Authorize::class]) => self::named($call, $name, $inClass, $inMethod),
            default => null,
        };

        return $check instanceof self ? [$check] : ($name === 'middleware' ? self::inMiddleware($call) : []);
    }

    private static function named(MethodCall|NullsafeMethodCall|StaticCall $call, string $name, string $inClass, string $inMethod): ?self
    {
        $isGate = self::isOn($call, [Gate::class, 'Gate']);
        [$ability, $model] = self::arguments($call, $name === 'authorizeForUser' ? 1 : 0);

        // `$this->authorize($post)` names no ability.
        if (! $model instanceof Expr && ! $isGate && ! $ability instanceof String_ && str_starts_with($name, 'authorize')) {
            [$ability, $model] = [new String_(self::RESOURCE_ABILITIES[$inMethod] ?? $inMethod), $ability];
        }

        $model = self::withoutExtra($model);
        $abilities = $ability instanceof Expr ? self::abilitiesIn($ability, $inClass) : [];

        if (! $isGate && in_array($name, self::GATE_CHECKS, strict: true)) {
            $abilities = array_values(array_diff($abilities, [self::ANY]));
        }

        return $model instanceof Expr && $abilities !== [] ? new self($abilities, $model) : null;
    }

    public static function policyMethodFor(string $ability): string
    {
        return str_contains($ability, '-') ? Str::camel($ability) : $ability;
    }

    /** The model in `policy($post)->view()` and `Gate::getPolicyFor($post)->view()`. */
    private static function policyLookup(MethodCall|NullsafeMethodCall|StaticCall $call): ?Expr
    {
        $on = $call instanceof StaticCall ? null : $call->var;

        $isLookup = match (true) {
            $on instanceof FuncCall => $on->name instanceof Name && $on->name->getLast() === 'policy',
            $on instanceof MethodCall, $on instanceof StaticCall => $on->name instanceof Identifier && $on->name->toString() === 'getPolicyFor',
            default => false,
        };

        $argument = $isLookup && ($on instanceof FuncCall || $on instanceof MethodCall || $on instanceof StaticCall) ? ($on->getRawArgs()[0] ?? null) : null;

        return $argument instanceof Arg ? $argument->value : null;
    }

    /**
     * `$this->middleware('can:view,post')` in a controller, and the same with `. Post::class`.
     *
     * @return list<self>
     */
    private static function inMiddleware(MethodCall|NullsafeMethodCall|StaticCall $call): array
    {
        $checks = [];

        foreach (new NodeFinder()->find($call->getRawArgs(), static fn (Node $node): bool => $node instanceof Concat || ($node instanceof String_ && str_starts_with($node->value, 'can:'))) as $node) {
            $text = $node instanceof Concat ? $node->left : $node;
            [$ability, $model] = [...explode(',', $text instanceof String_ && str_starts_with($text->value, 'can:') ? substr($text->value, 4) : ''), '', ''];

            if ($ability !== '' && ($model !== '' || $node instanceof Concat)) {
                $checks[] = new self([self::policyMethodFor($ability)], match (true) {
                    $node instanceof Concat => $node->right,
                    str_contains($model, '\\') => new ClassConstFetch(new FullyQualified(ltrim($model, '\\')), 'class'),
                    default => new String_($model),
                });
            }
        }

        return $checks;
    }

    /** `[$post, $reason]`: the other arguments of the policy method follow the model. */
    private static function withoutExtra(?Expr $model): ?Expr
    {
        return $model instanceof Array_ ? ($model->items[0] ?? null)?->value : $model;
    }

    /** @return array{?Expr, ?Expr} the ability and the model */
    private static function arguments(MethodCall|NullsafeMethodCall|StaticCall $call, int $skip): array
    {
        $ability = null;
        $model = null;

        foreach ($call->getRawArgs() as $position => $argument) {
            if (! $argument instanceof Arg) {
                break;
            }

            // `authorize('view', ...[$post])`
            if ($argument->unpack) {
                $model ??= $ability instanceof Expr ? $argument->value : null;

                break;
            }

            $name = $argument->name?->toString();

            if ($name === null ? $position === $skip : in_array($name, ['ability', 'abilities'], strict: true)) {
                $ability = $argument->value;
            } elseif ($name === null ? $position === $skip + 1 : $name === 'arguments') {
                $model = $argument->value;
            }
        }

        return [$ability, $model];
    }

    /** @return list<string> */
    private static function abilitiesIn(Expr $ability, string $inClass): array
    {
        $values = match (true) {
            $ability instanceof Array_ => array_column($ability->items, 'value'),
            $ability instanceof Ternary => [$ability->if ?? $ability->cond, $ability->else],
            $ability instanceof Coalesce => [$ability->left, $ability->right],
            $ability instanceof Match_ => array_column($ability->arms, 'body'),
            // The `authorize()` of something else, such as a payment.
            $ability instanceof Int_, $ability instanceof Float_ => [],
            default => null,
        };

        if ($values !== null) {
            return array_values(array_unique(array_merge(...array_map(static fn (Expr $value): array => self::abilitiesIn($value, $inClass), $values))));
        }

        // `Ability::View->value`
        if ($ability instanceof PropertyFetch && $ability->name instanceof Identifier && $ability->name->toString() === 'value') {
            $ability = $ability->var;
        }

        if ($ability instanceof ClassConstFetch && $ability->class instanceof Name && $ability->name instanceof Identifier) {
            $constant = ($ability->class->isSpecialClassName() ? $inClass : AppFiles::resolveName($ability->class)) . '::' . $ability->name->toString();

            // A child class can give `static::ABILITY` another value.
            return $ability->class->toLowerString() === 'static' ? [$constant, self::ANY] : [$constant];
        }

        return [$ability instanceof String_ ? self::policyMethodFor($ability->value) : self::ANY];
    }

    /**
     * Whether the call is on one of the classes: `Gate::allows()` and `Gate::forUser($user)->allows()`.
     *
     * @param  list<string>  $classes
     */
    private static function isOn(MethodCall|NullsafeMethodCall|StaticCall $call, array $classes): bool
    {
        $on = $call instanceof MethodCall ? $call->var : $call;

        return $on instanceof StaticCall && $on->class instanceof Name && in_array(AppFiles::resolveName($on->class), $classes, strict: true);
    }
}
