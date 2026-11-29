<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Closure;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\ClosureUse;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\Closure as ClosureExpr;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Scalar\MagicConst\File;
use PhpParser\Node\Scalar\MagicConst\Line;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Global_;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Static_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\PrettyPrinter\Standard;
use SanderMuller\Richter\Support\AppFiles;

/**
 * Which keys of a changed config file hold a different value: the dotted keys under the file, as
 * `config('plans.limits.basic')` reads them without the file's own name.
 *
 * Only a file that is one `return` of an array with literal string keys is compared, value by
 * value, from the source. Anything else is not known: a statement beside the `return` (a variable,
 * a `use`, an include) can change a value whose source did not change. A list, or an array with
 * keys that are not strings, is one value.
 *
 * @internal
 */
final class ConfigKeyChanges
{
    /** More changed keys than this read as the whole file: the patterns would only grow. */
    private const int MAX_KEYS = 20;

    /** The longest changed key, dots included, that one pattern spells out character by character. */
    private const int MAX_KEY_LENGTH = 120;

    /**
     * A key `config()` reaches by name and this compares: no dot, which it splits on, and not a
     * whole number, which PHP turns into an integer key. A long one makes the pattern too deep.
     */
    private const string KEY = '/^(?!-?[1-9]\d*$|0$)[^.#]{1,60}$/';

    /** The key, in a flat tree, that holds the order of an array's own keys. */
    private const string ORDER = '#';

    /** Functions that change state a later value can read, with no variable to show it. */
    private const array GLOBAL_WRITERS = ['define', 'putenv', 'extract', 'ini_set'];

    /**
     * The changed keys of each changed config file no lane reads. A new file, or one the diff
     * renamed, has no keys to compare with.
     *
     * @param  array<string, string>  $basePaths  a changed file => its path at the base
     * @param  array<string, bool>  $new  a changed file => whether the diff added it
     * @param  Closure(string): ?string  $baseSource
     * @param  Closure(string): ?string  $headSource
     * @return array<string, list<string>|null>
     */
    public static function of(array $basePaths, array $new, Closure $baseSource, Closure $headSource): array
    {
        $keys = [];

        foreach ($basePaths as $file => $basePath) {
            if (str_starts_with($file, 'config/') && str_ends_with($file, '.php')) {
                $keys[$file] = ($new[$file] ?? false) || $basePath !== $file ? null : self::between($baseSource($file), $headSource($file));
            }
        }

        return $keys;
    }

    /**
     * @return list<string>|null the changed keys, an empty list when no value changed, or null when
     *   that is not known
     */
    public static function between(?string $base, ?string $head): ?array
    {
        $before = $base === null ? null : self::read($base);
        $after = $head === null ? null : self::read($head);

        if ($before === null || $after === null || $before['rest'] !== $after['rest']) {
            return null;
        }

        $changed = self::diff($before['values'], $after['values']);

        return $changed === null || count($changed) > self::MAX_KEYS || array_any($changed, static fn (string $key): bool => strlen($key) > self::MAX_KEY_LENGTH) ? null : $changed;
    }

    /**
     * The regex that finds what can read one changed key of the config file `$root`. A string whose
     * fixed start is the key, a key above it or a key under it: `'plans.limits'`, `'plans.limits.'`
     * before a concatenation, `"plans.{$tier}"`. Or the whole file asked for by name through a call,
     * as {@see NamedFileImpact} finds it for a file whose changed keys are not known.
     */
    public static function pattern(string $root, string $key): string
    {
        $file = preg_quote($root, '/');
        $above = '';

        // Each shorter start of the key, as nested optional groups: `(?:l(?:i(?:m)?)?)?`.
        foreach (array_reverse(str_split($key)) as $character) {
            $above = '(?:' . preg_quote($character, '/') . $above . ')?';
        }

        $segments = explode('.', $key);
        $whole = [];

        foreach (array_keys($segments) as $index) {
            $whole[] = preg_quote(implode('.', array_slice($segments, 0, $index + 1)), '/');
        }

        // A whole string ends on a segment: the key, or a key above it. A string the code goes on
        // to build can stop anywhere in it: one that interpolation, a format or a concatenation
        // continues, and one that ends on a separator, as a prefix kept in a variable does.
        return "/['\"]{$file}\.(?:" . implode('|', $whole) . ")['\"]"
            . "|['\"]{$file}\." . preg_quote($key, '/') . '\\.'
            . "|['\"]{$file}\.{$above}(?:[^\w.'\"-]|['\"](?:[\s)]|(?>\/\*.*?\*\/))*\.|['\"]\s*;|(?<=[._-])['\"])"
            . "|(?:\bconfig|(?:->|::)\w+)\s*\(\s*(?:key\s*:\s*)?['\"]{$file}['\"]/i";
    }

    /** @return array{rest: string, values: array<string, string>}|null */
    private static function read(string $source): ?array
    {
        $ast = AppFiles::parse($source);

        if ($ast === null) {
            return null;
        }

        $printer = new Standard();
        $rest = [];

        // A comment changes no value, so none is compared, nor the empty statement one leaves.
        foreach (new NodeFinder()->find($ast, static fn (Node $node): bool => true) as $node) {
            $node->setAttribute('comments', []);
        }

        // `__LINE__` changes when a line above it does, and `__FILE__` leads to the file's own
        // bytes. The printed source shows neither.
        if (new NodeFinder()->findFirst($ast, static fn (Node $node): bool => $node instanceof Line || $node instanceof File) instanceof Node) {
            return null;
        }

        $ast = array_values(array_filter($ast, static fn (Node $statement): bool => ! $statement instanceof Nop));
        $last = array_pop($ast);
        $returned = $last instanceof Return_ ? $last->expr : null;

        // The `return` comes last, so every statement before it runs.
        if (! $returned instanceof Array_ || self::sharesState($returned)) {
            return null;
        }

        foreach ($ast as $statement) {
            $rest[] = $printer->prettyPrint([$statement]);
        }

        $values = [];

        if (! self::isAddressable($returned) || ! self::flatten($returned, '', $printer, $values)) {
            return null;
        }

        return ['rest' => implode("\n", $rest), 'values' => $values];
    }

