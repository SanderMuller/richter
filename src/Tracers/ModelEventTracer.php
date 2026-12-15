<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use ReflectionMethod;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\DispatchTarget;
use SanderMuller\Richter\Support\HydrationSurface;
use SanderMuller\Richter\Support\LoadableClass;

/**
 * A model event that one class registers on a model, most often in a service provider's `boot()`:
 * `Post::saved(fn (Post $post) => PostCache::forget($post))`. The closure runs each time the model
 * is saved, so a test that saves a post runs `PostCache::forget()`. The call lanes give the closure's
 * calls to the method that registers it, and no test names a provider's `boot()`. A change to
 * `PostCache::forget()` then selected no test that saves a post.
 *
 * Emits a `model-event` edge from the model's class node to each app member the handler calls. The
 * edge leaves the model, as the `model-to-observer` edge does for an observer, so a change the
 * handler calls reaches the model, and the tests that import it. Each handler gets its own edges:
 * an edge to the registering method would link the model to every other handler in that method.
 *
 * A registration is a static call on an app Eloquent model, with a closure, an arrow function or a
 * first-class callable as its first argument. The method is an Eloquent model event (`saved`,
 * `created` and the rest), or a static method that the app declares on the model, such as a helper
 * that registers one handler on two events. That second rule also reads an app static method that
 * takes a callback for another purpose. The error selects more tests, never fewer.
 *
 * The model is the class the call names. For a variable receiver (`$model::saved(...)` in a loop over
 * model classes) it is the type of the closure's first parameter, and each app subclass of that type
 * too, because the loop can register the handler on any of them. When that type names no app model,
 * it is each model the registering class names with `::class`. `self::`, `static::` and `parent::`
 * are skipped: a model registers on itself in a boot hook, which {@see HydrationSurface} reads.
 *
 * The handler's calls are read in four shapes: a static call on an app class, a call on `$this` (the
 * registering class), a call on the model the handler receives, and a call on a new instance, nested
 * closures included. A call on another typed value, such as `$post->author->refreshCount()`, is not
 * linked. Each is named on the app class-like that declares the method, so a framework method draws
 * nothing. A job that the handler builds or dispatches is linked by its `handle()`, and an event that
 * it fires by its class.
 *
 * A test that builds the model through another model's factory imports neither the model nor the
 * registering class. So the model's factory node (`X::factory`) is linked to the handler's calls as
 * well, as {@see HydrationSurface::observerEdges()} links it to an observer's create handlers. The
 * event is not checked there, so a `deleted` handler is linked too. That error selects more tests.
 *
 * Collected per file and emitted once every class is collected, because the subclasses of a
 * parameter type span files.
 *
 * @internal
 */
final class ModelEventTracer
{
    public const string EDGE_TYPE = 'model-event';

    /** The static methods Eloquent registers a handler with (`HasEvents`, `SoftDeletes`). */
    private const array EVENTS = ['retrieved', 'creating', 'created', 'updating', 'updated', 'saving', 'saved', 'deleting', 'deleted', 'softDeleted', 'forceDeleting', 'forceDeleted', 'restoring', 'restored', 'replicating'];

    private const string MODEL = 'Illuminate\\Database\\Eloquent\\Model';

    /** @var list<array{model: string, subclasses: bool, targets: list<string>}> */
    private array $registrations = [];

    /**
     * Whether the source can hold a registration: a static call, and a closure, an arrow function or
     * a first-class callable. A method declaration (`function name(`) does not match the closure
     * pattern, so most files are skipped without a walk.
     */
    public static function mayMatch(string $source): bool
    {
        return str_contains($source, '::')
            && (str_contains($source, '...)') || preg_match('/\b(?:function|fn)\s*&?\s*\(/', $source) === 1);
    }

    /**
     * One file's registrations, through {@see edges()}. For tests and single-file use.
     *
     * @param  array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>, abstract?: array<string, list<string>>}>  $inheritance
     * @return list<array{source: string, target: string, type: string}>
     */
    public function edgesForSource(string $source, array $inheritance = []): array
    {
        $ast = AppFiles::parseResolved($source);

        if ($ast === null) {
            return [];
        }

        $this->collect(array_values(new NodeFinder()->findInstanceOf($ast, ClassLike::class)));

        return $this->edges($inheritance);
    }

    /** @param  list<ClassLike>  $classLikes  every class-like in the file, any depth */
    public function collect(array $classLikes): void
    {
        foreach ($classLikes as $classLike) {
            $fqcn = $classLike->namespacedName?->toString();

            if ($fqcn === null) {
                continue;
            }

            foreach ($classLike->getMethods() as $method) {
                $this->collectMethod($method, $classLike, ltrim($fqcn, '\\'));
            }
        }
    }

