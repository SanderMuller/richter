<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use BackedEnum;
use Closure;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Reflector;
use Illuminate\Support\Str;
use ReflectionClassConstant;
use ReflectionFunction;
use ReflectionParameter;
use SanderMuller\Richter\Analysis\ImpactAnalyzer;
use SanderMuller\Richter\Graph\CodeGraphBuilder;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\LoadableClass;
use SanderMuller\Richter\Support\ModelObservers;
use SanderMuller\Richter\Support\RouteMiddleware;
use SanderMuller\Richter\Support\RunningApplication;
use Throwable;
use UnitEnum;

/**
 * The policy that runs when code checks an ability by name: `$this->authorize('view', $post)`, `@can` in
 * a view, `can:view,post` on a route. The code names no policy, so a changed policy reached no code that
 * asks for it. {@see PolicyEdgeTracer} links the checks that name the policy class.
 *
 * Each check is first a marker edge that holds the policy methods and the classes that the model can
 * have. {@see edges()} replaces the markers in {@see CodeGraphBuilder}, where the policy of each model
 * is known. The markers never reach the graph.
 *
 * When the policy of the model is known, the check gets an `authorizes` edge to the policy class, and to
 * each inherited method that it runs: the ability, `before()` and the constructor. Otherwise, as for most
 * checks in a view, it gets a `may-authorize` edge to those methods of every policy that has the ability.
 * That edge is for test selection: it counts for no risk, and shows as context only ({@see ImpactAnalyzer::ASSOCIATION_EDGE_TYPES}).
 *
 * @phpstan-type Edge array{source: string, target: string, type: string}
 * @phpstan-type Inheritance array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>, abstract?: array<string, list<string>>}>
 *
 * @internal
 */
final class PolicyChecks
{
    public const string POSSIBLE = 'may-authorize';

    private const string MARKER = 'checks-ability:';

    /** `@can('view', $post)`, and most calls of {@see AbilityCheck}. The model is the class of `Post::class`. */
    private const string TEXT_CHECK = '/(?:@(?:else)?can(?:not|any)?|(?:->|::)(?:authorize|can|cannot|cant|canAny|allows|denies|check|any|none|inspect))\s*\(\s*(?<ability>(?:[^,()\[\]]++|(?<nested>[(\[](?:[^()\[\]]++|(?&nested))*+[)\]]))++),\s*(?:\[\s*)?(?:(?<model>[\w\\\\]+)::class)?/';

    /** `'view'`, and `App\Enums\Ability::View`. */
    private const string TEXT_ABILITY = '/([\'"])(?<name>[^\'"]+)\1|(?<constant>[\w\\\\]+::\w++)(?!\s*\()/';

    /**
     * @param  list<string>  $abilities  as {@see AbilityCheck} gives them
     * @param  string|null  $model  a class that the model can have, or null when the code does not say
     * @return Edge
     */
    public static function marker(string $source, array $abilities, ?string $model): array
    {
        return ['source' => $source, 'target' => (string) $model, 'type' => self::MARKER . implode('|', $abilities)];
    }

    /** @return list<Edge> a marker for each check in the source of a view, or of a route's closure */
    public static function textMarkers(string $source, string $text): array
    {
        preg_match_all(self::TEXT_CHECK, $text, $checks, PREG_SET_ORDER);
        $markers = [];

        foreach ($checks as $check) {
            preg_match_all(self::TEXT_ABILITY, $check['ability'], $names, PREG_SET_ORDER);
            $abilities = array_map(static fn (array $name): string => ltrim($name['constant'] ?? AbilityCheck::policyMethodFor($name['name'] ?? ''), '\\'), $names);

            // A variable or a call can give another ability than the ones the text names.
            if ($abilities === [] || strpbrk($check['ability'], '$(') !== false) {
                $abilities[] = AbilityCheck::ANY;
            }

            $model = ltrim($check['model'] ?? '', '\\');
            $markers[] = self::marker($source, $abilities, AppNamespace::isInApp($model) ? $model : null);
        }

        return $markers;
    }

