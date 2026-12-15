<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support\Types;

/**
 * Splits a docblock into tags, and a docblock type into its parts. Text only: what a name means is for
 * {@see TypeReader} (the app's own docblocks) and {@see FrameworkReturns} (Laravel's).
 *
 * @internal
 */
final class TypeSyntax
{
    private const string OPENING = '<({[';

    private const string CLOSING = '>)}]';

    /**
     * The text after each `@name` tag, up to the next tag, on one line. `@phpstan-name` and
     * `@psalm-name` count too.
     *
     * @return list<string>
     */
    public static function tags(string $docblock, string $name): array
    {
        if (! str_contains($docblock, $name)) {
            return [];
        }

        $text = (string) preg_replace('#^\s*/?\*+/?|\*/\s*$#m', '', $docblock);

        preg_match_all('/@(?:phpstan-|psalm-)?' . $name . '\s+(.*?)(?=^\s*@|\z)/ms', $text, $matches);

        return array_map(static fn (string $tag): string => trim((string) preg_replace('/\s+/', ' ', $tag)), $matches[1]);
    }

    /** The type a tag's text starts with: everything up to the first space outside brackets. */
    public static function leading(string $text): string
    {
        return self::split($text, ' ')[0] ?? '';
    }

    /**
     * The parts of a type between any of the separator characters, outside brackets.
     *
     * @return list<string>
     */
    public static function split(string $type, string $separators): array
    {
        $parts = [''];
        $depth = 0;

        foreach (str_split($type) as $character) {
            if ($depth === 0 && str_contains($separators, $character)) {
                $parts[] = '';

                continue;
            }

            $depth += str_contains(self::OPENING, $character) ? 1 : 0;
            $depth -= str_contains(self::CLOSING, $character) ? 1 : 0;
            $parts[array_key_last($parts)] .= $character;
        }

        return array_values(array_filter(array_map(trim(...), $parts), static fn (string $part): bool => $part !== ''));
    }

    /**
     * A generic type as its base name and its arguments: `list<Post>` gives `['list', ['Post']]`.
     * A type with no arguments gives an empty list.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function generic(string $type): array
    {
        if (preg_match('/^([\w\\\\-]+)<(.*)>$/s', $type, $match) !== 1) {
            return [$type, []];
        }

        return [$match[1], self::split($match[2], ',')];
    }
}
