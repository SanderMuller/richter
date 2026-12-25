<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

/**
 * Which test files use one of some names, themselves or through a support file they use. A name is a
 * member, a call such as `->attach`, or the start of a string.
 *
 * A plain name counts wherever the file writes it as a word, except as a variable: a call, a string, a
 * comment. That over-matches, which keeps a test too many. A test that calls a member by a dynamic
 * name (`$post->{$method}()`) counts for every name.
 *
 * The files are read again on the first question: the tests that are asked about, and every support
 * file when one of those tests does not hold a name. When the users of a support file that holds a
 * name cannot be listed, every test counts.
 *
 * @internal
 */
final class MemberMentions
{
    private const string DYNAMIC_CALL = '(?:->|::)\s*(?:\{|\$\w+\s*\()';

    /** @var list<string> files that are no test and that tests run code from: helpers, traits and base classes */
    private array $support = [];

    /** @var array<string, list<string>> class name without its namespace => the runnable files named after it */
    private array $runnable = [];

    /** @var array<string, true> class names without their namespace that a test extends, or imports under another name */
    private array $extended = [];

    /** @var array<string, string|null> file => its source, null when it cannot be read */
    private array $sources = [];

    /** @var array<string, list<string>|null> support file => the tests that use it, null when they cannot be listed */
    private array $usersOf = [];

    public function __construct(private readonly TestSupportUsers $supportUsers, private readonly ?string $projectRoot = null) {}

    public function add(string $source, string $file): void
    {
        // A base class can have the name of a test.
        if (TestReferenceIndex::runnableOnly([$file]) === [] || preg_match('/^\s*abstract\s+(?:\w+\s+)*class\s/m', $source) === 1) {
            $this->support[] = $file;
        } else {
            $this->runnable[basename($file, '.php')][] = $file;
        }

        preg_match_all('/^\s*(?:(?:abstract|final|readonly)\s+)*class\s+\w+\s+extends\s+[\w\\\\]*?(\w+)\b(?!\\\\)|^\s*use\s+[\w\\\\]*?(\w+)\s+as\s/m', $source, $matches);
        $this->extended += array_fill_keys([...$matches[1], ...$matches[2]], true);
    }

    /** Whether tests run code from the file, and the file is no test itself. */
    public function isSupport(string $file): bool
    {
        return in_array($file, $this->support, strict: true);
    }

    /** Whether a test can extend a class of the file or use its trait. */
    public function isInherited(string $file): bool
    {
        return in_array($file, $this->support(), strict: true);
    }

    /** @return list<string> */
    private function support(): array
    {
        return [...$this->support, ...array_merge(...array_values(array_intersect_key($this->runnable, $this->extended)))];
    }

    /**
     * The files of the list that use one of the names.
     *
     * @param  list<string>  $files  runnable tests
     * @param  non-empty-list<string>  $names
     * @param  string|null  $declaring  the support file that declares the names, which says nothing about its users
     * @return list<string>
     */
    public function among(array $files, array $names, ?string $declaring = null): array
    {
        $word = '(?:' . implode('|', array_map($this->pattern(...), $names)) . ')';
        $silent = array_values(array_filter($files, fn (string $file): bool => ! $this->matches($file, "/{$word}|" . self::DYNAMIC_CALL . '/')));

        foreach ($silent === [] ? [] : $this->support() as $support) {
            if ($support !== $declaring && $this->matches($support, "/{$word}/")) {
                $users = $this->usersOfSupport($support);
                $silent = $users === null ? [] : array_diff($silent, $users);
            }
        }

        return array_values(array_diff($files, $silent));
    }

    /** A name can also be a call, such as `->attach`, which a test can write on several lines, or the start of a string, such as `'posts`. */
    private function pattern(string $name): string
    {
        $pattern = str_replace(['\-\>', '\('], ['\s*\-\>\s*', '\(\s*(?:\w+:\s*)?(?:[\w\\\\]*\\\\)?'], preg_quote($name, '/'));

        return (preg_match('/^\w/', $name) === 1 ? '(?<![\w$])' : '') . $pattern . (preg_match('/\w$/', $name) === 1 ? '(?!\w)' : '');
    }

    /** @return list<string>|null */
    private function usersOfSupport(string $support): ?array
    {
        if (! array_key_exists($support, $this->usersOf)) {
            $this->usersOf[$support] = $this->supportUsers->runnableUsersOf([$support]);
        }

        return $this->usersOf[$support];
    }

    /** A file that cannot be read can hold any name. */
    private function matches(string $file, string $pattern): bool
    {
        if (! array_key_exists($file, $this->sources)) {
            $path = $this->projectRoot === null ? $file : "{$this->projectRoot}/{$file}";
            $source = is_file($path) ? file_get_contents($path) : false;
            $this->sources[$file] = $source === false ? null : $source;
        }

        $source = $this->sources[$file];

        return $source === null || preg_match($pattern, $source) !== 0;
    }
}
