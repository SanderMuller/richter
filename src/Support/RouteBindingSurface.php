<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\TraitUse;
use SanderMuller\Richter\Graph\CodeGraphBuilder;

/**
 * A `binds-route-model` edge from each method with a parameter typed as an app model to the
 * route-binding methods of that model, such as `resolveRouteBinding()` and `getRouteKeyName()`, and
 * those of its traits and app parents. When the method is a route action, the router calls them to
 * build the argument, and no app code calls them.
 *
 * The edge is drawn for every such method, because only the route list says which methods are
 * actions, and a method that is not one only selects more tests.
 *
 * Cross-file: a model, its traits and the methods that take it are different files, so it
 * accumulates across the consolidated AST pass in {@see CodeGraphBuilder} and answers after it.
 *
 * @internal
 */
final class RouteBindingSurface
{
    private const string MODEL = 'Illuminate\Database\Eloquent\Model';

    /** Methods the router calls on a model to bind a route parameter. */
    private const string ROUTE_BINDING_METHOD = '/^(?:resolveRouteBinding|resolveSoftDeletableRouteBinding|resolveChildRouteBinding|resolveSoftDeletableChildRouteBinding|resolveRouteBindingQuery|resolveChildRouteBindingQuery|getRouteKeyName|childRouteBindingRelationshipName)$/';

    /** @var array<string, array{parent: string|null, traits: list<string>, members: list<string>}> keyed by FQCN */
    private array $records = [];

    /** @var list<array{source: string, type: string}> a method and an app class one of its parameters is typed as */
    private array $parameters = [];

    /** @param  list<ClassLike>  $classLikes  every ClassLike in one file, any depth */
    public function collect(array $classLikes): void
    {
        foreach ($classLikes as $node) {
            // An anonymous class has no name, so no node a method of it could be.
            $fqcn = $node->namespacedName?->toString();

            if ($fqcn === null) {
                continue;
            }

            $this->records[$fqcn] = [
                'parent' => $node instanceof Class_ && $node->extends instanceof Name ? AppFiles::resolveName($node->extends) : null,
                'traits' => $this->traitsUsedBy($node),
                'members' => $this->bindingMembers($node),
            ];

            foreach ($node->getMethods() as $method) {
                $this->collectParameters($method, $fqcn);
            }
        }
    }

    private function collectParameters(ClassMethod $method, string $fqcn): void
    {
        foreach ($method->params as $param) {
            foreach (ContainerResolvedParameters::typeNames($param->type) as $type) {
                if (AppNamespace::isInApp($type)) {
                    $this->parameters[] = ['source' => "{$fqcn}::{$method->name->toString()}", 'type' => $type];
                }
            }
        }
    }

    /** @return list<array{source: string, target: string, type: string}> */
    public function edges(): array
    {
        $edges = [];
        $surfaces = [];

        foreach ($this->parameters as $parameter) {
            $surfaces[$parameter['type']] ??= $this->isModel($parameter['type']) ? $this->surfaceOf($parameter['type']) : [];

            foreach ($surfaces[$parameter['type']] as $target) {
                $edges[] = ['source' => $parameter['source'], 'target' => $target, 'type' => 'binds-route-model'];
            }
        }

        return AppFiles::dedupeEdges($edges, byType: true);
    }

    /**
     * The route-binding methods of the model, its traits and its app ancestors, each named on the
     * class-like that declares it, since that is the node a change seeds.
     *
     * @return list<string>
     */
    private function surfaceOf(string $model): array
    {
        $nodes = [];
        $pending = [$model];
        $seen = [];

        while ($pending !== []) {
            $fqcn = array_shift($pending);

            if (isset($seen[$fqcn]) || ! isset($this->records[$fqcn])) {
                continue;
            }

            $seen[$fqcn] = true;

            foreach ($this->records[$fqcn]['members'] as $member) {
                $nodes[] = "{$fqcn}::{$member}";
            }

            array_push($pending, ...$this->records[$fqcn]['traits']);

            if ($this->records[$fqcn]['parent'] !== null) {
                $pending[] = $this->records[$fqcn]['parent'];
            }
        }

        return $nodes;
    }

    /** Whether the class extends Eloquent's model, read up through the app classes collected here. */
    private function isModel(string $class): bool
    {
        $seen = [];

        while (isset($this->records[$class]) && ! isset($seen[$class])) {
            $seen[$class] = true;
            $parent = $this->records[$class]['parent'];

            if ($parent === null) {
                return false;
            }

            $class = $parent;
        }

        // `exists()` loads the class, and `is_subclass_of` does not autoload its second argument.
        return $class === self::MODEL || (LoadableClass::exists($class) && is_subclass_of($class, self::MODEL));
    }

    /** @return list<string> */
    private function bindingMembers(ClassLike $node): array
    {
        $members = [];

        foreach ($node->getMethods() as $method) {
            if (preg_match(self::ROUTE_BINDING_METHOD, $method->name->toString()) === 1) {
                $members[] = $method->name->toString();
            }
        }

        return $members;
    }

    /** @return list<string> */
    private function traitsUsedBy(ClassLike $node): array
    {
        $traits = [];

        foreach ($node->stmts as $statement) {
            if ($statement instanceof TraitUse) {
                foreach ($statement->traits as $trait) {
                    $traits[] = AppFiles::resolveName($trait);
                }
            }
        }

        return $traits;
    }
}
