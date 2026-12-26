<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

use Illuminate\Database\Eloquent\Relations\Concerns\AsPivot;
use LaraMint\LaravelBrain\Analysis\ModelAnalyzer;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;

/**
 * Reads the relation methods of one class-like from its source, for {@see RelationIndex}: the model each
 * one returns, its pivot class, and the relation that it narrows.
 *
 * @internal
 */
final class RelationMethods
{
    /**
     * The relationship kinds whose value is a COLLECTION rather than a model. A chain through one of
     * them ends there: `$post->comments` is an Eloquent collection, so a `->author` after it is a
     * collection member, not a relation on `Comment`.
     *
     * @var list<string>
     */
    private const array TO_MANY = ['hasMany', 'hasManyThrough', 'belongsToMany', 'morphMany', 'morphToMany', 'morphedByMany'];

    private const string RELATIONS = 'Illuminate\\Database\\Eloquent\\Relations\\';

    /** The calls after which a chain continues on a model or a collection, and no longer on the relation. */
    private const string GIVES_A_MODEL = '/^(?:first|find|sole|get|make|create)(?![a-z])/';

    /**
     * The relation methods one class-like declares: a method whose body calls
     * `$this-><relationshipMethod>(Related::class)`.
     *
     * A method naming two different targets declares nothing here. The runtime picks between them
     * from state this cannot see, and naming one would send a reader to a model the code may never
     * return. The class itself, as `self::class`, counts only when the method returns the relation and
     * names no other model: `root(): self` gives a model, and its declared type already says which.
     *
     * @return array<string, array{related: string, toMany: bool, isStatic?: true, pivot?: string}>
     */
    public static function in(ClassLike $node, string $fqcn): array
    {
        $relations = [];
        $finder = new NodeFinder();

        foreach ($node->getMethods() as $method) {
            $targets = [];
            $own = [];
            $pivots = [];

            foreach ($finder->findInstanceOf($method, MethodCall::class) as $call) {
                $related = self::relatedIn($call, $fqcn);
                $pivots += self::pivotIn($call, $fqcn);
                $self = self::ownClassIn($call);

                if ($related !== null) {
                    $self === null ? $targets[$related['related']] = $related : $own[$self] = $related;
                }
            }

            $targets = $targets === [] && self::returnsRelation($method) ? $own : $targets;

            if (count($targets) === 1) {
                $relations[$method->name->toString()] = array_values($targets)[0] + (count($pivots) === 1 ? ['pivot' => array_key_first($pivots)] : []);
            }
        }

        return $relations;
    }

    /**
     * The methods that return a relation of the class with more conditions, as `admins()` does with
     * `return $this->members()->wherePivot('role', 'admin')`. The declared return type says which kind
     * of relation the chain ends in: `return $this->posts()->one()` gives one model.
     *
     * @return array<string, array{narrows: string, toMany: bool, pivot?: string}>
     */
    public static function narrowedIn(ClassLike $node, string $fqcn): array
    {
        $narrowed = [];

        foreach ($node->getMethods() as $method) {
            $type = $method->returnType instanceof Name ? AppFiles::resolveName($method->returnType) : '';
            $kind = lcfirst(class_basename($type));

            if ($type !== self::RELATIONS . class_basename($type) || ! in_array($kind, ModelAnalyzer::RELATIONSHIP_METHODS, true)) {
                continue;
            }

            $starts = array_map(static fn (Return_ $return): ?string => self::startOf($return->expr), self::returnsOf($method));
            $start = $starts[0] ?? null;

            // Two relations name no single model, for the reason that `in()` gives.
            if ($start !== null && array_all($starts, static fn (?string $other): bool => $other === $start)) {
                $pivots = array_merge(...array_map(static fn (MethodCall $call): array => self::pivotIn($call, $fqcn), new NodeFinder()->findInstanceOf($method, MethodCall::class)));
                $narrowed[$method->name->toString()] = ['narrows' => $start, 'toMany' => in_array($kind, self::TO_MANY, true)] + (count($pivots) === 1 ? ['pivot' => array_key_first($pivots)] : []);
            }
        }

        return $narrowed;
    }

