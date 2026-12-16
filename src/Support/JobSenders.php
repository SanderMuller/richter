<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Queue\Queue as BaseQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\ComplexType;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp\Coalesce as AssignCoalesce;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\PropertyItem;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\UnionType;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Support\Types\ContainerRequest;
use SanderMuller\Richter\Tracers\DispatchEdgeTracer;

/**
 * The calls in one method that hand a job to Laravel's bus or queue as an object or a facade:
 * `$bus->dispatch($job)`, `$this->queue->later(60, $job)`, `Queue::push($job)`.
 *
 * Any class can have a `dispatch()` or a `push()`. An event dispatcher, a Livewire component and a
 * collection all do, and none of them runs a job. So {@see DispatchEdgeTracer} asks here, and the call
 * counts only when the code states that its receiver is the bus or the queue: a parameter or a property
 * of the same class with that type, a class asked from the container, or a variable that holds one of
 * those. A receiver whose type is stated elsewhere, such as a property of a parent class, is not seen.
 *
 * @internal
 */
final class JobSenders
{
    private const string BUS = 'bus';

    private const string QUEUE = 'queue';

    /** The facades, and the root aliases that Laravel registers for them. */
    private const array FACADES = [Bus::class => self::BUS, 'Bus' => self::BUS, Queue::class => self::QUEUE, 'Queue' => self::QUEUE];

    private const array TYPES = [Dispatcher::class => self::BUS, QueueContract::class => self::QUEUE, BaseQueue::class => self::QUEUE, Factory::class => self::QUEUE];

    /** Each method that takes a job or a list of jobs, with the position of that argument. */
    private const array METHODS = [
        self::BUS => [
            'dispatch' => ['single', 0], 'dispatchSync' => ['single', 0], 'dispatchNow' => ['single', 0],
            'dispatchToQueue' => ['single', 0], 'dispatchAfterResponse' => ['single', 0],
            'chain' => ['array', 0], 'batch' => ['array', 0], 'bulk' => ['array', 0], 'dispatchChain' => ['array', 0],
        ],
        self::QUEUE => [
            'push' => ['single', 0], 'pushOn' => ['single', 1], 'later' => ['single', 1], 'laterOn' => ['single', 2],
            'bulk' => ['array', 0],
        ],
    ];

    /** What Laravel calls that argument, for a call that names it. */
    private const array ARGUMENT_NAMES = ['job', 'jobs', 'command'];

    /** @var array<string, list<Identifier|Name|ComplexType|Expr>>|null variable => the types and values it is given */
    private ?array $variables = null;

    /** @param  ClassLike|null  $classLike  the class-like that declares the method, for its property types */
    public function __construct(private readonly ClassMethod $method, private readonly ?ClassLike $classLike) {}

    /** Whether a source can hold such a call, as a cheap check before the walk. The name alone: a comment can stand before it. */
    public static function mayMatch(string $source): bool
    {
        return preg_match('/\b(?:dispatch\w*|chain|batch|bulk|push|pushOn|later|laterOn)\b/', $source) === 1;
    }

    /** Whether the class has its own method of that name, so that a call on `$this` runs that one. */
    public function isOwnMethod(string $name): bool
    {
        return $this->classLike?->getMethod($name) instanceof ClassMethod;
    }

    /** @return array{mode: 'single'|'array', arg: Arg|null}|null */
    public function siteOf(MethodCall|NullsafeMethodCall|StaticCall $call): ?array
    {
        if (! $call->name instanceof Identifier) {
            return null;
        }

        foreach (self::METHODS as $kind => $methods) {
            $takes = $methods[$call->name->toString()] ?? null;

            if ($takes !== null && $this->isSentBy($call, $kind)) {
                $argument = $this->argument($call, $takes[1]);

                return $this->isForwarded($argument, $kind) ? null : ['mode' => $takes[0], 'arg' => $argument];
            }
        }

        return null;
    }

    /**
     * Whether a bus or a queue of the app hands on what its caller gave it. Laravel's contract makes the
     * method public, so its callers cannot be listed. Each of them calls a bus or a queue, and is read
     * where it does.
     */
    private function isForwarded(?Arg $argument, string $kind): bool
    {
        $name = $argument?->value instanceof Variable ? $argument->value->name : null;
        $types = $this->classLike instanceof Class_ ? array_filter([$this->classLike->extends, ...$this->classLike->implements]) : [];

        return is_string($name) && isset(self::METHODS[$kind][$this->method->name->toString()])
            && array_any($this->method->params, static fn (Param $param): bool => $param->var instanceof Variable && $param->var->name === $name)
            && ! array_any($this->variables()[$name] ?? [], static fn (Node $given): bool => $given instanceof Expr)
            && array_any($types, static fn (Name $type): bool => self::names($type, $kind));
    }

    private function isSentBy(MethodCall|NullsafeMethodCall|StaticCall $call, string $kind): bool
    {
        return $call instanceof StaticCall
            ? $call->class instanceof Name && (self::FACADES[AppFiles::resolveName($call->class)] ?? null) === $kind
            : $this->is($call->var, $kind);
    }

