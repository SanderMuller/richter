<?php declare(strict_types=1);

namespace SanderMuller\Richter\Graph;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\ViewController;
use Illuminate\Support\Facades\Route;
use LaraMint\LaravelBrain\Analysis\MiddlewareAnalyzer;
use LaraMint\LaravelBrain\Analysis\MiddlewareRegistry;
use LaraMint\LaravelBrain\Analysis\RouteAnalyzer;
use LaraMint\LaravelBrain\Analysis\RouteDefinition;
use LaraMint\LaravelBrain\Analysis\SecurityAnalyzer;
use SanderMuller\Richter\Support\RouteMiddleware;
use SanderMuller\Richter\Support\RunningApplication;
use SanderMuller\Richter\Tracers\FortifyViews;
use Throwable;

/**
 * The routes that render a page of the app from a controller of a package: `Route::view()`, `Route::inertia()`,
 * and the pages that {@see FortifyViews} names. Brain drops each route with a vendor controller, so this reads
 * them from the router and gives them what Brain gives any other route: the view, the middleware and the exposure.
 *
 * None when the project is not the running app.
 *
 * @phpstan-import-type MetadataShape from NodeMetadata
 * @phpstan-import-type SecurityShape from NodeMetadata
 *
 * @internal
 */
final readonly class ViewRoutes
{
    /** `Route::inertia()` renders a frontend page, so its route links to its middleware and to no view. */
    private const string INERTIA = 'Inertia\\Controller';

    /**
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @param  list<array{source: string, target: string, type: string}>  $middlewareEdges  with the parameters of each middleware, as {@see NodeMetadata::withRouteGates()} reads them
     * @param  array<string, MetadataShape>  $metadata  of the whole graph
     */
    private function __construct(public array $edges, public array $middlewareEdges, public array $metadata) {}

    /**
     * @param  list<array{source: string, target: string, type: string}>  $edges  the graph, with the markers of {@see FortifyViews}
     * @param  array<string, MetadataShape>  $metadata  what Brain says about each node
     */
    public static function in(string $projectRoot, array $edges, array $metadata): self
    {
        if (! RunningApplication::isProject($projectRoot)) {
            return new self([], [], $metadata);
        }

        $rendered = [];

        foreach ($edges as $edge) {
            if ($edge['type'] === FortifyViews::MARKER) {
                $rendered[$edge['source']][] = $edge['target'];
            }
        }

        $registry = null;
        $links = [];
        $middlewareEdges = [];
        $surfaces = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $views = self::viewOf($route, $projectRoot) ?? $rendered[ltrim($route->getActionName(), '\\')] ?? null;

            if ($views === null) {
                continue;
            }

            $registry ??= new MiddlewareAnalyzer()->analyze($projectRoot);
            $middleware = self::middlewareOf($route);
            $uri = '/' . ltrim($route->uri(), '/');

            foreach (array_diff($route->methods(), ['HEAD']) as $verb) {
                $node = "route::{$verb}::{$uri}";
                $surfaces[$node][] = $middleware === null ? null : self::securityOf($verb, $uri, array_keys($middleware), $registry, $projectRoot);

                foreach ($views as $view) {
                    $links[] = ['source' => $node, 'target' => $view, 'type' => 'action-to-view'];
                }

                foreach ($middleware ?? [] as $runs) {
                    $class = explode(':', $runs, 2)[0];
                    $links[] = ['source' => $node, 'target' => str_contains($class, '\\') ? $class : "middleware::{$class}", 'type' => 'route-to-middleware'];
                    $middlewareEdges[] = ['source' => $node, 'target' => "middleware::{$runs}", 'type' => 'route-to-middleware'];
                }
            }
        }

        return new self($links, $middlewareEdges, self::withSurfaces($metadata, $surfaces));
    }

    /** @return list<string>|null the node of the view of a `Route::view()` route, none for a view of a package or a page of Inertia, or null for another route */
    private static function viewOf(RoutingRoute $route, string $projectRoot): ?array
    {
        $view = $route->defaults['view'] ?? null;
        $controller = ltrim((string) $route->getControllerClass(), '\\');

        if ($controller === self::INERTIA) {
            return [];
        }

        if (! is_string($view) || $controller !== ViewController::class) {
            return null;
        }

        return BladeViews::existsIn($projectRoot, $view) ? [BladeViews::nodeId($view)] : [];
    }

    /**
     * Each middleware that the route names and does not exclude, with the class that it stands for. A group
     * stands for itself, as in the rest of the graph. Null when the router cannot tell.
     *
     * @return array<string, string>|null
     */
    private static function middlewareOf(RoutingRoute $route): ?array
    {
        $middleware = [];

        try {
            $router = RouteMiddleware::router();
            $route = RouteMiddleware::withoutController($route);

            foreach (array_filter($route->gatherMiddleware(), is_string(...)) as $name) {
                $runs = RouteMiddleware::resolve($router, $route, [$name]);

                if ($runs === null) {
                    return null;
                }

                if ($runs !== []) {
                    $middleware[$name] = isset($router->getMiddlewareGroups()[$name]) ? $name : ltrim($runs[0], '\\');
                }
            }
        } catch (Throwable) {
            // Laravel loads the controller and each middleware, and one of them cannot load.
            return null;
        }

        return $middleware;
    }

    /**
     * Brain's own verdict, from the names it reads on any other route.
     *
     * @param  list<string>  $middleware
     * @return SecurityShape|null
     */
    private static function securityOf(string $verb, string $uri, array $middleware, MiddlewareRegistry $registry, string $projectRoot): ?array
    {
        // `RouteDefinition` is declared in the file of `RouteAnalyzer`, so only that name autoloads it.
        class_exists(RouteAnalyzer::class);

        $route = new RouteDefinition($verb, $uri, controller: '', action: '', middlewares: $middleware, name: '', file: '', line: 0);
        $patterns = config('laravel-brain.security.auth_middleware', []);
        $analyzer = new SecurityAnalyzer(extraAuthPatterns: is_array($patterns) ? array_values(array_filter($patterns, is_string(...))) : []);
        $verdict = $analyzer->analyze([$route], $registry, [], $projectRoot)["route::{$verb}::{$uri}"] ?? null;

        return NodeMetadata::fromBrainNodeData(['security' => $verdict], $projectRoot)['security'] ?? null;
    }

    /**
     * Two registered routes can share a node, such as one URI on two domains. A verdict counts only when it
     * holds for both, because a wrong guard hides a risk.
     *
     * @param  array<string, MetadataShape>  $metadata
     * @param  array<string, non-empty-list<SecurityShape|null>>  $surfaces
     * @return array<string, MetadataShape>
     */
    private static function withSurfaces(array $metadata, array $surfaces): array
    {
        foreach ($surfaces as $node => $verdicts) {
            $surface = ['uri' => explode('::', $node, 3)[2]];

            if ($verdicts[0] !== null && array_all($verdicts, static fn (?array $verdict): bool => $verdict === $verdicts[0])) {
                $surface['security'] = $verdicts[0];
            }

            $metadata[$node] = NodeMetadata::merge($metadata[$node] ?? [], $surface);
        }

        return $metadata;
    }
}
