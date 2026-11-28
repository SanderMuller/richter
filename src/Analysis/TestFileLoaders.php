<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use PhpToken;

/**
 * The files under `tests/` that start a script, for {@see TestSupportUsers}. A script with top-level
 * code that a test runs in a child process affects only that test, and the test, or a helper it
 * calls, names the script's file to start it. So the files that name it are its users.
 *
 * That holds only when every start names the file. Pest, Composer and PHPUnit load some files for
 * every test, an include by a computed path or a file name built from parts names no file, and a file
 * that is included runs in the test process, where its code reaches every test that runs after it.
 *
 * @internal
 */
final class TestFileLoaders
{
    private const string NAME = '/(?<![\w.-])([\w.-]+\.php)(?!\w)/';

    /** @var array<string, list<string>> file name => the files that name it */
    private array $namedBy = [];

    /** @var array<string, string> file name => the first file that includes it */
    private array $includedBy = [];

    /** The first file that includes a file by a computed path. */
    private ?string $computedInclude = null;

    /** The first file that builds a PHP file name from parts. */
    private ?string $computedName = null;

    /** @var array<string, true> files that Composer or the PHPUnit bootstrap loads for every test */
    private array $loadedForEveryTest = [];

    public function add(string $source, string $file): void
    {
        if (preg_match_all(self::NAME, $source, $named) > 0) {
            foreach (array_unique($named[1]) as $name) {
                $this->namedBy[$name][] = $file;
            }
        }

        if ($this->computedName === null && preg_match('/\.\s*[\'"][\w-]*\.php[\'"]|\{?\$[\w>-]+\}?[\w-]*\.php/', $source) === 1) {
            $this->computedName = $file;
        }

        foreach ($this->includes($source) as $expression) {
            if (preg_match_all(self::NAME, $expression, $included) > 0) {
                foreach ($included[1] as $name) {
                    $this->includedBy[$name] ??= $file;
                }
            }

            // A path under another Laravel directory cannot load a file under `tests/`.
            if ($this->computedInclude === null && str_contains($expression, '$') && preg_match('/^\s*\(?\s*(?:database|app|config|resource|storage|lang)_path\(/', $expression) !== 1) {
                $this->computedInclude = $file;
            }
        }
    }

    /** @param  list<string>  $files  project-relative paths */
    public function loadedForEveryTest(array $files): void
    {
        foreach ($files as $file) {
            $this->loadedForEveryTest[$file] = true;
        }
    }

    /**
     * Why the files that name the file may not be all its users, as a clause that follows its
     * subject, or null when they are.
     */
    public function obstacle(string $file): ?string
    {
        if (isset($this->loadedForEveryTest[$file]) || preg_match('#^tests/(?:Pest\.php$|(?:Helpers|Expectations)(?:\.php$|/))|/Datasets(?:\.php$|/)#', $file) === 1) {
            return 'Pest, Composer or PHPUnit loads it for every test';
        }

        if (isset($this->includedBy[basename($file)])) {
            return "{$this->includedBy[basename($file)]} includes it in the test process";
        }

        return match (true) {
            $this->computedInclude !== null => "{$this->computedInclude} includes a file by a computed path",
            $this->computedName !== null => "{$this->computedName} builds a PHP file name from parts",
            $this->of($file) === [] => 'no file names its path',
            default => null,
        };
    }

    /** @return list<string> the other files that name the file's name */
    public function of(string $file): array
    {
        return array_values(array_diff($this->namedBy[basename($file)] ?? [], [$file]));
    }

    /**
     * The source of the path expression of each `include` and `require`.
     *
     * @return list<string>
     */
    private function includes(string $source): array
    {
        $tokens = PhpToken::tokenize($source);
        $expressions = [];

        foreach ($tokens as $at => $token) {
            if ($token->is([T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE])) {
                $expressions[] = $this->expressionAfter($tokens, $at);
            }
        }

        return $expressions;
    }

    /**
     * The source from the token after the given one to the end of its expression.
     *
     * @param  array<PhpToken>  $tokens
     */
    private function expressionAfter(array $tokens, int $at): string
    {
        $expression = '';
        $depth = 0;

        for ($next = $at + 1; isset($tokens[$next]) && ! $tokens[$next]->is(T_CLOSE_TAG); ++$next) {
            $text = $tokens[$next]->text;

            if ($depth === 0 && in_array($text, [';', ',', ')', ']'], true)) {
                break;
            }

            $depth += match ($text) {
                '(', '[', '{', '${' => 1,
                ')', ']', '}' => -1,
                default => 0,
            };
            $expression .= $text;
        }

        return $expression;
    }
}
