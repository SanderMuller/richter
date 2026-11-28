<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

/**
 * The files of a project that are loaded for every test with no include in `tests/`: the paths
 * Composer loads, and the `bootstrap` file of each PHPUnit config.
 *
 * @internal
 */
final class LoadedForEveryTest
{
    /** @return list<string> project-relative paths, none without a project root */
    public static function in(?string $projectRoot): array
    {
        if ($projectRoot === null) {
            return [];
        }

        $files = ComposerAutoloadPaths::in($projectRoot);

        foreach (['phpunit.xml', 'phpunit.xml.dist', 'phpunit.dist.xml'] as $config) {
            if (preg_match('/\bbootstrap\s*=\s*"([^"]+)"/', (string) @file_get_contents("{$projectRoot}/{$config}"), $match) === 1) {
                $files[] = preg_replace('#^\./#', '', $match[1]) ?? $match[1];
            }
        }

        return $files;
    }
}