    /**
     * The checks of each registered route: its `can` middleware, and what its closure asks for. Only the
     * running application has a router to ask.
     *
     * @return list<Edge>
     */
    public static function routeMarkers(string $projectRoot): array
    {
        if (! RunningApplication::isProject($projectRoot)) {
            return [];
        }

        $markers = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach (array_diff($route->methods(), ['HEAD']) as $verb) {
                $node = "route::{$verb}::/" . ltrim($route->uri(), '/');
                array_push($markers, ...self::middlewareMarkers($node, $route), ...self::textMarkers($node, self::closureSource($route)));
            }
        }

        return $markers;
    }

    /** By name only. A policy that a provider or an attribute names can have any name: {@see edges()} reads those from the graph. */
    public static function isPolicy(string $class): bool
    {
        return str_ends_with($class, 'Policy') || str_contains($class, '\\Policies\\');
    }

    /** @return list<Edge> */
    private static function middlewareMarkers(string $node, RoutingRoute $route): array
    {
        $markers = [];

        foreach (self::middlewareOf($route) as $middleware) {
            [$class, $arguments] = [...explode(':', $middleware, 2), ''];
            [$ability, $model] = [...explode(',', $arguments), '', ''];

            if ($model !== '' && LoadableClass::exists($class) && is_a($class, Authorize::class, allow_string: true)) {
                $model = str_contains($model, '\\') ? ltrim($model, '\\') : self::boundClass($route, $model);
                $markers[] = self::marker($node, [AbilityCheck::policyMethodFor($ability)], $model);
            }
        }

        return $markers;
    }

    /** @return list<string> */
    private static function middlewareOf(RoutingRoute $route): array
    {
        // Laravel builds a controller to ask it for its middleware, and a constructor can do anything, an
        // `exit` too. This object answers in its place: {@see AbilityCheck} reads the constructor.
        $copy = clone $route;
        $copy->controller = new class {
            /** @return array{} */
            public function getMiddleware(): array
            {
                return [];
            }
        };

        try {
            $names = $copy->gatherMiddleware();
        } catch (Throwable) {
            // The controller cannot load, or its static `middleware()` or an attribute failed. The route's own list needs none.
            $names = $route->middleware();
        }

        $router = RouteMiddleware::router();

        try {
            return RouteMiddleware::resolve($router, $copy, $names) ?? [];
        } catch (Throwable) {
            // Laravel loads each middleware to sort them, and the controller for its exclusions. One cannot load.
            $can = $router->getMiddleware()['can'] ?? null;

            return array_values(array_map(static fn (string $name): string => is_string($can) && str_starts_with($name, 'can:') ? $can . substr($name, 3) : $name, array_filter($names, is_string(...))));
        }
    }

    private static function closureSource(RoutingRoute $route): string
    {
        $action = $route->getAction('uses');

        if (! $action instanceof Closure) {
            return '';
        }

        $function = new ReflectionFunction($action);
        $file = (string) $function->getFileName();
        $first = (int) $function->getStartLine() - 1;

        return is_file($file) ? implode("\n", array_slice(explode("\n", (string) file_get_contents($file)), $first, (int) $function->getEndLine() - $first)) : '';
    }

    /** The model class that the route's action types for a URI parameter. */
    private static function boundClass(RoutingRoute $route, string $name): ?string
    {
        try {
            $parameters = $route->signatureParameters(['subClass' => UrlRoutable::class]);
        } catch (Throwable) {
            return null;
        }

        $parameter = array_find($parameters, static fn (mixed $parameter): bool => $parameter instanceof ReflectionParameter && in_array($name, [$parameter->getName(), Str::snake($parameter->getName())], strict: true));

        return $parameter instanceof ReflectionParameter ? Reflector::getParameterClassName($parameter) : null;
    }

    /**
     * @param  list<Edge>  $markers
     * @param  list<Edge>  $edges  the graph, and what each class declares: the policy of each model, and the traits of each policy
     * @param  Inheritance  $inheritance  the app classes
     * @return list<Edge>
     */
    public static function edges(array $markers, array $edges, array $inheritance): array
    {
        $byModel = [];

        foreach ($edges as $edge) {
            if ($edge['type'] === 'model-to-policy' && isset($inheritance[$edge['target']])) {
                $byModel[$edge['source']][] = $edge['target'];
            }
        }

        $traits = TraitMethods::declarationsIn($edges);
        $methods = [];

        foreach ([...array_filter(array_keys($inheritance), self::isPolicy(...)), ...array_merge(...array_values($byModel))] as $policy) {
            $methods[$policy] ??= self::methodsOf($policy, $inheritance, $traits);
        }

        // A constant of a policy says which policy the check asks, unless another policy inherits the constant.
        $leaves = array_diff_key($methods, array_flip(array_filter(array_column($inheritance, 'parent'), is_string(...))));
        $known = [];
        $checks = [];

        foreach ($markers as $marker) {
            $known[$marker['target']] ??= array_intersect_key($methods, array_flip(self::policiesFor($marker['target'], $byModel, array_keys($methods), $inheritance)));

            foreach (self::linksOf($marker, $known[$marker['target']], $methods, $leaves) as $target => $type) {
                $checks[] = ['source' => $marker['source'], 'target' => $target, 'type' => $type];
            }
        }

        return AppFiles::dedupeEdges($checks, byType: true);
    }

    /**
     * @param  Edge  $marker
     * @param  array<string, array<string, string>>  $known  the policies of the model => their methods
     * @param  array<string, array<string, string>>  $all  every policy => its methods
     * @param  array<string, array<string, string>>  $leaves  the same, for each policy that no class extends
     * @return array<string, 'authorizes'|'may-authorize'> by the node it leads to
     */
    private static function linksOf(array $marker, array $known, array $all, array $leaves): array
    {
        $names = explode('|', substr($marker['type'], strlen(self::MARKER)));
        $abilities = array_merge(...array_map(self::valuesOf(...), $names));

        if ($known === []) {
            $named = array_intersect_key($leaves, array_flip(array_map(static fn (string $name): string => explode('::', $name, 2)[0], $names)));
            // An enum of abilities can be in the namespace of the policies.
            $known = array_filter($named, static fn (array $methods, string $policy): bool => self::nodesOfKnown($policy, $methods, array_values(array_diff($abilities, [AbilityCheck::ANY]))) !== [], ARRAY_FILTER_USE_BOTH);
        }

        $class = explode('::', $marker['source'], 2)[0];
        $links = [];

        foreach ($known === [] ? $all : $known as $policy => $methods) {
            // A policy that asks for another ability of its own reaches that method, and not its own class.
            $nodes = $known === [] || $policy === $class ? self::nodesOf($methods, $abilities) : self::nodesOfKnown($policy, $methods, $abilities);
            $links += array_fill_keys($nodes, $known === [] ? self::POSSIBLE : 'authorizes');
        }

        unset($links[$marker['source']]);

        return $links;
    }

    /** @return list<string> the names in a constant or an enum case, such as `App\Enums\Ability::View` */
    private static function valuesOf(string $ability): array
    {
        if (! str_contains($ability, '::')) {
            return [$ability];
        }

        [$class, $constant] = explode('::', $ability, 2);

        try {
            // Reads a private constant too.
            return LoadableClass::exists($class) ? self::namesIn(new ReflectionClassConstant($class, $constant)->getValue()) : [AbilityCheck::ANY];
        } catch (Throwable) {
            return [AbilityCheck::ANY];
        }
    }

    /** @return list<string> */
    private static function namesIn(mixed $value): array
    {
        return match (true) {
            is_array($value) => array_merge(...array_map(self::namesIn(...), array_values($value))),
            $value instanceof BackedEnum => self::namesIn($value->value),
            $value instanceof UnitEnum => [$value->name],
            is_string($value) => [AbilityCheck::policyMethodFor($value)],
            default => [],
        };
    }

    /**
     * What Laravel runs of a policy for these abilities. Of a policy without the ability it runs only the
     * constructor, which does not count here.
     *
     * @param  array<string, string>  $methods
     * @param  list<string>  $abilities
     * @return list<string>
     */
    private static function nodesOf(array $methods, array $abilities): array
    {
        $asked = array_intersect_key($methods, array_flip(array_map(strtolower(...), $abilities)));

        return $asked === [] ? [] : array_values([...$asked, ...array_intersect_key($methods, ['before' => true, '__construct' => true])]);
    }

    /**
     * The class, and the methods that a parent or a trait holds: no edge leads there from the class.
     *
     * @param  array<string, string>  $methods
     * @param  list<string>  $abilities
     * @return list<string>
     */
    private static function nodesOfKnown(string $policy, array $methods, array $abilities): array
    {
        $isAny = in_array(AbilityCheck::ANY, $abilities, strict: true);
        $nodes = $isAny ? array_values($methods) : self::nodesOf($methods, $abilities);

        // The app does not show the abilities that a parent or a trait in a package gives.
        if ($nodes === [] && ! $isAny && (! LoadableClass::exists($policy) || ! array_any($abilities, static fn (string $ability): bool => method_exists($policy, $ability)))) {
            return [];
        }

        return [$policy, ...array_filter($nodes, static fn (string $node): bool => ! str_starts_with($node, "{$policy}::"))];
    }

    /**
     * The policies of the model, of its parents and of its children: a value typed as the parent can
     * be a child, and a child without a policy of its own can use that of its parent.
     *
     * @param  array<string, list<string>>  $byModel
     * @param  list<string>  $policies
     * @param  Inheritance  $inheritance
     * @return list<string>
     */
    private static function policiesFor(string $model, array $byModel, array $policies, array $inheritance): array
    {
        $found = [];

        foreach ($model === '' ? [] : [...ModelObservers::lineage($model, $inheritance), ...ModelEventTracer::subclassesOf($model, $inheritance)] as $class) {
            // Also a `{Model}Policy` in another namespace, as a `Gate::guessPolicyNamesUsing()` callback can give.
            $named = '\\' . class_basename($class) . 'Policy';
            $found = [...$found, ...$byModel[$class] ?? [], ...array_filter($policies, static fn (string $policy): bool => str_ends_with($policy, $named))];
        }

        return array_values(array_unique($found));
    }

    /**
     * @param  Inheritance  $inheritance
     * @param  array{uses: array<string, list<string>>, declared: array<string, array<string, true>>}  $traits
     * @return array<string, string> lower-cased method => the member node that holds its body
     */
    private static function methodsOf(string $policy, array $inheritance, array $traits): array
    {
        $methods = [];

        foreach (ModelObservers::lineage($policy, $inheritance) as $class) {
            foreach ($inheritance[$class]['declared'] ?? [] as $method) {
                $methods[strtolower($method)] ??= "{$class}::{$method}";
            }

            $methods += $inheritance[$class]['given'] ?? TraitMethods::declaredFor($traits, $class);
        }

        return $methods;
    }

    /**
     * @param  list<Edge>  $edges
     * @return list<Edge>
     */
    public static function markersIn(array $edges): array
    {
        return array_values(array_filter($edges, static fn (array $edge): bool => str_starts_with($edge['type'], self::MARKER)));
    }

    /**
     * @param  list<Edge>  $edges
     * @return list<Edge>
     */
    public static function withoutMarkers(array $edges): array
    {
        return array_values(array_filter($edges, static fn (array $edge): bool => ! str_starts_with($edge['type'], self::MARKER)));
    }
}
