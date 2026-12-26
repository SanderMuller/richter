<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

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
use SanderMuller\Richter\Support\ParentClasses;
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
 * @internal
 */
final class PivotWriters
{
    /** @var list<array{factory: string, model: string, method: string, calls: list<string>}>|null each factory method, and the methods its body calls */
    private ?array $factoryMethods = null;

    public function __construct(private readonly CodeGraph $graph) {}

    /**
     * Each model on either side of a relation that holds one of the pivots, and each model whose factory
     * writes one, with the names a test uses to write it.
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
                $writes = [...$writes, ...array_merge(...array_values($this->factoryCalls($writes, $models, ofOthers: false)))];
                $others = $this->factoryCalls($this->writesOnlyThrough($method, $writes), $models, ofOthers: true);

                // A test that builds an `Event` can attach a member to the club of the event.
                foreach ([...array_diff_key($others, ['' => true]), ...array_fill_keys($models, $writes)] as $model => $calls) {
                    $names[$model] = array_values(array_unique([...$names[$model] ?? [], ...$calls]));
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
        $calls = ['->hasAttached', '->has' . ucfirst($relation), '->pivot->save', '->pivot->update', '->pivot->delete'];

        foreach (array_keys(ModelWrites::ON_PIVOT) as $method) {
            $calls[] = "->{$method}";
            $calls[] = "->{$method}OrFail";
        }

        foreach (ModelWrites::ATTACHING as $method) {
            $calls[] = "->{$relation}()->{$method}";
        }

        // `->has(Member::factory())` finds the relation by the name of the model. A child counts, and so
        // does a factory in a variable.
        $calls[] = '->has($';

        foreach ([...$models, ...ParentClasses::descendantsOf($models, $this->graph->parentClasses())] as $model) {
            $calls[] = '->has(' . class_basename($model);
            $calls[] = '->has(' . class_basename($model) . 'Factory';
        }

        return $calls;
    }

    /**
     * The calls that name this relation or a model of it. A call such as `->attach` can stand for any
     * relation, which would make a writer of each factory that attaches something.
     *
     * @param  list<string>  $calls
     * @return list<string>
     */
    private function writesOnlyThrough(string $relation, array $calls): array
    {
        $only = array_filter($calls, static fn (string $call): bool => $call === '->has' . ucfirst($relation) || preg_match('/^->has\(\w/', $call) === 1);

        foreach ([...array_keys(ModelWrites::ON_PIVOT), ...ModelWrites::ATTACHING] as $method) {
            $only[] = "->{$relation}()->{$method}";
        }

        return array_values($only);
    }

    /**
     * The factory methods that make one of the calls, themselves or through another factory method, for
     * each model whose factory has one. `definition()` and `configure()` run each time the factory builds
     * its model, so there the name is the factory of that model.
     *
     * @param  list<string>  $calls
     * @param  list<string>  $models  the models of the relation
     * @param  bool  $ofOthers  whether to look for the factories of other models: their `definition()` and
     *   `configure()` then count, and a `has()` that names no model counts only for a model of the relation
     * @return array<string, non-empty-list<string>> model => the names, with an empty key for the factories of no known model
     */
    private function factoryCalls(array $calls, array $models, bool $ofOthers): array
    {
        $names = [];
        $built = [];

        do {
            $count = count($names);

            foreach ($this->factoryMethods() as ['factory' => $factory, 'model' => $model, 'method' => $method, 'calls' => $made]) {
                $isOfRelation = in_array($model, $models, strict: true);
                $isRunByEachBuild = in_array($method, ['definition', 'configure'], strict: true);
                // `has($members)` names no model, which is too loose in the factory of another model.
                $unnamed = $isOfRelation || ! $ofOthers ? ['->has', '->hasAttached'] : [];

                if (array_intersect($made, [...$unnamed, ...$calls, ...$names]) === [] || ($isRunByEachBuild && ! $isOfRelation && ($model === '' || ! $ofOthers))) {
                    continue;
                }

                $built[$model] = array_values(array_unique([
                    ...$built[$model] ?? [],
                    ...$isRunByEachBuild ? [class_basename($model) . '::factory', class_basename($factory)] : ["->{$method}"],
                ]));
            }

            $names = array_merge(...array_values($built));
        } while (count($names) !== $count);

        return $built;
    }

    /** @return list<array{factory: string, model: string, method: string, calls: list<string>}> */
    private function factoryMethods(): array
    {
        if ($this->factoryMethods !== null) {
            return $this->factoryMethods;
        }

        $directory = base_path('database/factories');
        $finder = new NodeFinder();
        $methods = [];

        foreach (is_dir($directory) ? Finder::create()->files()->in($directory)->name('*.php') : [] as $file) {
            foreach ($finder->findInstanceOf(AppFiles::parseResolved((string) file_get_contents($file->getPathname())) ?? [], ClassLike::class) as $class) {
                $factory = (string) $class->namespacedName?->toString();
                $model = FactoryModels::modelOf($factory) ?? '';

                foreach ($class->getMethods() as $method) {
                    $calls = array_merge(...array_map($this->written(...), $finder->find($method, static fn (Node $node): bool => $node instanceof MethodCall || $node instanceof StaticCall)));
                    $methods[] = ['factory' => $factory, 'model' => $model, 'method' => $method->name->toString(), 'calls' => $calls];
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
    private function written(Node $call): array
    {
        if ($call instanceof StaticCall && $call->class instanceof Name && $call->name instanceof Identifier) {
            if ($call->class->isSpecialClassName()) {
                return ["->{$call->name->toString()}"];
            }

            // `Member::factory()` and `MemberFactory::new()`
            return [$call->class->getLast() . ($call->name->toString() === 'factory' ? '::factory' : '')];
        }

        if (! $call instanceof MethodCall || ! $call->name instanceof Identifier) {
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
