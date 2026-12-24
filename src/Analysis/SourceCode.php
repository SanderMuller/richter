<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Closure;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Changes\MemberResolver;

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
     * The regex for a string that names a directory with no slash after it, which code goes on to
     * build a path from: `base_path('stubs')`, `->basePath(path: 'stubs')`, `__DIR__ . '/../stubs'`,
     * `base_path() . '/stubs'`, `dirname(__DIR__, 2) . '/stubs'`. The bare word, or `'/stubs'` as a
     * URL, is not enough.
     *
     * @param  string  $above  a regex for a directory that can stand before the name
     */
    public static function directory(string $name, string $above = ''): string
    {
        return "(?:(?:_p|P)ath\\(\\s*(?:(?:path\\s*:\\s*)?['\"]\\/?|\\)\\s*\\.\\s*['\"]\\/)|\\bdirname\\([^;'\"]*\\)\\s*\\.\\s*['\"]\\/|['\"]\\/?(?:\\.\\.?\\/)+){$above}" . preg_quote($name, '/') . "['\"]";
    }

    /**
     * The constants and enum cases whose own declaration passes the test.
     *
     * @param  Closure(self): bool  $test
     * @return list<string>
     */
    public function constantsThat(Closure $test): array
    {
        $lines = explode("\n", $this->code ?? '');
        $constants = array_filter(
            MemberResolver::resolve($this->code ?? '')['members'],
            static fn (array $member): bool => in_array($member['kind'], [MemberChange::KIND_CONSTANT, MemberChange::KIND_ENUM_CASE], true)
                && $test(new self(implode("\n", array_slice($lines, $member['start'] - 1, $member['end'] - $member['start'] + 1)))),
        );

        return array_values(array_unique(array_column($constants, 'name')));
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
        // A quote, an interpolation, a format or a glob character ends the part that is known.
        $longer = "~['\"](?:\\.{0,2}/)*({$name}/[^'\"{\$%*?\\[]*)~";

        if ($top === $path) {
            return $this->matches(["~['\"](?:\\.{0,2}/)*{$name}['\"]~"]);
        }

        return $this->matches(['/' . self::directory($top) . '/'])
            || preg_match_all($longer, $this->code, $found) === false
            || array_any($found[1], static fn (string $named): bool => str_starts_with($path, $named));
    }
}