    /**
     * An edge from each model to each member its handlers call. A handler registered through a
     * variable receiver is linked from every app subclass of its parameter type as well.
     *
     * @param  array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>, abstract?: array<string, list<string>>}>  $inheritance
     * @return list<array{source: string, target: string, type: string}>
     */
    public function edges(array $inheritance): array
    {
        $edges = [];

        foreach ($this->registrations as $registration) {
            $models = $registration['subclasses'] ? [$registration['model'], ...self::subclassesOf($registration['model'], $inheritance)] : [$registration['model']];

            foreach ($models as $model) {
                foreach ($registration['targets'] as $target) {
                    $edges[] = ['source' => $model, 'target' => $target, 'type' => self::EDGE_TYPE];
                }
            }
        }

        return AppFiles::dedupeEdges($edges, byType: true);
    }

    /**
     * The model's factory node to each member its handlers call, for each model with a factory.
     *
     * @param  list<array{source: string, target: string, type: string}>  $modelEventEdges  {@see edges()}
     * @param  list<array{source: string, target: string, type: string}>  $factoryEdges  {@see ModelFactoryTracer::edges()}
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function factoryEdges(array $modelEventEdges, array $factoryEdges): array
    {
        $factories = ModelFactoryTracer::factoryNodes($factoryEdges);
        $edges = [];

        foreach ($modelEventEdges as $edge) {
            if (isset($factories[$factory = "{$edge['source']}::factory"])) {
                $edges[] = ['source' => $factory, 'target' => $edge['target'], 'type' => ModelFactoryTracer::EDGE_TYPE];
            }
        }

        return $edges;
    }

    /**
     * Every app class below the class, sorted.
     *
     * @param  array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>, abstract?: array<string, list<string>>}>  $inheritance
     * @return list<string>
     */
    public static function subclassesOf(string $model, array $inheritance): array
    {
        $subclasses = [];

        foreach (array_keys($inheritance) as $class) {
            $seen = [$class => true];

            for ($parent = $inheritance[$class]['parent']; $parent !== null && ! isset($seen[$parent]); $parent = $inheritance[$parent]['parent'] ?? null) {
                if ($parent === $model) {
                    $subclasses[] = $class;

                    break;
                }

                $seen[$parent] = true;
            }
        }

        sort($subclasses);

        return $subclasses;
    }

    private function collectMethod(ClassMethod $method, ClassLike $classLike, string $fqcn): void
    {
        foreach (AppFiles::nodesOwnedByWithNesting($method, static fn (Node $node): bool => $node instanceof StaticCall) as [$call, $nested]) {
            /** @var StaticCall $call */
            $handler = $this->handler($call);

            if (! $handler instanceof Expr || ! $call->name instanceof Identifier) {
                continue;
            }

            ['models' => $models, 'subclasses' => $subclasses] = $this->models($call, $handler, $classLike);

            foreach ($models as $model) {
                // Inside an anonymous class `$this` and `self` name that class, so they draw nothing.
                $objects = ['this' => $nested ? null : $fqcn] + $this->received($handler, $model);
                $targets = $this->registers($model, $call->name->toString())
                    ? array_values(array_filter(array_map(static fn (CallLike $handlerCall): ?string => self::target($handlerCall, $objects), $this->calls($handler)), is_string(...)))
                    : [];

                if ($targets !== []) {
                    $this->registrations[] = ['model' => $model, 'subclasses' => $subclasses, 'targets' => $targets];
                }
            }
        }
    }

    /** The closure, arrow function or first-class callable the call passes first, if any. */
    private function handler(StaticCall $call): ?Expr
    {
        $first = $call->isFirstClassCallable() ? null : ($call->args[0] ?? null);
        $value = $first instanceof Arg ? $first->value : null;

        return match (true) {
            $value instanceof Closure, $value instanceof ArrowFunction => $value,
            ($value instanceof StaticCall || $value instanceof MethodCall || $value instanceof NullsafeMethodCall) && $value->isFirstClassCallable() => $value,
            default => null,
        };
    }

    /**
     * The handler's first parameter holds the model the event is about.
     *
     * @return array<string, string> variable name => class
     */
    private function received(Expr $handler, string $model): array
    {
        $first = $handler instanceof Closure || $handler instanceof ArrowFunction ? ($handler->params[0]->var ?? null) : null;

        return $first instanceof Variable && is_string($first->name) ? [$first->name => $model] : [];
    }

