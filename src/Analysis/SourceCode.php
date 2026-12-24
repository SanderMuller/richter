<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

/**
 * What one file's PHP names once its line and block comments are blanked out. A docblock is kept,
 * because code can read it through reflection, and so is text outside PHP tags, such as a Blade
 * comment in a view.
 *
 * @internal
 */
final readonly class SourceCode
{
    /** @param  string|null  $code  null when the file cannot be read, which proves nothing */
    private function __construct(private ?string $code) {}

    public static function of(string $path): self
    {
        $source = is_file($path) ? file_get_contents($path) : false;

        if ($source === false) {
            return new self(null);
        }

        $code = '';

        foreach (token_get_all($source) as $token) {
            $code .= match (true) {
                ! is_array($token) => $token,
                $token[0] === T_COMMENT => ' ',
                default => $token[1],
            };
        }

        return new self($code);
    }

    /**
     * Whether a pattern matches. A failed match counts, because it is no proof that nothing is named.
     *
     * @param  list<string>  $patterns
     */
    public function matches(array $patterns): bool
    {
        return $this->code === null || array_any($patterns, fn (string $pattern): bool => preg_match($pattern, $this->code) !== 0);
    }

    /**
     * Whether a string leads to this one file: its path, the start of it (`'stubs/' . $name`), or a
     * directory above it. A path to another file of the same directory does not. The path starts
     * where a string does, after any `/`, `./` or `../`.
     */
    public function namesPath(string $path): bool
    {
        if ($this->code === null) {
            return true;
        }

        $top = explode('/', $path)[0];
        $name = preg_quote($top, '~');
        $bare = "~(?:_path\\(\\s*['\"]|['\"](?:\\.{0,2}/)+){$name}['\"]~";
        $longer = "~['\"](?:\\.{0,2}/)*({$name}/[^'\"{\$%*?\\[]*)~";

        if ($top === $path) {
            return $this->matches(["~['\"](?:\\.{0,2}/)*{$name}['\"]~"]);
        }

        // The backtick, a format or an interpolation ends the part that is known.
        return $this->matches([$bare])
            || preg_match_all($longer, $this->code, $found) === false
            || array_any($found[1], static fn (string $named): bool => str_starts_with($path, $named));
    }
}
