<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use InvalidArgumentException;

/**
 * The project-relative paths a caller limits the diff to. A path keeps itself and everything under it,
 * at a directory boundary: `app` keeps `app/Models/Post.php`, not `apple/Post.php`. It is not a glob.
 * An empty filter keeps every file.
 *
 * @internal
 */
final readonly class ChangedPathFilter
{
    /** @param  list<string>  $paths  project-relative, with no trailing slash; {@see of()} checks them */
    public function __construct(private array $paths = []) {}

    /**
     * @param  list<string>  $paths  project-relative paths
     *
     * @throws InvalidArgumentException when a path is not spelled the way the diff spells an existing file
     *   or directory under the project root: missing, in another case, padded, absolute, or with a `.`,
     *   `..` or empty segment. Such a path keeps no file, so the selection would come out determined and
     *   too small.
     */
    public static function of(array $paths): self
    {
        $checked = [];

        foreach ($paths as $path) {
            $relative = rtrim($path, '/');

            if (array_intersect(explode('/', $relative), ['', '.', '..']) !== [] || ! self::existsAsSpelled($relative)) {
                throw new InvalidArgumentException(sprintf(
                    'Cannot limit the diff to "%s": give a path relative to the project root that names an existing file or directory, such as "app".',
                    $path,
                ));
            }

            $checked[] = $relative;
        }

        return new self($checked);
    }

    /**
     * Each segment is compared with the directory listing, not with `file_exists()`. On a case-insensitive
     * filesystem `file_exists()` accepts `App` for the directory `app`, and the diff paths, which keep
     * their case, would then never match.
     */
    private static function existsAsSpelled(string $relative): bool
    {
        $directory = base_path();

        foreach (explode('/', $relative) as $segment) {
            $entries = is_dir($directory) ? scandir($directory) : false;

            if ($entries === false || ! in_array($segment, $entries, strict: true)) {
                return false;
            }

            $directory .= '/' . $segment;
        }

        return true;
    }

    /**
     * @param  array<string, array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>, oldPath: string, isNew: bool}>  $files  a {@see UnifiedDiffParser::parse()} result
     * @return array<string, array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>, oldPath: string, isNew: bool}>
     */
    public function diff(array $files): array
    {
        return array_filter($files, fn (array $hunk, string $file): bool => $this->keeps($file, $hunk['oldPath']), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * A rename is one change, so it is kept when either of its paths is under the filter. A path that
     * ends in `/` is a directory `git status` names in place of the untracked files in it, so it is
     * kept when a filter path lies inside it too.
     */
    public function keeps(string $file, ?string $oldPath = null): bool
    {
        if ($this->paths === []) {
            return true;
        }

        return array_any(
            [$file, $oldPath ?? $file],
            fn (string $changed): bool => array_any(
                $this->paths,
                static fn (string $path): bool => $changed === $path
                    || str_starts_with($changed, $path . '/')
                    || (str_ends_with($changed, '/') && str_starts_with($path . '/', $changed)),
            ),
        );
    }
}
