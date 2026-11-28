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
    /**
     * The changed files whose diff adds or removes an `include` or `require` line.
     *
     * @param  array<string, array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>, ...}>  $hunks  file => its hunk
     * @return list<string>
     */
    public static function withChangedIncludes(array $hunks): array
    {
        return array_keys(array_filter(
            $hunks,
            static fn (array $hunk): bool => preg_grep('/\b(?:include|require)(?:_once)?\b/i', array_column([...$hunk['added'], ...$hunk['removed']], 'text')) !== [],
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
