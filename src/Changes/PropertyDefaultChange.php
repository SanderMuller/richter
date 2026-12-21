<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use BackedEnum;
use Closure;
use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\PropertyItem;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\AppNamespace;
use Throwable;
use UnitEnum;

/**
 * A changed property default, read as a value on each side of the diff. A change that only spells
 * the same value another way does not change what the property holds: an enum case renamed together
 * with every reference to it, or a column name now written as a constant.
 *
 * Each side is evaluated from its own source. A constant or an enum case of an app class is read
 * from that class's file on the same side, because the diff can rename or change it. A class outside
 * the app is read by reflection. Anything that does not evaluate leaves the change as it was.
 *
 * @internal
 */
final readonly class PropertyDefaultChange
{
    /** The default holds the same value on both sides. */
    public const string SAME_VALUE = 'same-value';

    /** A model's `$attributes` only gained defaults for fields that this diff adds to `$fillable` or `$casts`. */
    public const string NEW_FIELD_DEFAULTS = 'new-field-defaults';

    /** Marks a value as an enum case, which no string in an application spells. */
    private const string CASE_MARKER = "\0case\0";

    private const string NO_DEFAULT = "\0none\0";

    private const int MAX_DEPTH = 8;

    /** @param  Closure(string, bool): ?string  $classSource  an app class's source on the base side (true) or the head side (false) */
    private function __construct(private Closure $classSource, private bool $base) {}

    /**
     * The changed members with each modified property read as a value: a property that keeps its
     * value is dropped, and a model's new field defaults read as added.
     *
     * @param  list<MemberChange>  $members
     * @param  (Closure(string, bool): ?string)|null  $classSource  another app class's source on the base side (true) or the head side (false)
     * @return list<MemberChange>
     */
    public static function refine(array $members, string $fqcn, string $headSrc, ?string $baseSrc, ?Closure $classSource): array
    {
        if ($baseSrc === null) {
            return $members;
        }

        $classSource ??= static fn (string $class, bool $base): ?string => null;
        $refined = [];

        foreach ($members as $member) {
            $default = $member->kind === MemberChange::KIND_PROPERTY && $member->change === MemberChange::CHANGE_MODIFIED
                ? self::classify($fqcn, $member->name, $headSrc, $baseSrc, $classSource)
                : null;

            if ($default !== self::SAME_VALUE) {
                $refined[] = $default === self::NEW_FIELD_DEFAULTS
                    ? new MemberChange($member->name, $member->kind, MemberChange::CHANGE_ADDED, $member->resolvable)
                    : $member;
            }
        }

        return $refined;
    }

    /** @param  Closure(string, bool): ?string  $classSource  an app class's source on the base side (true) or the head side (false) */
    public static function classify(string $fqcn, string $property, string $headSrc, string $baseSrc, Closure $classSource): ?string
    {
        $head = self::declaration($headSrc, $property);
        $base = self::declaration($baseSrc, $property);

        if ($head === null || $base === null || $head['skeleton'] !== $base['skeleton']) {
            return null;
        }

        // The changed class reads from the sources the caller already holds.
        $sources = static fn (string $class, bool $onBase): ?string => match (true) {
            $onBase && $class === $base['class'] => $baseSrc,
            ! $onBase && $class === $head['class'] => $headSrc,
            default => $classSource($class, $onBase),
        };

        try {
            $headValue = new self($sources, base: false)->evaluate($head['default'], $head['class']);
            $baseValue = new self($sources, base: true)->evaluate($base['default'], $base['class']);
        } catch (ConstExprEvaluationException) {
            return null;
        }

        if ($headValue === $baseValue) {
            return self::SAME_VALUE;
        }

        return $property === 'attributes'
            && is_array($headValue)
            && is_array($baseValue)
            && self::addsOnlyNewFieldDefaults($headValue, $baseValue, $headSrc, $baseSrc)
            && ModelBehaviourProperty::isModel($headSrc, $fqcn)
            ? self::NEW_FIELD_DEFAULTS
            : null;
    }

    /**
     * Every base default is still there with the same value, and every added key is a field that this
     * diff adds to `$fillable` or `$casts`. Code that existed before knows no such field.
     *
     * @param  array<mixed>  $head
     * @param  array<mixed>  $base
     */
    private static function addsOnlyNewFieldDefaults(array $head, array $base, string $headSrc, string $baseSrc): bool
    {
        if (array_any($base, static fn (mixed $value, int|string $key): bool => ! array_key_exists($key, $head) || $head[$key] !== $value)) {
            return false;
        }

        $added = array_map(strval(...), array_keys(array_diff_key($head, $base)));

        return $added !== [] && array_diff($added, EloquentConfig::addedNames($headSrc, $baseSrc)) === [];
    }

    /**
     * The one class in the source that declares the property, its default, and the rest of the
     * declaration without comments.
     *
     * @return array{class: string, default: Expr|null, skeleton: string}|null
     */
    private static function declaration(string $source, string $property): ?array
    {
        $found = [];

        /** @var ClassLike $class */
        foreach (new NodeFinder()->findInstanceOf(AppFiles::parseResolved($source) ?? [], ClassLike::class) as $class) {
            foreach ($class->getProperties() as $statement) {
                foreach ($statement->props as $item) {
                    if ($item->name->toString() === $property && $class->namespacedName instanceof Name) {
                        $found[] = ['class' => $class->namespacedName->toString(), 'default' => $item->default, 'skeleton' => self::skeleton($statement, $item)];
                    }
                }
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    private static function skeleton(Property $statement, PropertyItem $item): string
    {
        return new Standard()->prettyPrint([new Property($statement->flags, [new PropertyItem($item->name)], [], $statement->type, $statement->attrGroups, $statement->hooks)]);
    }

    /** @throws ConstExprEvaluationException */
    private function evaluate(?Expr $expression, string $class, int $depth = 0): mixed
    {
        if (! $expression instanceof Expr) {
            return self::NO_DEFAULT;
        }

        if ($depth > self::MAX_DEPTH) {
            throw new ConstExprEvaluationException('The constant chain is too deep');
        }

        return new ConstExprEvaluator(fn (Expr $expr): mixed => $this->fallback($expr, $class, $depth))->evaluateSilently($expression);
    }

    /** @throws ConstExprEvaluationException */
    private function fallback(Expr $expression, string $class, int $depth): mixed
    {
        if ($expression instanceof ClassConstFetch) {
            [$target, $name] = $this->target($expression, $class);

            return $name === 'class' ? $target : $this->constantOf($target, $name, $depth);
        }

        // `Status::Draft->value` or `->name`: a constant expression can read these off an enum case.
        if ($expression instanceof PropertyFetch && $expression->var instanceof ClassConstFetch && $expression->name instanceof Identifier) {
            [$target, $name] = $this->target($expression->var, $class);

            return $this->caseProperty($target, $name, $expression->name->toString(), $depth);
        }

        throw new ConstExprEvaluationException("Expression of type {$expression->getType()} cannot be evaluated");
    }

    /**
     * The class and the constant name a fetch names.
     *
     * @return array{string, string}
     *
     * @throws ConstExprEvaluationException
     */
    private function target(ClassConstFetch $fetch, string $class): array
    {
        if (! $fetch->class instanceof Name || ! $fetch->name instanceof Identifier) {
            throw new ConstExprEvaluationException('A dynamic class constant cannot be evaluated');
        }

        $target = match ($fetch->class->toLowerString()) {
            'self', 'static' => $class,
            'parent' => $this->parentOf($class),
            default => AppFiles::resolveName($fetch->class),
        };

        return [$target, $fetch->name->toString()];
    }

    /** @throws ConstExprEvaluationException */
    private function constantOf(string $class, string $name, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new ConstExprEvaluationException('The ancestor chain is too deep');
        }

        if (! AppNamespace::isInApp($class)) {
            $value = $this->reflected($class, $name);

            return $value instanceof UnitEnum ? self::CASE_MARKER . $value::class . '::' . $value->name : $value;
        }

        $declaration = $this->classLike($class);

        foreach ($declaration->stmts as $statement) {
            if ($statement instanceof EnumCase && $statement->name->toString() === $name) {
                return self::CASE_MARKER . $class . '::' . $name;
            }

            if ($statement instanceof ClassConst) {
                foreach ($statement->consts as $constant) {
                    if ($constant->name->toString() === $name) {
                        return $this->evaluate($constant->value, $class, $depth + 1);
                    }
                }
            }
        }

        foreach ($this->ancestors($declaration) as $ancestor) {
            try {
                return $this->constantOf($ancestor, $name, $depth + 1);
            } catch (ConstExprEvaluationException) {
                continue;
            }
        }

        throw new ConstExprEvaluationException("{$class}::{$name} is not declared");
    }

    /** @throws ConstExprEvaluationException */
    private function caseProperty(string $enum, string $case, string $property, int $depth): mixed
    {
        if (! AppNamespace::isInApp($enum)) {
            $value = $this->reflected($enum, $case);

            return match (true) {
                $property === 'name' && $value instanceof UnitEnum => $value->name,
                $property === 'value' && $value instanceof BackedEnum => $value->value,
                default => throw new ConstExprEvaluationException("{$enum}::{$case} has no {$property}"),
            };
        }

        foreach ($this->classLike($enum)->stmts as $statement) {
            if ($statement instanceof EnumCase && $statement->name->toString() === $case) {
                return match (true) {
                    $property === 'name' => $case,
                    $property === 'value' && $statement->expr instanceof Expr => $this->evaluate($statement->expr, $enum, $depth + 1),
                    default => throw new ConstExprEvaluationException("{$enum}::{$case} has no {$property}"),
                };
            }
        }

        throw new ConstExprEvaluationException("{$enum}::{$case} is not a case");
    }

    /** @throws ConstExprEvaluationException */
    private function reflected(string $class, string $name): mixed
    {
        try {
            if (defined("{$class}::{$name}")) {
                return constant("{$class}::{$name}");
            }
        } catch (Throwable $throwable) {
            throw new ConstExprEvaluationException("{$class}::{$name} does not load", 0, $throwable);
        }

        throw new ConstExprEvaluationException("{$class}::{$name} is not defined");
    }

    /** @throws ConstExprEvaluationException */
    private function parentOf(string $class): string
    {
        $declaration = $this->classLike($class);

        return $declaration instanceof Class_ && $declaration->extends instanceof Name
            ? AppFiles::resolveName($declaration->extends)
            : throw new ConstExprEvaluationException("{$class} has no parent");
    }

    /** @throws ConstExprEvaluationException */
    private function classLike(string $class): ClassLike
    {
        $source = ($this->classSource)($class, $this->base);

        /** @var ClassLike $declaration */
        foreach (new NodeFinder()->findInstanceOf(AppFiles::parseResolved($source ?? '') ?? [], ClassLike::class) as $declaration) {
            if ($declaration->namespacedName?->toString() === $class) {
                return $declaration;
            }
        }

        throw new ConstExprEvaluationException("{$class} is not declared on this side");
    }

    /**
     * The parent, interfaces and traits a class-like takes constants from.
     *
     * @return list<string>
     */
    private function ancestors(ClassLike $declaration): array
    {
        $names = match (true) {
            $declaration instanceof Class_ => [...($declaration->extends instanceof Name ? [$declaration->extends] : []), ...$declaration->implements],
            $declaration instanceof Interface_ => $declaration->extends,
            $declaration instanceof Enum_ => $declaration->implements,
            default => [],
        };

        foreach ($declaration->stmts as $statement) {
            if ($statement instanceof TraitUse) {
                $names = [...$names, ...$statement->traits];
            }
        }

        return array_values(array_map(AppFiles::resolveName(...), $names));
    }
}
