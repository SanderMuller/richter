<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use RuntimeException;

/**
 * The middleware that the router runs for a route, with each alias and group resolved and without the
 * ones that the route excludes.
 *
 * @internal
 */
final class RouteMiddleware
{
    /** The router, with the aliases and groups that the HTTP kernel gives it. A command does not always build that kernel. */
    public static function router(): Router
    {
        $router = resolve(Router::class);

        if (! $router instanceof Router) {
            throw new RuntimeException('The router binding did not resolve to a Router.');
        }

        if (! app()->resolved(Kernel::class)) {
            $aliases = $router->getMiddleware();
            $groups = $router->getMiddlewareGroups();
            rescue(static fn (): mixed => resolve(Kernel::class), report: false);

            // The kernel overwrites each one that it defines. In a request it does so before a provider adds to them.
            foreach (array_filter($aliases, is_string(...)) as $alias => $class) {
                $router->aliasMiddleware($alias, $class);
            }

            foreach ($groups as $group => $members) {
                foreach (is_array($members) ? array_filter($members, is_string(...)) : [] as $member) {
                    $router->pushMiddlewareToGroup((string) $group, $member);
                }
            }
        }

        return $router;
    }

    /**
     * A copy of the route to ask for its middleware. Laravel builds a controller to ask it for that, and a
     * constructor can do anything, an `exit` too. The object in this copy answers in its place.
     */
    public static function withoutController(Route $route): Route
    {
        $copy = clone $route;
        $copy->controller = new class {
            /** @return array{} */
            public function getMiddleware(): array
            {
                return [];
            }
        };

        return $copy;
    }

    /**
     * Null when a group that the route uses or excludes reaches itself: Laravel's own expansion has no cycle guard,
     * so `a -> b -> a` would exhaust the stack. A cycle in a group that this route does not use is no problem.
     *
     * @param  array<array-key, mixed>  $names  the middleware of the route, as {@see Route::gatherMiddleware()} gives it
     * @return list<string>|null
     */
    public static function resolve(Router $router, Route $route, array $names): ?array
    {
        $groups = $router->getMiddlewareGroups();
        $names = array_values(array_filter($names, is_string(...)));
        $excluded = $route->excludedMiddleware();

        if (array_any([...$names, ...array_filter($excluded, is_string(...))], static fn (string $name): bool => self::reachesItself($name, $groups, []))) {
            return null;
        }

        return array_values(array_filter($router->resolveMiddleware($names, $excluded), is_string(...)));
    }

    /**
     * @param  array<array-key, mixed>  $groups
     * @param  array<string, true>  $trail
     */
    private static function reachesItself(string $name, array $groups, array $trail): bool
    {
        $group = explode(':', $name, 2)[0];
        $members = $groups[$group] ?? null;

        if (! is_array($members) || isset($trail[$group])) {
            return isset($trail[$group]);
        }

        $trail[$group] = true;

        return array_any($members, static fn (mixed $member): bool => is_string($member) && self::reachesItself($member, $groups, $trail));
    }
}
