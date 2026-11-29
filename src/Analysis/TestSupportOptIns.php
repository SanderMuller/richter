<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use SanderMuller\Richter\Support\RichterConfig;

/**
 * Support files under `tests/` with top-level code whose users the project states.
 *
 * - `richter.tests.subprocess_scripts`: scripts a test starts as a separate PHP process. A script
 *   runs only when a file starts it, so the files that start it are its users, whatever top-level
 *   code it runs. A starter is found by the script's file name: any file under `tests/` that names
 *   it counts, a comment included.
 * - `richter.tests.harmless_top_level_paths`: files whose top-level code reaches only the files that
 *   load them or use what they declare, so that code is read as a declaration.
 *
 * @internal
 */
final class TestSupportOptIns
{
    /** The PHP file names {@see add()} finds in a source. */
    private const string FILE_NAMES = '/[\w.-]+\.php\b/';

    /** A whole file name of that form. */
    private const string FILE_NAME = '/^[\w.-]+\.php$/';

    /** @var array<string, list<string>> a PHP file name => the files that name it */
    private array $namedIn = [];

    /**
     * @param  list<string>  $subprocessScripts  globs, relative to the project root
     * @param  list<string>  $harmlessTopLevel  globs, relative to the project root
     */
    public function __construct(private readonly array $subprocessScripts = [], private readonly array $harmlessTopLevel = []) {}

    /** The configured lists, or none where no application config is bound: `fromTests()` on a missing directory. */
    public static function fromConfig(): self
    {
        return app()->bound('config') ? new self(RichterConfig::subprocessScripts(), RichterConfig::harmlessTopLevelPaths()) : new self();
    }

    public function add(string $source, string $file): void
    {
        if (($this->subprocessScripts === [] && $this->harmlessTopLevel === []) || preg_match_all(self::FILE_NAMES, $source, $names) === 0) {
            return;
        }

        foreach (array_unique($names[0]) as $name) {
            $this->namedIn[$name][] = $file;
        }
    }

    /**
     * Whether the file is listed as harmless. A file Pest loads by itself, with no include to
     * find, never is: its code runs for every test.
     */
    public function isHarmless(string $file): bool
    {
        return $this->matches($this->harmlessTopLevel, $file) && ! IncludedFiles::pestLoads($file);
    }

    /**
     * The files that name a listed harmless file, other than the file itself: a test can load it
     * through a path the include scan cannot read, so any file that names it counts as a loader.
     *
     * @return list<string>
     */
    public function loadersOf(string $file): array
    {
        return $this->isHarmless($file) ? array_values(array_diff($this->namedIn[basename($file)] ?? [], [$file])) : [];
    }

    public function isSubprocessScript(string $file): bool
    {
        return $this->matches($this->subprocessScripts, $file);
    }

    /**
     * Whether an entry names the script by its exact path, not through a wildcard. A script listed
     * this way that no file names is one no test starts: a wildcard entry can match a script whose
     * starter builds its name at runtime. A file name the name scan in {@see add()} cannot read,
     * such as one with a space, never counts.
     */
    public function listsScriptByPath(string $file): bool
    {
        return in_array($file, $this->subprocessScripts, strict: true) && preg_match(self::FILE_NAME, basename($file)) === 1;
    }

    /** Whether the file is a script an entry lists by its path and that no file starts: it runs in no test. */
    public function isUnstartedScript(string $file): bool
    {
        return $this->listsScriptByPath($file) && $this->startersOf($file) === [];
    }

    /**
     * The files that name a listed script, other than the script itself.
     *
     * @return list<string>
     */
    public function startersOf(string $file): array
    {
        return $this->isSubprocessScript($file) ? array_values(array_diff($this->namedIn[basename($file)] ?? [], [$file])) : [];
    }

    /**
     * A listed file's top-level code read as a declaration: it runs no code on load, and a
     * `define()` with a literal upper-case name declares a constant. Any other file as it is, and
     * so is a listed file with a constant whose readers the upper-case word scan cannot find: one
     * with another name, or a `define()` with a name that is not a literal.
     *
     * @param  array{functions: list<string>, constants: list<string>, includes: list<string>, plainIncludes: list<string>, runsCode: bool, untracked: bool}  $helper  {@see TestHelperFile::read()}
     * @return array{functions: list<string>, constants: list<string>, includes: list<string>, plainIncludes: list<string>, runsCode: bool, untracked: bool}
     */
    public function asDeclared(array $helper, string $source, string $file): array
    {
        // A file that binds a support class to a directory through Pest, `uses(...)->in('Feature')`,
        // reaches tests it never names.
        if (! $helper['runsCode'] || ! $this->isHarmless($file) || preg_match('/->\s*in\s*\(/', $source) === 1) {
            return $helper;
        }

        // The whole first argument must be one string literal: `define('A' . '_B', 1)` names `A_B`.
        $defines = preg_match_all('/\bdefine\s*\(/i', $source);
        preg_match_all('/\bdefine\s*\(\s*([\'"])(\w+)\1\s*,/i', $source, $defined);
        $constants = [...$helper['constants'], ...$defined[2]];

        if ($defines > count($defined[2]) || array_any($constants, static fn (string $name): bool => preg_match('/^[A-Z][A-Z0-9_]*$/', $name) !== 1)) {
            return $helper;
        }

        return ['runsCode' => false, 'constants' => $constants] + $helper;
    }

    /**
     * As `tests.inert_paths` reads a glob: one without a `/` names a file in the project root only.
     *
     * @param  list<string>  $globs
     */
    private function matches(array $globs, string $file): bool
    {
        return array_any($globs, static fn (string $glob): bool => (str_contains($glob, '/') || ! str_contains($file, '/')) && fnmatch($glob, $file));
    }
}
