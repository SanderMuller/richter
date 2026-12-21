<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

/**
 * The class names that PHP code in a file writes: in `new`, `instanceof`, `::`, `extends`,
 * `implements`, a type declaration or an attribute. A name stays as written, apart from a
 * `namespace\A`, which is made fully qualified. A name that the code declares, imports with `use`,
 * calls as a function or reads as a member does not count, nor does a named argument. Read from
 * tokens, so a name in a comment or a string does not count either.
 *
 * A constant can count as a name. It names no class that a file declares, so it matches nothing.
 * The imports are read apart ({@see imports()}).
 *
 * @internal
 */
final class ClassReferences
{
    private const array NAME_TOKENS = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];

    /** `self` and `parent` name the class that the code is in. The rest are types and values. */
    private const array NO_CLASS = ['self', 'parent', 'true', 'false', 'null', 'int', 'float', 'string', 'bool', 'void', 'never', 'mixed', 'object', 'iterable'];

    /** A name after one of these is declared, or is a member. */
    private const array DECLARES = [T_FUNCTION, T_CONST, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_NAMESPACE, T_GOTO, T_CASE, T_AS, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON];

    /**
     * @param  string  $namespace  the file's namespace with a trailing backslash, or empty
     * @return list<string>
     */
    public static function in(string $source, string $namespace): array
    {
        $tokens = array_values(array_filter(token_get_all($source), static fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $names = [];
        $inUse = false;

        foreach ($tokens as $i => $token) {
            $before = self::kind($tokens[$i - 1] ?? null);

            // An import is read apart, and the `use` of a closure lists variables.
            if (self::kind($token) === T_USE) {
                $inUse = $before !== ')';

                continue;
            }

            // A trait `use` ends at its block, and a grouped import at its `;`.
            if ($inUse) {
                $inUse = $token !== ';' && ($token !== '{' || $before === T_NS_SEPARATOR);

                continue;
            }

            if (is_array($token) && in_array($token[0], self::NAME_TOKENS, true) && ! in_array(strtolower($token[1]), self::NO_CLASS, true) && self::namesAClass($before, self::kind($tokens[$i + 1] ?? null))) {
                $names[] = $token[0] === T_NAME_RELATIVE ? '\\' . $namespace . substr($token[1], strlen('namespace\\')) : $token[1];
            }
        }

        return $names;
    }

    /**
     * The class imports, also several in one statement: `use A, B;` and `use Tests\Support\{A, B};`.
     *
     * @return array<string, string> alias => imported FQCN
     */
    public static function imports(string $source): array
    {
        $imports = [];

        if (preg_match_all('/^use\s+(?!function\s|const\s)([^;]+);/mi', $source, $statements) > 0) {
            foreach ($statements[1] as $statement) {
                [$prefix, $names] = preg_match('/^\\\\?([\w\\\\]*)\{([^}]*)}$/', trim($statement), $group) === 1 ? [$group[1], $group[2]] : ['', $statement];

                foreach (explode(',', $names) as $name) {
                    if (preg_match('/^\\\\?([\w\\\\]+)(?:\s+as\s+(\w+))?$/i', trim($name), $match) === 1) {
                        $segments = explode('\\', $match[1]);
                        $imports[($match[2] ?? '') !== '' ? $match[2] : end($segments)] = $prefix . $match[1];
                    }
                }
            }
        }

        return $imports;
    }

    private static function namesAClass(int|string|null $before, int|string|null $after): bool
    {
        // `$this->handler::run()` calls on a property, not on a class.
        if ($after === T_DOUBLE_COLON) {
            return ! in_array($before, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true);
        }

        // A name before `(` is a function, unless the code builds it or it is an attribute.
        if ($after === '(' && ! in_array($before, [T_NEW, T_ATTRIBUTE], true)) {
            return false;
        }

        return ! in_array($before, self::DECLARES, true) && ! in_array($after, [':', '='], true);
    }

    /** @param  array{0: int, 1: string, 2: int}|string|null  $token */
    private static function kind(array|string|null $token): int|string|null
    {
        return is_array($token) ? $token[0] : $token;
    }
}
