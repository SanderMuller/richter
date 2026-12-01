<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

use RuntimeException;

/**
 * @internal
 */
final class SupportedPlatform
{
    /**
     * On Windows the graph and the test index key files by paths with `\`, which match no path git
     * reports, so a selection can miss a test. A caller turns the exception into "not determinable".
     *
     * @throws RuntimeException on Windows
     */
    public static function check(string $directorySeparator = DIRECTORY_SEPARATOR): void
    {
        if ($directorySeparator === '\\') {
            throw new RuntimeException('richter does not support Windows: the selection can miss tests there, so run the full suite');
        }
    }
}
