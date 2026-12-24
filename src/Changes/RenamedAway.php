<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use Closure;

/**
 * Adds the deletion of each file that the diff renames: Git reports only the new path, so nothing
 * looks at what still names the old one, or at a class, a route file or a migration that is gone.
 *
 * A rename that keeps the kind of the file ({@see LANES}, or a frontend file) gets none. What reads
 * that kind compares the new path with the source at the old one, and a deleted config or support
 * file that nothing names any more would ask for the full suite. The price: a config file or a view
 * that some code still names by its old name is not seen.
 *
 * @internal
 */
final class RenamedAway
{
    private const string LANES = '~^(?:tests/|(?:app|config|routes|database/(?:migrations|factories))/(?=.*\.php$)|resources/views/(?=.*\.blade\.php$))~';

    /**
     * @param  array<string, array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>, oldPath: string, isNew: bool}>  $hunks
     * @param  Closure(string): ?string  $baseSource
     * @param  Closure(string): ?string  $headSource
     * @return array<string, array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>, oldPath: string, isNew: bool}>
     */
    public static function addTo(array $hunks, Closure $baseSource, Closure $headSource, FrontendChanges $frontend): array
    {
        foreach ($hunks as $file => $hunk) {
            $old = $hunk['oldPath'];
            $lane = self::laneOf($old);

            // A copy carries an old path too, and its source still exists at head.
            if ($old === $file || ($lane !== '' && $lane === self::laneOf($file)) || ($frontend->handles($old) && $frontend->handles($file)) || isset($hunks[$old]) || $headSource($old) !== null) {
                continue;
            }

            $lines = explode("\n", rtrim($baseSource($old) ?? '', "\n"));
            $hunks[$old] = [
                'added' => [],
                'removed' => array_map(static fn (int $index, string $text): array => ['line' => $index + 1, 'text' => $text], array_keys($lines), $lines),
                'oldPath' => $old,
                'isNew' => false,
            ];
        }

        return $hunks;
    }

    private static function laneOf(string $file): string
    {
        return preg_match(self::LANES, $file, $match) === 1 ? $match[0] : '';
    }
}
