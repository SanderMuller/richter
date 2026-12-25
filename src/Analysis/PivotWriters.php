<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Illuminate\Database\Eloquent\Relations\Concerns\AsPivot;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Tracers\FactoryModels;
use SanderMuller\Richter\Tracers\ModelWrites;
use Symfony\Component\Finder\Finder;

/**
 * The models through which a test writes a pivot class, and what the test then calls.
 *
 * `$club->members()->attach($member)` saves a `Membership` when the relation has
 * `->using(Membership::class)`. That runs the events of `Membership`, and the test names only `Club`
 * and `Member`. {@see ModelWrites} links such a call in app code. For a test this gives the calls to
 * look for: `->attach` and its kin, a call such as `->members()->create`, and the factory calls that
 * attach.
 *
 * A factory state that attaches counts by its own name, and so does a state that calls such a state.
 *
 * @internal
 */
final class PivotWriters
{
    /** @var list<array{factory: string, method: string, calls: list<string>}>|null each factory method, and the methods its body calls */
    private ?array $factoryMethods = null;

    public function __construct(private readonly CodeGraph $graph, private readonly ?string $factories = null) {}

    /** Laravel's `Pivot`, or a model with its trait. */
    public static function isPivot(string $class): bool
    {
        return class_exists($class) && in_array(AsPivot::class, class_uses_recursive($class), strict: true);
    }

    /**
     * Each model on either side of a relation that holds one of the pivots, with the names a test
     * uses to write it.
     *
     * @param  list<string>  $pivots
     * @return array<string, non-empty-list<string>>
     */
    public function of(array $pivots): array
    {
        $names = [];

        foreach ($pivots as $pivot) {
            foreach ($this->graph->edgesTo($pivot) as ['node' => $relation, 'via' => $via]) {
                if ($via !== 'relation-to-model' || ! str_contains($relation, '::')) {
                    continue;
                }

                [$owner, $method] = explode('::', $relation, 2);
                $models = [$owner, ...array_diff($this->graph->outgoingTargetsOfType([$relation], 'relation-to-model'), [$pivot])];
                $writes = $this->writesThrough($method, $models);

                foreach ($models as $model) {
                    $names[$model] = array_values(array_unique([...$names[$model] ?? [], ...$writes]));
                }
            }
        }

        return $names;
    }

    /**
     * The calls that write the pivot through the relation, each as a test writes it.
     *
     * @param  list<string>  $models
     * @return non-empty-list<string>
     */
    private function writesThrough(string $relation, array $models): array
    {
        $calls = ['->hasAttached', '->has' . ucfirst($relation)];

        foreach (array_keys(ModelWrites::ON_PIVOT) as $method) {
            $calls[] = "->{$method}";
            $calls[] = "->{$method}OrFail";
        }

        foreach (ModelWrites::ATTACHING as $method) {
            $calls[] = "->{$relation}()->{$method}";
        }

        // `->has(Member::factory())` finds the relation by the name of the model.
        foreach ($models as $model) {
            $calls[] = '->has(' . class_basename($model);
            $calls[] = '->has(' . class_basename($model) . 'Factory';
        }

        return [...$calls, ...$this->factoryCalls($calls, $models)];
    }

    /**
     * The factory methods that make one of the calls, themselves or through another factory method.
     * `definition()` and `configure()` run each time the factory builds its model, so there the name is
     * the factory of that model.
     *
     * @param  list<string>  $calls
     * @param  list<string>  $models
     * @return list<string>
     */
    private function factoryCalls(array $calls, array $models): array
    {
        $names = [];

        do {
            $count = count($names);

            foreach ($this->factoryMethods() as ['factory' => $factory, 'method' => $method, 'calls' => $made]) {
                if (array_intersect($made, ['->has', ...$calls, ...$names]) === []) {
                    continue;
                }

                if (! in_array($method, ['definition', 'configure'], strict: true)) {
                    $names[] = "->{$method}";
                } elseif (in_array($model = FactoryModels::modelOf($factory), $models, strict: true)) {
                    $names[] = class_basename($model) . '::factory';
                    $names[] = class_basename($factory);
                }
            }

            $names = array_values(array_unique($names));
        } while (count($names) !== $count);

        return $names;
    }

    /** @return list<array{factory: string, method: string, calls: list<string>}> */
    private function factoryMethods(): array
    {
        if ($this->factoryMethods !== null) {
            return $this->factoryMethods;
        }

        $directory = $this->factories ?? base_path('database/factories');
        $finder = new NodeFinder();
        $methods = [];

        foreach (is_dir($directory) ? Finder::create()->files()->in($directory)->name('*.php') : [] as $file) {
            foreach ($finder->findInstanceOf(AppFiles::parseResolved((string) file_get_contents($file->getPathname())) ?? [], ClassLike::class) as $class) {
                foreach ($class->getMethods() as $method) {
                    $calls = array_merge(...array_map($this->written(...), $finder->findInstanceOf($method, MethodCall::class)));
                    $methods[] = ['factory' => (string) $class->namespacedName?->toString(), 'method' => $method->name->toString(), 'calls' => $calls];
                }
            }
        }

        return $this->factoryMethods = $methods;
    }

    /**
     * The call in the forms of {@see writesThrough()}. `has()` and `hasAttached()` say which model they
     * build when they name its class, and can build any model when they do not.
     *
     * @return list<string>
     */
    private function written(MethodCall $call): array
    {
        if (! $call->name instanceof Identifier) {
            return [];
        }

        $method = $call->name->toString();
        $written = ["->{$method}"];

        if ($call->var instanceof MethodCall && $call->var->name instanceof Identifier) {
            $written[] = "->{$call->var->name->toString()}()->{$method}";
        }

        if ($method !== 'has' && $method !== 'hasAttached') {
            return $written;
        }

        $argument = $call->getRawArgs()[0] ?? null;
        $built = $argument instanceof Arg ? new NodeFinder()->find($argument, static fn (Node $node): bool => ($node instanceof StaticCall || $node instanceof New_) && $node->class instanceof Name) : [];
        $models = array_map(static fn (Node $node): string => ($node instanceof StaticCall || $node instanceof New_) && $node->class instanceof Name ? '->has(' . $node->class->getLast() : '', $built);

        return $models === [] ? $written : array_values($models);
    }
}