    /** By the declared type, or by each `return` when the method declares none. */
    private static function returnsRelation(ClassMethod $method): bool
    {
        if ($method->returnType !== null) {
            return $method->returnType instanceof Name && str_starts_with(AppFiles::resolveName($method->returnType), self::RELATIONS);
        }

        return array_all(self::returnsOf($method), static fn (Return_ $return): bool => in_array(self::startOf($return->expr), ModelAnalyzer::RELATIONSHIP_METHODS, true));
    }

    /** @return list<Return_> without those of a closure in the method */
    private static function returnsOf(ClassMethod $method): array
    {
        $finder = new NodeFinder();
        $inner = array_merge(...array_map(static fn (Closure $closure): array => $finder->findInstanceOf($closure, Return_::class), $finder->findInstanceOf($method, Closure::class)));

        return array_values(array_filter($finder->findInstanceOf($method, Return_::class), static fn (Return_ $return): bool => ! in_array($return, $inner, strict: true)));
    }

    /** `members` for `$this->members()->wherePivot()`. Null when the chain leaves the relation, as `first()` does. */
    private static function startOf(?Expr $returned): ?string
    {
        while ($returned instanceof MethodCall && $returned->name instanceof Identifier) {
            $name = $returned->name->toString();
            $returned = $returned->var;

            if ($returned instanceof Variable && $returned->name === 'this') {
                return $name;
            }

            if (preg_match(self::GIVES_A_MODEL, $name) === 1) {
                return null;
            }
        }

        return null;
    }

    /**
     * The model one `$this->hasMany(Related::class)`-shaped call names, or null for anything else:
     * a call on another receiver, a relationship method with no class argument (`morphTo()`), a
     * variable target, or a model outside the app namespace, whose node no lane could walk anyway.
     *
     * @return array{related: string, toMany: bool, isStatic?: true}|null
     */
    private static function relatedIn(MethodCall $call, string $fqcn): ?array
    {
        if (! $call->var instanceof Variable
            || $call->var->name !== 'this'
            || ! $call->name instanceof Identifier
            || ! in_array($call->name->toString(), ModelAnalyzer::RELATIONSHIP_METHODS, true)) {
            return null;
        }

        $related = self::appClassIn($call, $fqcn);

        return $related === null ? null : ['related' => $related, 'toMany' => in_array($call->name->toString(), self::TO_MANY, true)] + (self::ownClassIn($call) === 'static' ? ['isStatic' => true] : []);
    }

    /** @return array<string, true> the pivot class that the call names, as a key: `using(Membership::class)`, or a pivot class in place of the table */
    private static function pivotIn(MethodCall $call, string $fqcn): array
    {
        $method = $call->name instanceof Identifier ? $call->name->toString() : '';
        $position = ['belongsToMany' => 1, 'morphToMany' => 2, 'morphedByMany' => 2][$method] ?? null;
        $table = $position === null ? null : self::appClassIn($call, $fqcn, $position);
        $pivot = $method === 'using' ? self::appClassIn($call, $fqcn) : $table;

        // A class that only gives the name of the table is no pivot.
        return $pivot === null || ($pivot === $table && ! self::isPivot($pivot)) ? [] : [$pivot => true];
    }

    /** Laravel's `Pivot`, or a model with its trait. */
    public static function isPivot(string $class): bool
    {
        return LoadableClass::exists($class) && in_array(AsPivot::class, class_uses_recursive($class), strict: true);
    }

    /** The app class that the call names with `::class` as its first argument, or a later one. */
    private static function appClassIn(MethodCall $call, string $fqcn, int $position = 0): ?string
    {
        $name = self::classNameIn($call, $position);
        $class = match (true) {
            ! $name instanceof Name => null,
            in_array($name->toLowerString(), ['self', 'static'], strict: true) => $fqcn,
            default => AppFiles::resolveName($name),
        };

        return $class !== null && AppNamespace::isInApp($class) ? $class : null;
    }

    /** `self` or `static`, when the call names its related model that way. */
    private static function ownClassIn(MethodCall $call): ?string
    {
        $name = self::classNameIn($call, 0)?->toLowerString();

        return in_array($name, ['self', 'static'], strict: true) ? $name : null;
    }

    private static function classNameIn(MethodCall $call, int $position): ?Name
    {
        $argument = $call->isFirstClassCallable() ? null : ($call->getArgs()[$position]->value ?? null);

        return $argument instanceof ClassConstFetch && $argument->name instanceof Identifier && $argument->name->toString() === 'class' && $argument->class instanceof Name
            ? $argument->class
            : null;
    }
}