    /**
     * The app models the handler is registered on, and whether it counts for their subclasses too.
     *
     * @return array{models: list<string>, subclasses: bool}
     */
    private function models(StaticCall $call, Expr $handler, ClassLike $classLike): array
    {
        if ($call->class instanceof Name) {
            $class = AppFiles::receiverClass($call->class, null);

            return ['models' => $class === null ? [] : $this->appModels([$class]), 'subclasses' => false];
        }

        $type = $handler instanceof Closure || $handler instanceof ArrowFunction ? ($handler->params[0]->type ?? null) : null;
        $typed = $type instanceof Node ? $this->appModels(array_map(AppFiles::resolveName(...), new NodeFinder()->findInstanceOf([$type], Name::class))) : [];

        if ($typed !== []) {
            return ['models' => $typed, 'subclasses' => true];
        }

        $named = array_filter(new NodeFinder()->findInstanceOf($classLike->stmts, ClassConstFetch::class), static fn (ClassConstFetch $fetch): bool => $fetch->class instanceof Name && $fetch->name instanceof Identifier && $fetch->name->toString() === 'class');

        return ['models' => $this->appModels(array_map(static fn (ClassConstFetch $fetch): string => $fetch->class instanceof Name ? AppFiles::resolveName($fetch->class) : '', $named)), 'subclasses' => false];
    }

    /**
     * @param  array<string>  $classes
     * @return list<string>
     */
    private function appModels(array $classes): array
    {
        return array_values(array_unique(array_filter($classes, $this->isModel(...))));
    }

    private function isModel(string $class): bool
    {
        return AppNamespace::isInApp($class) && LoadableClass::exists($class) && is_subclass_of($class, self::MODEL);
    }

    /** Whether calling this static method on the model registers the handler. */
    private function registers(string $model, string $method): bool
    {
        if (in_array($method, self::EVENTS, true)) {
            return true;
        }

        return ModelFactoryTracer::declaringMember($model, $method) !== null && new ReflectionMethod($model, $method)->isStatic();
    }

    /**
     * The calls the handler makes: the callable itself, or every call in the closure body, `new`
     * included. An anonymous class inside the body is skipped, because `$this` there names that class.
     *
     * @return list<CallLike>
     */
    private function calls(Expr $handler): array
    {
        if ($handler instanceof StaticCall || $handler instanceof MethodCall || $handler instanceof NullsafeMethodCall) {
            return [$handler];
        }

        if (! $handler instanceof FunctionLike) {
            return [];
        }

        $calls = [];

        foreach (AppFiles::nodesOwnedByWithNesting($handler, static fn (Node $node): bool => $node instanceof CallLike) as [$call, $nested]) {
            if (! $nested) {
                /** @var CallLike $call */
                $calls[] = $call;
            }
        }

        return $calls;
    }

    /**
     * The app member a call runs, named on the class-like that declares it, or null. A job gives its
     * `handle()`, and an event the class its listeners are linked to.
     *
     * @param  array<string, string|null>  $objects  variable name => its class; `this` is the registering
     *   class, or null where `$this` and `self` name another
     */
    private static function target(CallLike $call, array $objects): ?string
    {
        $dispatched = self::dispatched($call);

        if ($dispatched !== null || ! ($call instanceof StaticCall || $call instanceof MethodCall || $call instanceof NullsafeMethodCall) || ! $call->name instanceof Identifier) {
            return $dispatched;
        }

        $class = match (true) {
            $call instanceof StaticCall => $call->class instanceof Name ? AppFiles::receiverClass($call->class, $objects['this'] ?? null) : null,
            $call->var instanceof Variable && is_string($call->var->name) => $objects[$call->var->name] ?? null,
            $call->var instanceof New_ && $call->var->class instanceof Name => AppFiles::resolveName($call->var->class),
            default => null,
        };

        return $class === null ? null : ModelFactoryTracer::declaringMember($class, $call->name->toString());
    }

    /** What `new SomeJob()`, `SomeJob::dispatch()`, `SomeEvent::dispatch()` or `event(new SomeEvent())` runs, or null. */
    private static function dispatched(CallLike $call): ?string
    {
        $isEvent = $call instanceof FuncCall && $call->name instanceof Name && $call->name->toLowerString() === 'event';
        $argument = $isEvent ? ($call->getRawArgs()[0] ?? null) : null;
        $new = $argument instanceof Arg ? $argument->value : $call;
        $class = match (true) {
            $new instanceof New_ => $new->class,
            $call instanceof StaticCall && $call->name instanceof Identifier && str_starts_with($call->name->toString(), 'dispatch') => $call->class,
            default => null,
        };
        $fqcn = $class instanceof Name ? AppFiles::receiverClass($class, null) : null;

        return match (true) {
            $fqcn === null, ! AppNamespace::isInApp($fqcn) => null,
            DispatchTarget::matches($fqcn) => "{$fqcn}::handle",
            $isEvent, $call instanceof StaticCall => $fqcn,
            default => null,
        };
    }
}
