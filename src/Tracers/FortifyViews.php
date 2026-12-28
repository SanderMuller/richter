<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use Closure;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use SanderMuller\Richter\Graph\BladeViews;
use SanderMuller\Richter\Graph\ViewRoutes;
use SanderMuller\Richter\Support\AppFiles;

/**
 * The views that the app gives to Laravel Fortify, such as `Fortify::loginView('auth.login')`. A controller
 * of Fortify renders such a view, so no app code leads from the route to it.
 *
 * Each one is a marker edge from the route action to the view. {@see ViewRoutes} replaces it with an edge
 * from the route, when the app registers one. The markers never reach the graph: without a route, the view
 * must stay a view that nothing is seen to render.
 *
 * @internal
 */
final class FortifyViews
{
    public const string MARKER = 'fortify-view';

    private const string FACADE = 'Laravel\\Fortify\\Fortify';

    private const string CONTROLLERS = 'Laravel\\Fortify\\Http\\Controllers\\';

    /** Each method that takes a view: the action that renders it, and the name that `viewPrefix()` gives the view. */
    private const array VIEWS = [
        'loginView' => ['AuthenticatedSessionController@create', 'login'],
        'twoFactorChallengeView' => ['TwoFactorAuthenticatedSessionController@create', 'two-factor-challenge'],
        'registerView' => ['RegisteredUserController@create', 'register'],
        'requestPasswordResetLinkView' => ['PasswordResetLinkController@create', 'forgot-password'],
        'resetPasswordView' => ['NewPasswordController@create', 'reset-password'],
        'verifyEmailView' => ['EmailVerificationPromptController@__invoke', 'verify-email'],
        'confirmPasswordView' => ['ConfirmablePasswordController@show', 'confirm-password'],
    ];

    /**
     * @param  Closure(FunctionLike): list<string>  $viewsRendered  the views that a closure renders by name
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function markers(ClassMethod $method, string $projectRoot, Closure $viewsRendered): array
    {
        $markers = [];

        foreach (AppFiles::nodesOwnedBy($method, self::isFortifyCall(...)) as $call) {
            /** @var StaticCall $call */
            $name = $call->name instanceof Identifier ? $call->name->toString() : '';
            $argument = ($call->getArgs()[0] ?? null)?->value;
            $prefix = $name === 'viewPrefix' && $argument instanceof String_ ? $argument->value : null;

            foreach (self::VIEWS as $setter => [$action, $conventional]) {
                $views = match (true) {
                    $prefix !== null => [$prefix . $conventional],
                    $name === $setter => self::viewsIn($argument, $viewsRendered),
                    default => [],
                };

                foreach ($views as $view) {
                    if (BladeViews::existsIn($projectRoot, $view)) {
                        $markers[] = ['source' => self::CONTROLLERS . $action, 'target' => BladeViews::nodeId($view), 'type' => self::MARKER];
                    }
                }
            }
        }

        return $markers;
    }

    /**
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function withoutMarkers(array $edges): array
    {
        return array_values(array_filter($edges, static fn (array $edge): bool => $edge['type'] !== self::MARKER));
    }

    /**
     * @param  Closure(FunctionLike): list<string>  $viewsRendered
     * @return list<string>
     */
    private static function viewsIn(?Expr $argument, Closure $viewsRendered): array
    {
        return match (true) {
            $argument instanceof String_ => [$argument->value],
            $argument instanceof FunctionLike => $viewsRendered($argument),
            default => [],
        };
    }

    private static function isFortifyCall(Node $node): bool
    {
        return $node instanceof StaticCall && $node->class instanceof Name && AppFiles::resolveName($node->class) === self::FACADE;
    }
}
