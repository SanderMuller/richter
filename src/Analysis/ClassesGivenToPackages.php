<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use Illuminate\Support\ServiceProvider;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\PropertyItem;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Changes\ClassSources;
use SanderMuller\Richter\Changes\ServiceProviderChange;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\LoadableClass;
use Symfony\Component\Finder\Finder;

/**
 * The app classes that a service provider gives to the framework or a package, by name or as an object:
 * `Fortify::createUsersUsing(CreateNewUser::class)`, `Request::mixin(new RequestMacros())`. The
 * package runs such a class where no app code calls it.
 *
 * Left out: a binding of an app type, because app code asks for that type, and the
 * {@see FOLLOWED_TYPES}. The code of a closure that the call gets counts too, because it runs later.
 *
 * Not found: a class that comes from a variable or from another method, a class that goes to an object
 * of an app class, and the other classes in a closure that binds an app type.
 *
 * @internal
 */
final class ClassesGivenToPackages
{
    /** Container methods that only ask for a class. */
    private const array RESOLVING_METHODS = ['make', 'makeWith', 'get', 'bound', 'when', 'needs'];

    /** Methods with a callback or a class that runs for the first argument, an event or an abstract. */
    private const array LISTENING_METHODS = ['listen', 'resolving', 'afterResolving', 'callAfterResolving'];

    /** Methods of the provider itself that keep a callback for the framework. */
    private const array OWN_CALLBACK_METHODS = ['booting', 'booted', 'callAfterResolving'];

    /** Container methods that bind an abstract, the first argument, to a class. */
    private const array BINDING_METHODS = ['bind', 'singleton', 'scoped', 'bindIf', 'singletonIf', 'scopedIf', 'instance', 'extend'];

    /**
     * Commands, admin resources and Livewire components are entry points. A package mostly queries a model, and a
     * line such as `Cashier::useCustomerModel(User::class)` must not make each `User` change unsafe.
     */
    private const array FOLLOWED_TYPES = [Model::class, ServiceProvider::class, Command::class, 'Livewire\\Component', 'Filament\\Resources\\Resource', 'Laravel\\Nova\\Resource'];

    /** @return array<string, true> */
    public static function in(string $projectRoot): array
    {
        if (! is_dir($projectRoot . '/app')) {
            return [];
        }

        $classes = [];

        $read = static fn (string $path): ?string => is_file("{$projectRoot}/{$path}") ? (string) file_get_contents("{$projectRoot}/{$path}") : null;
        $classSource = ClassSources::reader($read, $read);

        // The search spares the parse of most files. A provider registers in one of these places.
        foreach (Finder::create()->files()->in($projectRoot . '/app')->name('*.php')->contains('/\bfunction\s+(?:boot|register)\s*\(|\$(?:bindings|singletons)\b|\bextends\s+[\w\\\\]*Provider\b/') as $file) {
            if (ServiceProviderChange::declaresProvider($file->getContents(), false, $classSource)) {
                $classes += array_fill_keys(self::givenIn(AppFiles::parseResolved($file->getContents()) ?? []), true);
            }
        }

        return $classes;
    }

    /**
     * @param  list<Stmt>  $ast  a name-resolved AST ({@see AppFiles::parseResolved()})
     * @return array<string>
     */
    private static function givenIn(array $ast): array
    {
        $given = [];

        foreach (new NodeFinder()->find($ast, static fn (Node $node): bool => true) as $node) {
            array_push($given, ...self::classesIn(match (true) {
                $node instanceof MethodCall, $node instanceof NullsafeMethodCall, $node instanceof StaticCall => self::valuesGivenBy($node),
                $node instanceof PropertyItem => self::valuesBoundBy($node),
                default => [],
            }));
        }

        return array_filter($given, static fn (string $class): bool => AppNamespace::isInApp($class) && ! self::isFollowed($class));
    }

    public static function isFollowed(string $class): bool
    {
        return LoadableClass::exists($class) && array_any(self::FOLLOWED_TYPES, static fn (string $type): bool => is_subclass_of($class, $type));
    }

