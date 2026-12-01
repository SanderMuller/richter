<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

/**
 * @internal
 */
final class SupportedPlatform
{
    /**
     * On Windows the graph and the test index key files by paths with `\`, which match no path git
     * reports, so a selection can miss a test. The analysis still runs; only the verdict changes.
     *
     * @return list<string>
     */
    public static function reasons(string $directorySeparator = DIRECTORY_SEPARATOR): array
    {
        return $directorySeparator === '\\'
            ? ['richter does not support Windows: the selection can miss tests there, so run the full suite']
            : [];
    }
}
