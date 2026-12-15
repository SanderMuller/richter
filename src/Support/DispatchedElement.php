<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use SanderMuller\Richter\Tracers\DispatchEdgeTracer;
use SanderMuller\Richter\Tracers\ModelFactoryTracer;

/**
 * What one element of a dispatched array provably holds, plus the one guess {@see namedConstructorTarget()}.
 *
 * Three readers ask this. {@see DispatchEdgeTracer} reads a literal written in the dispatch call,
 * {@see AccumulatedArrayJobs} reads the literal that starts a local and every append to it, and
 * {@see ParameterDispatches} reads what a caller passes or a helper returns. Each claims what the
 * array holds, so they ask here and cannot read one element two ways.
 *
 * @internal
 */
final class DispatchedElement
{
    /** The framework job that wraps a queued closure. `dispatch(fn () => …)` builds one itself. */
    private const string QUEUED_CLOSURE = 'Illuminate\\Queue\\CallQueuedClosure';

    /**
     * The fluent calls a wrapped closure may carry and stay the same queued work: each returns
     * `$this` and adds no job. `chain()`, `prependToChain()` and `appendToChain()` add jobs, and
     * `through()` and `onFailure()` take values this reading does not look into, so each is left out.
     */
    private const array QUEUED_CLOSURE_FLUENT = ['name', 'onQueue', 'onConnection', 'onGroup', 'delay', 'withoutDelay', 'afterCommit', 'beforeCommit'];

    /**
     * The calls that set how a job is queued and return the job itself, so `$job->delay(5)`
     * dispatches `$job`. `chain()` and its siblings are left out because they add jobs, and `through()`
     * because it takes middleware.
     */
    private const array JOB_FLUENT = ['onQueue', 'onConnection', 'onGroup', 'allOnQueue', 'allOnConnection', 'delay', 'withoutDelay', 'afterCommit', 'beforeCommit'];

    /**
     * The jobs one array element provably is, or null when this test cannot tell.
     *
     * A SPREAD is never provable. `[...$others]` brings contents in from elsewhere, and
     * `[...new SomeJob()]` is legal but inserts what a Traversable job YIELDS, not the job. The value is
     * a `new` of a dispatch target in the second case, so a test of the value alone accepts it.
     *
     * A null is not a verdict on the whole dispatch. A caller with another reading of the element (a
     * local bound above the dispatch, for example) can still try it.
     *
     * @return list<string>|null
     */
    public static function jobsIn(ArrayItem $item): ?array
    {
        return $item->unpack ? null : self::jobsOf($item->value);
    }

    /**
     * The jobs one value provably is: none for a closure, which IS the queued work and whose body is
     * already traced, and the class a `new` names. Null for anything else, a `new` of a dynamic class
     * included.
     *
     * A `new` of a class that is NO dispatch target is provably no job: `[]`, not null. Laravel calls
     * `chain()`, `onConnection()` or `withBatchId()` on every chain and batch item, so such an object
     * fails at runtime and runs no application code. The one gap is the `Bus::map` handler that
     * {@see DispatchTarget} documents for `dispatch(new SomeCommand())`.
     *
     * A {@see self::JOB_FLUENT} call on the `new` is read through, so `(new SomeJob)->delay(5)` is the
     * job too. The answer is null when the class declares that method itself.
     *
     * @return list<string>|null
     */
    public static function jobsOf(Expr $value): ?array
    {
        if (self::isQueuedClosure($value)) {
            return [];
        }

        $job = self::constructedTarget($value);

        if ($job !== null) {
            return [$job];
        }

        // A call on the `new` that the class declares itself can return anything, a job included.
        return $value instanceof New_ && $value->class instanceof Name ? [] : null;
    }

    /**
     * Whether the value is a closure written at the dispatch: bare, or wrapped by hand the way the
     * framework wraps it, `CallQueuedClosure::create(function () { … })`, with any number of
     * {@see self::QUEUED_CLOSURE_FLUENT} calls on the result.
     *
     * The wrapper is read only around an INLINE closure. `create($callback)` queues whatever the
     * variable holds, and nothing here says what that is.
     */
    public static function isQueuedClosure(Expr $value): bool
    {
        if ($value instanceof Closure || $value instanceof ArrowFunction) {
            return true;
        }

        while ($value instanceof MethodCall
            && $value->name instanceof Identifier
            && in_array($value->name->toString(), self::QUEUED_CLOSURE_FLUENT, strict: true)
        ) {
            $value = $value->var;
        }

        if (! $value instanceof StaticCall
            || ! $value->class instanceof Name
            || ! $value->name instanceof Identifier
            || $value->name->toString() !== 'create'
            || $value->isFirstClassCallable()
            || AppFiles::resolveName($value->class) !== self::QUEUED_CLOSURE
        ) {
            return false;
        }

        $args = $value->getArgs();

        return count($args) === 1
            && ! $args[0]->unpack
            && ($args[0]->value instanceof Closure || $args[0]->value instanceof ArrowFunction);
    }

    /** The dispatch target a `new` builds, with any {@see self::JOB_FLUENT} calls on it read through. */
    public static function constructedTarget(Expr $expr): ?string
    {
        ['root' => $root, 'calls' => $calls] = self::fluentRoot($expr);

        if (! $root instanceof New_ || ! $root->class instanceof Name) {
            return null;
        }

        $job = AppFiles::resolveName($root->class);

        return DispatchTarget::matches($job) && self::keepsJob($job, $calls) ? $job : null;
    }

    /**
     * The expression a chain of {@see self::JOB_FLUENT} calls starts from, and the names of those
     * calls: `$job` and `['delay']` for `$job->delay(5)`. Any other expression is its own root.
     *
     * @return array{root: Expr, calls: list<string>}
     */
    public static function fluentRoot(Expr $value): array
    {
        $calls = [];

        while ($value instanceof MethodCall
            && ! $value->isFirstClassCallable()
            && $value->name instanceof Identifier
            && self::isJobFluent($value->name->toString())
        ) {
            $calls[] = $value->name->toString();
            $value = $value->var;
        }

        return ['root' => $value, 'calls' => $calls];
    }

    /** {@see keepsJob()} says whether a job class keeps the meaning of the call. */
    public static function isJobFluent(string $call): bool
    {
        return in_array($call, self::JOB_FLUENT, strict: true);
    }

    /**
     * Whether each call runs the method the job gets from outside the app, which is the framework's
     * `Queueable` and returns the job. A method the app declares can return anything, and a class that
     * does not load proves nothing.
     *
     * @param  list<string>  $calls
     */
    public static function keepsJob(string $job, array $calls): bool
    {
        return $calls === [] || (LoadableClass::exists($job) && array_all(
            $calls,
            static fn (string $call): bool => method_exists($job, $call) && ModelFactoryTracer::declaringMember($job, $call) === null,
        ));
    }

    /**
     * The dispatch target a `SomeJob::for($x)` argument names, if its receiver is one.
     *
     * A guess, not a proof: nothing here shows the method returns its own class. The caller draws the
     * edge and keeps the site.
     *
     * @return list<string>
     */
    public static function namedConstructorTarget(?Expr $value): array
    {
        if (! $value instanceof StaticCall || ! $value->class instanceof Name) {
            return [];
        }

        $job = AppFiles::resolveName($value->class);

        return DispatchTarget::matches($job) ? [$job] : [];
    }
}
