<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

/**
 * The class names a PHP file writes in `new A`, `instanceof A` and `A::`, as written, apart from a
 * `namespace\A`, which is made fully qualified. Read from tokens, so a name in a comment or a string
 * does not count.
 *
 * @internal
 */
final class ClassReferences
{
    private const array NAME_TOKENS = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];

    /**
     * @param  string  $namespace  the file's namespace with a trailing backslash, or empty
     * @return list<string>
     */
    public static function in(string $source, string $namespace): array
    {
        $tokens = array_values(array_filter(token_get_all($source), static fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $names = [];

        foreach ($tokens as $i => $token) {
            // `self::` and `parent::` name the class that the code is in.
            if (! is_array($token) || ! in_array($token[0], self::NAME_TOKENS, true) || in_array(strtolower($token[1]), ['self', 'parent'], true)) {
                continue;
            }

            $before = is_array($tokens[$i - 1] ?? null) ? $tokens[$i - 1][0] : null;
            $after = is_array($tokens[$i + 1] ?? null) ? $tokens[$i + 1][0] : null;

            // `$this->handler::run()` calls on a property, not on a class.
            if (in_array($before, [T_NEW, T_INSTANCEOF], true) || ($after === T_DOUBLE_COLON && ! in_array($before, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true))) {
                $names[] = $token[0] === T_NAME_RELATIVE ? '\\' . $namespace . substr($token[1], strlen('namespace\\')) : $token[1];
            }
        }

        return $names;
    }
}
