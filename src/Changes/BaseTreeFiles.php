<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use SanderMuller\Richter\Support\GitProjectPaths;

/**
 * Reads many files of one commit in one `git cat-file` process, where `git show` starts a process per file.
 *
 * @internal
 */
final class BaseTreeFiles
{
    /**
     * The files that the commit has, by the path that was asked for. Null when one call cannot answer for
     * every path: the caller then reads them one by one.
     *
     * @param  list<string>  $files  relative to `base_path()`
     * @return array<string, string>|null
     */
    public static function read(string $commit, array $files, string $prefix): ?array
    {
        if ($files === []) {
            return [];
        }

        $objects = array_map(static fn (string $file): string => "{$commit}:" . GitProjectPaths::objectPath($prefix, $file), $files);

        // An empty commit makes git read the index. git reads one object a line, so a path with a line break
        // would shift every answer after it.
        if ($commit === '' || array_any($objects, static fn (string $object): bool => str_contains($object, "\n"))) {
            return null;
        }

        try {
            $batch = Process::path(base_path())->input(implode("\n", $objects) . "\n")->run(['git', 'cat-file', '--batch']);
        } catch (ProcessTimedOutException) {
            // A partial clone downloads each missing file, and one by one each file has its own time limit.
            return null;
        }

        return $batch->successful() ? self::parse($batch->output(), $files) : null;
    }

    /**
     * Each answer is `<id> <type> <size>`, a line break, the content and a line break, or `<object> missing`.
     *
     * @param  list<string>  $files
     * @return array<string, string>|null
     */
    private static function parse(string $output, array $files): ?array
    {
        $contents = [];
        $offset = 0;

        foreach ($files as $file) {
            $end = strpos($output, "\n", $offset);

            if ($end === false) {
                return null;
            }

            $header = substr($output, $offset, $end - $offset);
            $offset = $end + 1;

            if (str_ends_with($header, ' missing')) {
                continue;
            }

            if (preg_match('/^[0-9a-f]+ (\w+) (\d+)$/', $header, $match) !== 1 || substr($output, $offset + (int) $match[2], 1) !== "\n") {
                return null;
            }

            if ($match[1] === 'blob') {
                $contents[$file] = substr($output, $offset, (int) $match[2]);
            }

            $offset += (int) $match[2] + 1;
        }

        return $offset === strlen($output) ? $contents : null;
    }
}
