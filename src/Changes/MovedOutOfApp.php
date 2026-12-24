<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use Closure;

/**
 * An app class that the diff moves out of `app/`. Git reports only the new path, which no lane may
 * read, so the old path is added as the deletion it is: what named the class loses it, and a service
 * provider stops running.
 *
 * @internal
 */
final class MovedOutOfApp
{
    /**
     * @param  array<string, array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>, oldPath: string, isNew: bool}>  $hunks
     * @param  Closure(string): ?string  $baseSource
     * @param  Closure(string): ?string  $headSource
     * @return array<string, array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>, oldPath: string, isNew: bool}>
     */
    public static function addTo(array $hunks, Closure $baseSource, Closure $headSource): array
    {
        foreach ($hunks as $file => $hunk) {
            $old = $hunk['oldPath'];

            // A copy carries an old path too, and its source still exists at head.
            if ($old === $file || self::isAppClass($file) || ! self::isAppClass($old) || isset($hunks[$old]) || $headSource($old) !== null) {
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

    private static function isAppClass(string $file): bool
    {
        return str_starts_with($file, 'app/') && str_ends_with($file, '.php');
    }
}