    /** @return list<Expr> */
    private static function valuesGivenBy(MethodCall|NullsafeMethodCall|StaticCall $call): array
    {
        if (! $call->name instanceof Identifier || ! self::runsOtherCode($call, $call->name->toString())) {
            return [];
        }

        // Empty for `Labels::use(...)`, which calls nothing.
        $arguments = array_values(array_filter($call->getRawArgs(), static fn (Node $argument): bool => $argument instanceof Arg));
        $values = array_column($arguments, 'value');
        $method = $call->name->toString();
        $subject = array_find_key($arguments, static fn (Arg $argument): bool => in_array($argument->name?->toString(), ['abstract', 'events'], strict: true)) ?? 0;
        $others = array_values(array_diff_key($values, [$subject => true]));

        if ($others !== [] && in_array($method, self::LISTENING_METHODS, strict: true)) {
            return $others;
        }

        // `make()` or `extend()` of a package class is not the container's.
        if ($call instanceof StaticCall && self::receiverOf($call) !== App::class) {
            return $values;
        }

        if ($method === 'give' && ! $call instanceof StaticCall && $call->var instanceof MethodCall) {
            return self::isAppType($call->var->getRawArgs()[0] ?? null) ? [] : $values;
        }

        if (in_array($method, self::BINDING_METHODS, strict: true) && ($method !== 'extend' || $others !== [])) {
            return self::isAppType($arguments[$subject] ?? null) ? [] : ($others === [] ? $values : $others);
        }

        // A callback in a method of that name, as in `$event->when(fn () => ...)`, is not the container's.
        return in_array($method, self::RESOLVING_METHODS, strict: true)
            ? array_values(array_filter($values, static fn (Expr $value): bool => $value instanceof FunctionLike))
            : $values;
    }

    /** Whether the call can run code outside the app. */
    private static function runsOtherCode(MethodCall|NullsafeMethodCall|StaticCall $call, string $method): bool
    {
        // Mostly `$model::saved(...)` in a loop over models, which has edges of its own.
        if ($call instanceof StaticCall && $call->class instanceof Expr) {
            return false;
        }

        $receiver = self::receiverOf($call);

        return $receiver === 'this' ? in_array($method, self::OWN_CALLBACK_METHODS, strict: true) : ! AppNamespace::isInApp($receiver);
    }

    /**
     * The classes in `$bindings` and `$singletons`, which a provider binds without a call.
     *
     * @return list<Expr>
     */
    private static function valuesBoundBy(PropertyItem $property): array
    {
        if (! in_array($property->name->toString(), ['bindings', 'singletons'], strict: true) || ! $property->default instanceof Array_) {
            return [];
        }

        $bound = array_filter($property->default->items, static fn (ArrayItem $item): bool => $item->key instanceof Expr && ! self::isAppType($item->key));

        return array_values(array_column($bound, 'value'));
    }

    /** The class that a call names as its receiver, `this` for the provider itself, and an empty string for any other value. */
    private static function receiverOf(MethodCall|NullsafeMethodCall|StaticCall $call): string
    {
        $receiver = $call instanceof StaticCall ? $call->class : $call->var;

        if ($receiver instanceof New_) {
            $receiver = $receiver->class;
        } elseif (($receiver instanceof FuncCall || $receiver instanceof MethodCall) && in_array($receiver->name instanceof Expr ? '' : $receiver->name->toString(), ['app', 'resolve', 'make'], strict: true)) {
            return self::classesIn(array_slice($receiver->getRawArgs(), 0, 1))[0] ?? '';
        }

        return match (true) {
            $receiver instanceof Name => $receiver->isSpecialClassName() ? 'this' : AppFiles::resolveName($receiver),
            $receiver instanceof Variable && $receiver->name === 'this' => 'this',
            default => '',
        };
    }

    private static function isAppType(?Node $value): bool
    {
        $value = $value instanceof Arg ? $value->value : $value;

        // `singleton(function (): Writer {...})` names the abstract in the return type.
        if ($value instanceof FunctionLike) {
            return $value->getReturnType() instanceof Name && AppNamespace::isInApp(AppFiles::resolveName($value->getReturnType()));
        }

        return $value instanceof Node && array_any(self::classesIn([$value]), AppNamespace::isInApp(...));
    }

    /**
     * The classes that the code names, builds or calls, at any depth.
     *
     * @param  array<Node>  $code
     * @return list<string>
     */
    private static function classesIn(array $code): array
    {
        $classes = [];

        foreach (new NodeFinder()->find($code, static fn (Node $node): bool => true) as $node) {
            if ($node instanceof String_) {
                // Also `'App\Shelf\LabelWriter@write'`.
                $classes[] = ltrim(explode('@', $node->value, 2)[0], '\\');
            } elseif (($node instanceof New_ || $node instanceof StaticCall || ($node instanceof ClassConstFetch && $node->name instanceof Identifier && $node->name->toString() === 'class')) && $node->class instanceof Name) {
                $classes[] = AppFiles::resolveName($node->class);
            }
        }

        return $classes;
    }
}