    /**
     * Whether one value can change state that another value reads, which a value-by-value
     * comparison does not see: an assignment or an increment, a variable handed to code that can
     * write it, a closure that captures one, or a global write with no variable at all.
     */
    private static function sharesState(Array_ $returned): bool
    {
        new NodeTraverser(new ParentConnectingVisitor())->traverse([$returned]);

        return new NodeFinder()->findFirst($returned, static fn (Node $node): bool => $node instanceof Assign || $node instanceof AssignOp || $node instanceof AssignRef
            || $node instanceof PreInc || $node instanceof PreDec || $node instanceof PostInc || $node instanceof PostDec
            || $node instanceof ClosureUse || $node instanceof Global_ || $node instanceof Static_
            || ($node instanceof FuncCall && $node->name instanceof Name && in_array($node->name->toLowerString(), self::GLOBAL_WRITERS, true))
            || ($node instanceof Variable && self::isHandedOn($node, $returned))) instanceof Node;
    }

    /**
     * Whether a variable from outside the array reaches code that can write it: a call argument,
     * which can take it by reference or change the object it holds, the object of a method call,
     * or a callable. A closure's body has its own variables; an arrow function's parameters are
     * its own.
     */
    private static function isHandedOn(Variable $variable, Array_ $returned): bool
    {
        $handedOn = false;

        for ($child = $variable, $parent = $variable->getAttribute('parent'); $parent instanceof Node && $child !== $returned; $child = $parent, $parent = $parent->getAttribute('parent')) {
            if ($parent instanceof ClosureExpr || ($parent instanceof ArrowFunction && is_string($variable->name) && array_any($parent->params, static fn (Param $param): bool => $param->var instanceof Variable && $param->var->name === $variable->name))) {
                return false;
            }

            $handedOn = $handedOn || $parent instanceof Arg
                || (($parent instanceof MethodCall || $parent instanceof NullsafeMethodCall) && $parent->var === $child)
                || ($parent instanceof FuncCall && $parent->name === $child)
                || ($parent instanceof StaticCall && $parent->class === $child);
        }

        return $handedOn;
    }

    /** Whether every item has a literal string key: a list, or a spread, is one value. */
    private static function isKeyed(Array_ $array): bool
    {
        return $array->items !== [] && array_all($array->items, static fn (ArrayItem $item): bool => $item->key instanceof String_);
    }

    /**
     * Whether `config()` reaches each item by its own dotted key. A key with a dot in it is not
     * reached that way, so an array that holds one is one value.
     */
    private static function isAddressable(Array_ $array): bool
    {
        return self::isKeyed($array) && array_all($array->items, static fn (ArrayItem $item): bool => $item->key instanceof String_ && preg_match(self::KEY, $item->key->value) === 1);
    }

    /**
     * Adds the array's values to `$values` as dotted key => printed value, and the order of its keys
     * under `<key>#`. False when the keys cannot be read: a string key beside an unkeyed item or a
     * spread, or a repeated key.
     *
     * @param  array<string, string>  $values
     */
    private static function flatten(Array_ $array, string $prefix, Standard $printer, array &$values): bool
    {
        $keys = [];

        foreach ($array->items as $item) {
            $key = $item->key instanceof String_ ? $item->key->value : '';

            if ($item->unpack || in_array($key, $keys, true)) {
                return false;
            }

            $keys[] = $key;
            $value = $item->value;

            if (! $value instanceof Array_ || ! self::isAddressable($value)) {
                // A string key beside an unkeyed item or a spread is a key this cannot place.
                if ($value instanceof Array_ && ! self::isKeyed($value) && array_any($value->items, static fn (ArrayItem $inner): bool => $inner->key instanceof String_)) {
                    return false;
                }

                $values[$prefix . $key] = $printer->prettyPrintExpr($value);
            } elseif (! self::flatten($value, "{$prefix}{$key}.", $printer, $values)) {
                return false;
            }
        }

        $values[$prefix . self::ORDER] = implode("\0", $keys);

        return true;
    }

    /**
     * The dotted keys whose value differs. An array whose shared keys stand in another order changed
     * too: code that iterates it sees the new order. Null when that array is the file itself, which
     * only a read of the whole file sees.
     *
     * @param  array<string, string>  $before
     * @param  array<string, string>  $after
     * @return list<string>|null
     */
    private static function diff(array $before, array $after): ?array
    {
        $changed = [];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;

            if (! str_ends_with($key, self::ORDER)) {
                if ($old !== $new) {
                    $changed[] = $key;
                }

                continue;
            }

            $oldKeys = explode("\0", $old ?? '');
            $newKeys = explode("\0", $new ?? '');

            if (array_values(array_intersect($oldKeys, $newKeys)) !== array_values(array_intersect($newKeys, $oldKeys))) {
                if ($key === self::ORDER) {
                    return null;
                }

                $changed[] = rtrim(substr($key, 0, -1), '.');
            }
        }

        $changed = array_values(array_unique($changed));
        sort($changed);

        return $changed;
    }
}
