<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Support\AppFiles;

/**
 * Recognises a new accessor or mutator that replaces a value the model already has. `$post->title` was
 * the column, and with `title(): Attribute` every read of it runs the accessor. An accessor over a new
 * name, such as `fullName()` over two columns, has no reader at base, so it stays additive. Counting it
 * would select each test that loads the model.
 *
 * It replaces a value when it uses the stored value it gets, when it sets one, when its own body, the base
 * source of the model or a migration names the attribute, or when a migration can add a column of that
 * name without naming it, such as `created_at`.
 *
 * @internal
 */
final class ReplacingAccessor
{
    /** The columns of `id()`, `timestamps()`, `softDeletes()`, `rememberToken()`, `foreignIdFor()`, `uuid()` and others, and the ID of `morphs()`. */
    private const string IMPLICIT_COLUMNS = '/^(?:id|uuid|ulid|ip_address|mac_address|remember_token|(?:created|updated|deleted)_at|\w+_id)$/';

    public static function isOne(string $name, ClassLike $owner, string $baseSrc): bool
    {
        $method = $owner->getMethod($name);
        $attribute = $method instanceof ClassMethod ? self::attributeOf($method) : null;

        if ($attribute === null || (! $owner instanceof Trait_ && ! DeclaringClass::buildsOn($owner, [Model::class]))) {
            return false;
        }

        return preg_match('/^set\w+Attribute$/', $name) === 1
            || self::usesStoredValue($method)
            || self::namesIt($attribute, $method)
            || preg_match(self::IMPLICIT_COLUMNS, $attribute) === 1
            || preg_match('/(?<!\w)' . preg_quote($attribute, '/') . '(?!\w)/', $baseSrc) === 1
            || self::isInAMigration($attribute);
    }

    /** The attribute the method gives, or null for a method that is no accessor or mutator. */
    private static function attributeOf(ClassMethod $method): ?string
    {
        $name = $method->name->toString();

        if (preg_match('/^[gs]et(\w+)Attribute$/', $name, $match) === 1) {
            return Str::snake($match[1]);
        }

        $type = $method->returnType instanceof NullableType ? $method->returnType->type : $method->returnType;

        return $type instanceof Name && AppFiles::resolveName($type) === Attribute::class ? Str::snake($name) : null;
    }

    /**
     * Whether the accessor works with the value that the model holds, or takes over a write of it. In an
     * `Attribute` that is a `set` function, or a `get` function that uses its first parameter. A function
     * that the call does not show counts, since nothing then says what it reads.
     */
    private static function usesStoredValue(ClassMethod $method): bool
    {
        if (preg_match('/^get\w+Attribute$/', $method->name->toString()) === 1) {
            return self::usesFirst($method->params, $method->stmts ?? []);
        }

        $builds = static fn (Node $node): bool => ($node instanceof StaticCall || $node instanceof New_) && $node->class instanceof Name && AppFiles::resolveName($node->class) === Attribute::class;

        foreach (new NodeFinder()->find($method->stmts ?? [], $builds) as $built) {
            /** @var StaticCall|New_ $built */
            if ($built->isFirstClassCallable()) {
                return true;
            }

            $setsOnly = $built instanceof StaticCall && $built->name instanceof Identifier && $built->name->toString() === 'set';

            foreach ($built->getArgs() as $position => $argument) {
                $function = $argument->value;

                if ($setsOnly || $argument->name?->toString() === 'set' || ($argument->name === null && $position === 1) || $argument->unpack) {
                    return true;
                }

                if ($function instanceof ConstFetch) {
                    continue;
                }

                if (! $function instanceof Closure && ! $function instanceof ArrowFunction || self::usesFirst($function->params, $function->getStmts())) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<Param>  $parameters
     * @param  array<Node>  $body
     */
    private static function usesFirst(array $parameters, array $body): bool
    {
        $first = ($parameters[0] ?? null)?->var;

        return $first instanceof Variable && new NodeFinder()->findFirst($body, static fn (Node $node): bool => $node instanceof Variable && $node->name === $first->name) instanceof Node;
    }

    /** Whether the accessor reads the attribute by name, as in `$this->attributes['title']`. */
    private static function namesIt(string $attribute, ClassMethod $method): bool
    {
        return new NodeFinder()->findFirst($method->stmts ?? [], static fn (Node $node): bool => $node instanceof String_ && $node->value === $attribute) instanceof Node;
    }

    /** Whether a migration or a schema dump has the name as a string, or has the `morphs('subject')` that adds `subject_type`. */
    private static function isInAMigration(string $attribute): bool
    {
        $pattern = '/([\'"`])' . preg_quote($attribute, '/') . '\1|morphs\(\s*(?:name:\s*)?[\'"]' . preg_quote(Str::beforeLast($attribute, '_type'), '/') . '[\'"]/i';
        $files = array_map(glob(...), [base_path('database/migrations/*.php'), base_path('database/schema/*.sql')]);

        return array_any(array_merge(...array_filter($files, is_array(...))), static fn (string $file): bool => preg_match($pattern, (string) file_get_contents($file)) === 1);
    }
}