    /** @param  array<string, true>  $read  the variables read on the way, for one that is bound to itself */
    private function is(Expr $value, string $kind, array $read = []): bool
    {
        if ($value instanceof Variable && is_string($value->name)) {
            return ! isset($read[$value->name]) && array_any(
                $this->variables()[$value->name] ?? [],
                fn (Node $given): bool => $given instanceof Expr ? $this->is($given, $kind, [...$read, $value->name => true]) : self::names($given, $kind),
            );
        }

        // One of the values is enough: the call can then send a job.
        $either = match (true) {
            $value instanceof Assign => [$value->expr],
            $value instanceof Coalesce => [$value->left, $value->right],
            $value instanceof AssignCoalesce => [$value->var, $value->expr],
            $value instanceof Ternary => [$value->if ?? $value->cond, $value->else],
            default => [],
        };

        if ($either !== []) {
            return array_any($either, fn (Expr $one): bool => $this->is($one, $kind, $read));
        }

        $own = $this->ownMember($value);

        if ($own !== null) {
            return self::names($own instanceof ClassMethod ? $own->returnType : $this->propertyType($own), $kind);
        }

        if (! $value instanceof CallLike || $value->isFirstClassCallable()) {
            return false;
        }

        $requested = ContainerRequest::classOf($value);

        if ($requested instanceof Name) {
            return self::names($requested, $kind);
        }

        // `Queue::connection('redis')` and `$manager->connection()` give a queue.
        return ($value instanceof MethodCall || $value instanceof NullsafeMethodCall || $value instanceof StaticCall)
            && $value->name instanceof Identifier && $value->name->toString() === 'connection'
            && $kind === self::QUEUE && ($value instanceof StaticCall ? $this->isSentBy($value, $kind) : $this->is($value->var, $kind, $read));
    }

    /** The own method that the expression calls, or the name of the own property that it reads. */
    private function ownMember(Expr $value): ClassMethod|string|null
    {
        $isOwn = match (true) {
            $value instanceof PropertyFetch, $value instanceof NullsafePropertyFetch, $value instanceof MethodCall => $value->var instanceof Variable && $value->var->name === 'this',
            $value instanceof StaticPropertyFetch, $value instanceof StaticCall => $value->class instanceof Name && in_array($value->class->toLowerString(), ['self', 'static'], strict: true),
            default => false,
        };

        if (! $isOwn || ! $value->name instanceof Identifier) {
            return null;
        }

        return $value instanceof MethodCall || $value instanceof StaticCall
            ? $this->classLike?->getMethod($value->name->toString())
            : $value->name->toString();
    }

    private static function names(?Node $type, string $kind): bool
    {
        return match (true) {
            $type instanceof NullableType => self::names($type->type, $kind),
            $type instanceof UnionType, $type instanceof IntersectionType => array_any($type->types, static fn (Node $part): bool => self::names($part, $kind)),
            $type instanceof Name => self::kindOf(AppFiles::resolveName($type)) === $kind,
            default => false,
        };
    }

    private static function kindOf(string $class): ?string
    {
        return LoadableClass::exists($class)
            ? array_find(self::TYPES, static fn (string $kind, string $type): bool => is_a($class, $type, allow_string: true))
            : null;
    }

    private function propertyType(string $name): Identifier|Name|ComplexType|null
    {
        foreach ($this->classLike?->getProperties() ?? [] as $property) {
            if (array_any($property->props, static fn (PropertyItem $item): bool => $item->name->toString() === $name)) {
                return $property->type;
            }
        }

        return array_find(
            $this->classLike?->getMethod('__construct')->params ?? [],
            static fn (Param $param): bool => $param->isPromoted() && $param->var instanceof Variable && $param->var->name === $name,
        )?->type;
    }

    /**
     * What each variable of the method is given. One name in two scopes counts as one variable, and so
     * does a name that is bound again. That can list a call that sends no job, and never hides one.
     *
     * @return array<string, list<Identifier|Name|ComplexType|Expr>>
     */
    private function variables(): array
    {
        if ($this->variables !== null) {
            return $this->variables;
        }

        $variables = [];

        foreach (new NodeFinder()->find([$this->method], static fn (Node $node): bool => $node instanceof Param || $node instanceof Assign || $node instanceof AssignCoalesce) as $node) {
            if (! $node instanceof Param && ! $node instanceof Assign && ! $node instanceof AssignCoalesce) {
                continue;
            }

            $given = $node instanceof Param ? $node->type : $node->expr;

            if ($given !== null && $node->var instanceof Variable && is_string($node->var->name)) {
                $variables[$node->var->name][] = $given;
            }
        }

        return $this->variables = $variables;
    }

    private function argument(MethodCall|NullsafeMethodCall|StaticCall $call, int $position): ?Arg
    {
        $arguments = $call->getArgs();

        // `Bus::dispatchChain($first, $second)` takes the jobs one by one, or as one list.
        if ($call->name instanceof Identifier && $call->name->toString() === 'dispatchChain' && (count($arguments) > 1 || ($arguments[0] ?? null)?->value instanceof New_)) {
            return new Arg(new Array_(array_map(static fn (Arg $argument): ArrayItem => new ArrayItem($argument->value, unpack: $argument->unpack), $arguments)));
        }

        return array_find($arguments, static fn (Arg $argument): bool => in_array($argument->name?->toString(), self::ARGUMENT_NAMES, strict: true))
            ?? $arguments[$position] ?? null;
    }
}
