<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

/**
 * Which files an include reaches, and which changed files changed an include line. An include can
 * make another file's functions available to code that never loads that file itself.
 *
 * @internal
 */
final class IncludedFiles
{
    /** An include keyword. */
    public const string KEYWORD = '/\b(?:include|require)(?:_once)?\b/i';

    /**
     * A line that can be part of an include: the keyword, or a PHP file name in quotes, which is
     * the line a multi-line `require_once` changes when only its path changes.
     */
    private const string LINE = '/\b(?:include|require)(?:_once)?\b|\.php[\'"]/i';

    /**
     * The changed files whose diff adds or removes a line that can be part of an include.
     *
     * @param  array<string, array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>, ...}>  $hunks  file => its hunk
     * @return list<string>
     */
    public static function withChangedIncludes(array $hunks): array
    {
        return array_keys(array_filter(
            $hunks,
            static fn (array $hunk): bool => preg_grep(self::LINE, array_column([...$hunk['added'], ...$hunk['removed']], 'text')) !== [],
        ));
    }

    /**
     * The changed files whose diff removes a line that can be part of an include. What the removed
     * include loaded is in the base revision only, and a test that used it is not found from the
     * file as it is now.
     *
     * @param  array<string, array{removed: list<array{line: int, text: string}>, ...}>  $hunks  file => its hunk
     * @return list<string>
     */
    public static function withRemovedIncludes(array $hunks): array
    {
        return array_keys(array_filter(
            $hunks,
            static fn (array $hunk): bool => preg_grep(self::LINE, array_column($hunk['removed'], 'text')) !== [],
        ));
    }

    /**
     * The files the given ones include, directly or through another include.
     *
     * @param  array<string, list<string>>  $includesOf  file => the files it includes
     * @param  list<string>  $files
     * @return list<string>
     */
    public static function reachedFrom(array $includesOf, array $files): array
    {
        $found = [];
        $pending = $files;

        while ($pending !== []) {
            foreach ($includesOf[array_shift($pending)] ?? [] as $included) {
                if (! isset($found[$included]) && ! in_array($included, $files, true)) {
                    $found[$included] = true;
                    $pending[] = $included;
                }
            }
        }

        return array_keys($found);
    }
}
