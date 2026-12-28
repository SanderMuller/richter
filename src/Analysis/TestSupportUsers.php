<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

/**
 * Which test classes use a support file under `tests/`: a trait or base class the tests `use` or
 * extend, a class they import (a browser test's page object) or name in their code, as in `new` or
 * a type declaration, or one they name in a Pest `uses()` call or a `pest()->extend()->use()`
 * chain. A route that only such a file names is still driven by each test that uses it, so
 * {@see AffectedTests} can select those tests instead of the whole suite.
 *
 * A file of helper functions is used by the files that call its functions or include it. A helper
 * file with top-level code is not followed. That code runs wherever the file is loaded, and Pest
 * loads `tests/Helpers.php` and `tests/Datasets/` with no include to find. {@see TestSupportOptIns}
 * lists the exceptions a project states: scripts a test starts as a process, and files whose
 * top-level code is harmless.
 *
 * A regex scan, like the rest of {@see TestReferenceIndex}, apart from {@see ClassReferences}. A
 * test can name a support class in its own namespace without importing it. Class names resolve
 * against the file's namespace and its `use` imports. Function calls match on the last part of the
 * name, and only a file that declares functions is parsed.
 *
 * @internal
 */
final class TestSupportUsers
{
    /** @var array<string, string> declared FQCN => the file that declares it */
    private array $declaredIn = [];

    /** @var array<string, list<string>> FQCN => the files that use or extend it */
    private array $usedBy = [];

    /**
     * @var array<string, true> files that are not tests, use a support class, and declare no class
     *   of their own, such as `tests/Pest.php`
     */
    private array $classless = [];

    /** @var array<string, list<string>> file => the functions it declares, lower case */
    private array $functionsIn = [];

    /** @var array<string, list<string>> file => the constants a file with no top-level code, or a listed harmless one, declares */
    private array $constantsIn = [];

    /** @var array<string, list<string>> upper-case constant name => the files that read it */
    private array $constantReaders = [];

    /** @var array<string, true> every file the index was given */
    private array $known = [];

    /** @var array<string, list<string>> file => the files it includes by a literal path */
    private array $includesOf = [];

    /** @var array<string, list<string>> file => the files that include it by a literal path */
    private array $includedBy = [];

    /** @var array<string, true> files some file includes with a plain `include` or `require` */
    private array $plainlyIncluded = [];

    /** @var array<string, true> files with an include whose path is not a literal, or that do not parse */
    private array $includesUnread = [];

    /** @var array<string, true> files that are no test and run code when they are loaded, or do not parse */
    private array $codeOnLoad = [];

    /** @var array<string, list<string>> file => the functions of a file that also runs top-level code, lower case */
    private array $runsOnLoad = [];

    /** @var array<string, list<string>> lower-case name => the files that call it, or name it in a string */
    private array $callers = [];

    /** @var array<string, true> files that are no test and parse, but run top-level code */
    private array $topLevelCode = [];

    /** @var array<string, bool> file => whether it declares an enum or interface, whose users the index does not track */
    private array $untracked = [];

    public function __construct(private readonly TestSupportOptIns $optIns = new TestSupportOptIns(), private readonly ?string $projectRoot = null) {}

    public function add(string $source, string $file): void
    {
        $this->optIns->add($source, $file);

        $namespace = preg_match('/^namespace\s+([\w\\\\]+)\s*;/m', $source, $match) === 1 ? $match[1] . '\\' : '';
        $imports = ClassReferences::imports($source);
        $resolve = static function (string $name) use ($namespace, $imports): string {
            if (str_starts_with($name, '\\')) {
                return ltrim($name, '\\');
            }

            $first = explode('\\', $name, 2)[0];

            return isset($imports[$first]) ? $imports[$first] . substr($name, strlen($first)) : $namespace . $name;
        };

        $declares = false;

        if (preg_match_all('/^\s*(?:(?:abstract|final|readonly)\s+)*(?:class|trait)\s+(\w+)(?:\s+extends\s+([\w\\\\]+))?/m', $source, $declarations, PREG_SET_ORDER) > 0) {
            foreach ($declarations as $declaration) {
                $declares = true;
                $this->declaredIn[$namespace . $declaration[1]] = $file;

                if (($declaration[2] ?? '') !== '') {
                    $this->usedBy[$resolve($declaration[2])][] = $file;
                }
            }
        }

        $used = $this->traitUses($source);

        foreach ($imports as $imported) {
            $this->usedBy[$imported][] = $file;
        }

        foreach (array_unique(array_map($resolve, [...$used, ...ClassReferences::in($source, $namespace)])) as $class) {
            $this->usedBy[$class][] = $file;
        }

        if (! $declares && $used !== [] && TestReferenceIndex::runnableOnly([$file]) === []) {
            $this->classless[$file] = true;
        }

        $this->addFunctionUse($source, $file);
    }

    public function optIns(): TestSupportOptIns
    {
        return $this->optIns;
    }

    /** Whether the file declares a class or trait, so that its users can be followed. */
    public function declaresClass(string $file): bool
    {
        return in_array($file, $this->declaredIn, strict: true);
    }

    private function declaresClassOrFunction(string $file): bool
    {
        return isset($this->functionsIn[$file]) || $this->declaresClass($file);
    }

    /**
     * Whether a file is a test, declares a class, a trait or a function whose users can be followed,
     * or is a listed subprocess script that a file starts or that an entry lists by its path. Code a
     * file runs on load, itself or through an include, reaches tests that never use what it declares.
     */
    private function followable(string $file): bool
    {
        // A file Pest loads by itself runs a listed harmless file's code for every test.
        if ($this->optIns->isHarmless($file) && in_array($file, IncludedFiles::reachedFrom($this->includesOf, array_values(array_filter(array_keys($this->includesOf), IncludedFiles::pestLoads(...)))), true)) {
            return false;
        }

        return TestReferenceIndex::runnableOnly([$file]) !== []
            || (! isset($this->codeOnLoad[$file]) && $this->declaresClassOrFunction($file) && $this->blockingInclude($file) === null)
            // A listed script runs, with all it includes, in its own process: only its starters
            // see that code, so how it includes files does not matter once it is reached.
            || $this->optIns->startersOf($file) !== []
            || $this->optIns->listsScriptByPath($file);
    }

    /**
     * The first file the given one includes, directly or through another include, that runs code
     * of its own or that the index was not given. Null when every include only declares.
     *
     * @param  array<string, true>  $seen
     */
    private function blockingInclude(string $file, array &$seen = []): ?string
    {
        $seen[$file] = true;

        foreach ($this->includesOf[$file] ?? [] as $included) {
            if (isset($seen[$included])) {
                continue;
            }

            if (! isset($this->known[$included]) || isset($this->codeOnLoad[$included]) || ($this->untracked[$included] ?? false) || TestReferenceIndex::runnableOnly([$included]) !== []) {
                return $included;
            }

            $further = $this->blockingInclude($included, $seen);

            if ($further !== null) {
                return $further;
            }
        }

        return null;
    }

    /**
     * The runnable test files that use, directly or through another support file, what one of the
     * given files declares or runs: they use its class, call its function, read its constant,
     * include it, or start it as a listed script. Null when a user cannot be
     * mapped to test files: a file that is no test and declares nothing to follow, such as a Pest
     * `uses()->in()` call in `tests/Pest.php` or a Pest dataset file, applies to tests this scan does
     * not resolve. That holds for a given file as much as for a user found on the way.
     *
     * When the files' includes changed, the files they include count as changed as well: an
     * include can make another file's functions available to code that never loads it itself.
     *
     * For files that are all new, only the included files that no test outside the new files loads
     * count as changed: a new include of a file that is loaded already adds nothing. It is null, as
     * for any changed include, when a loaded file runs code on load. It is null too when a loaded
     * file declares a function or constant that another file declares, because the load order then
     * decides, and when any file includes a loaded file with a plain `require`, which loads it again.
     *
     * @param  list<string>  $files
     * @param  list<string>  $added  the new files of the diff
     * @return list<string>|null
     */
    public function runnableUsersOf(array $files, bool $includesChanged = false, array $added = []): ?array
    {
        if (! $includesChanged) {
            return $this->walk($files)['users'];
        }

        // An included file that runs code on load runs it for every test in the process, and so may
        // a file an include loads by a path that is not a literal.
        if (array_any($files, fn (string $file): bool => isset($this->includesUnread[$file]) || $this->blockingInclude($file) !== null)) {
            return null;
        }

        $reached = IncludedFiles::reachedFrom($this->includesOf, $files);

        if ($added === [] || array_diff($files, $added) !== []) {
            return $this->walk($files, $reached)['users'];
        }

        $loaded = [...$files, ...$reached];

        if (array_intersect_key($this->plainlyIncluded, array_flip($loaded)) !== [] || IncludedFiles::declaresANameTwice([...$this->functionsIn, ...$this->runsOnLoad], $loaded) || IncludedFiles::declaresANameTwice($this->constantsIn, $loaded)) {
            return null;
        }

        // A file that only new files load brings its declarations into the process with them, so
        // its users count as for any changed include: `function_exists()` can see them.
        return $this->walk($files, array_values(array_diff($reached, IncludedFiles::loadedWithout($this->includesOf, [...$files, ...$added]))))['users'];
    }

    /**
     * The files that name an entry point, plus those that run it without naming it. The users of a support
     * file that names it take its place, because a test in the list would hide them. When they cannot be
     * listed, only the support files are returned, so that the selection is not determinable.
     *
     * @param  list<string>  $naming
     * @param  list<string>  $unnamed
     * @return list<string>
     */
    public function withUnnamed(array $naming, array $unnamed): array
    {
        $tests = $naming === [] || TestReferenceIndex::runnableOnly($naming) !== [] ? $naming : $this->runnableUsersOf($naming) ?? [];
        $unlisted = $tests === [] ? [...$naming, ...array_diff($unnamed, TestReferenceIndex::runnableOnly($unnamed))] : [];

        return $unlisted === [] ? [...$tests, ...$unnamed] : array_values($unlisted);
    }

    /**
     * Why {@see runnableUsersOf()} gives no tests for the files: the first file it could not
     * follow, or else that nothing is seen to use them. Ask only when it gives none.
     *
     * @param  list<string>  $files
     */
    public function whyUnmapped(array $files): string
    {
        ['blocked' => $blocked, 'via' => $via] = $this->walk($files);

        if ($blocked === null) {
            return 'nothing is seen to use or call ' . implode(', ', $files);
        }

        if ($via === null) {
            return $this->obstacle($blocked);
        }

        $names = $this->namesUsed($blocked, $via);

        return $this->obstacle($blocked) . ($names === [] ? '' : ' (it uses ' . implode(', ', $names) . " from {$via})");
    }

    /**
     * The walk behind both: the users, or null, the file that stopped it, and the file it was
     * reached from.
     *
     * @param  list<string>  $files
     * @param  list<string>  $included  files the given ones include whose users count as well; they
     *   need not declare anything to follow, only run no code on load
     * @return array{users: list<string>|null, blocked: string|null, via: string|null}
     */
    private function walk(array $files, array $included = []): array
    {
        foreach ($files as $file) {
            if (! $this->followable($file)) {
                return ['users' => null, 'blocked' => $file, 'via' => null];
            }
        }

        $pending = [...$files, ...$included];
        $seen = [];
        $users = [];

        while ($pending !== []) {
            $file = array_shift($pending);

            if (isset($seen[$file])) {
                continue;
            }

            $seen[$file] = true;

            foreach ($this->dependentsOf($file) as $user) {
                if (! $this->followable($user)) {
                    return ['users' => null, 'blocked' => $user, 'via' => $file];
                }

                $users[$user] = true;
                $pending[] = $user;
            }
        }

        return ['users' => TestReferenceIndex::runnableOnly(array_keys($users)), 'blocked' => null, 'via' => null];
    }

    /**
     * The classes of one file and the functions of it, as `name()`, that a user of it names.
     *
     * @return list<string>
     */
    private function namesUsed(string $user, string $file): array
    {
        $names = [];

        foreach (array_keys($this->declaredIn, $file, strict: true) as $class) {
            if (in_array($user, $this->usedBy[$class] ?? [], true)) {
                $names[] = $class;
            }
        }

        foreach ([...$this->functionsIn[$file] ?? [], ...$this->runsOnLoad[$file] ?? []] as $function) {
            if (in_array($user, $this->callers[$function] ?? [], true)) {
                $names[] = "{$function}()";
            }
        }

        return $names;
    }

    private function obstacle(string $file): string
    {
        return match (true) {
            $this->optIns->isHarmless($file) && ! isset($this->codeOnLoad[$file]) => "{$file} is listed as harmless, but a file Pest loads for every test includes it, or it declares no class or function",
            $this->optIns->isSubprocessScript($file) => "{$file} is a subprocess script that only a wildcard entry lists and no other file under tests/ names by its file name; list it by its path when no test starts it",
            isset($this->classless[$file]) => "{$file} applies a support class to a directory through a Pest call",
            isset($this->topLevelCode[$file]) => "{$file} runs top-level code, so the tests it reaches are not known",
            isset($this->codeOnLoad[$file]) => "{$file} does not parse",
            $this->blockingInclude($file) !== null => "{$file} includes " . $this->blockingInclude($file) . ', which runs top-level code, declares an enum or interface, or is not in the test suite',
            default => "{$file} is no test and declares no class or function",
        };
    }

    /**
     * The files whose code runs the given file's code: the users of the classes it declares, the
     * callers of its functions, the readers of its constants, and the files that include it. A file
     * that includes it runs its load-time code even when it calls nothing in it. `tests/Pest.php`
     * does not count: every test loads it, so any selected test already runs that code. The
     * starters of a subprocess script run its code as well, and so may any file that names a listed
     * harmless file.
     *
     * @return list<string>
     */
    private function dependentsOf(string $file): array
    {
        $dependents = [
            ...array_diff($this->includedBy[$file] ?? [], [IncludedFiles::PEST_FILE]),
            ...$this->optIns->startersOf($file),
            ...$this->optIns->loadersOf($file),
        ];

        foreach (array_keys($this->declaredIn, $file, strict: true) as $class) {
            array_push($dependents, ...$this->usedBy[$class] ?? []);
        }

        foreach ([...$this->functionsIn[$file] ?? [], ...$this->runsOnLoad[$file] ?? []] as $function) {
            array_push($dependents, ...$this->callers[$function] ?? []);
        }

        foreach ($this->constantsIn[$file] ?? [] as $constant) {
            array_push($dependents, ...$this->constantReaders[$constant] ?? []);
        }

        return array_values(array_diff(array_unique($dependents), [$file]));
    }

    /**
     * Indexes the function calls and string callables in a file, and the functions it declares. The
     * calls are read as words: a call through a variable, `->` or `::` is no call, and a function
     * name in a string can be a callable.
     */
    private function addFunctionUse(string $source, string $file): void
    {
        $this->known[$file] = true;

        $this->readHelper($source, $file);

        foreach (TestHelperFile::calledNames($source) as $name) {
            $this->callers[$name][] = $file;
        }

        // A constant is read as a bare upper-case word; a class constant follows `::`.
        if (preg_match_all('/(?<![\w$])(?<!->)(?<!::)[A-Z][A-Z0-9_]*(?![\w(\\\\])/', $source, $constants) > 0) {
            foreach (array_unique($constants[0]) as $constant) {
                $this->constantReaders[$constant][] = $file;
            }
        }
    }

    /** Two searches, because one regex with both alternatives is slower on a file that has neither. */
    private function declaresFunctionOrIncludes(string $source): bool
    {
        return preg_match('/^\s*+function\s+\w+\s*\(/im', $source) === 1
            || ((stripos($source, 'include') !== false || stripos($source, 'require') !== false) && preg_match('/\b(?:include|require)(?:_once)?\b/i', $source) === 1);
    }

    /** Records what the file declares and includes, and whether it runs code on load. */
    private function readHelper(string $source, string $file): void
    {
        $runnable = TestReferenceIndex::runnableOnly([$file]) !== [];

        // A test is parsed only for the functions it declares and the files it includes. Every other
        // file is read whole: an include of it is only safe when it runs no code of its own.
        if ($runnable && ! $this->declaresFunctionOrIncludes($source)) {
            return;
        }

        $helper = TestHelperFile::read($source, $file);

        if ($helper === null) {
            $this->codeOnLoad[$file] = true;
            $this->includesUnread[$file] = true;

            return;
        }

        $this->includesOf[$file] = $helper['includes'];

        foreach ($helper['includes'] as $included) {
            $this->includedBy[$included][] = $file;
        }

        $this->plainlyIncluded += array_fill_keys($helper['plainIncludes'], true);

        if (preg_match_all(IncludedFiles::KEYWORD, $source) > count($helper['includes']) + InertIncludes::count($source, $this->projectRoot)) {
            $this->includesUnread[$file] = true;
        }

        $this->untracked[$file] = $helper['untracked'];
        $helper = $this->optIns->asDeclared($helper, $source, $file);

        // A test runs its own top-level code, and its callers are followed like any helper's.
        if (! $helper['runsCode'] || $runnable) {
            $this->constantsIn[$file] = $helper['constants'];
        }

        if ($helper['functions'] !== [] && (! $helper['runsCode'] || $runnable)) {
            $this->functionsIn[$file] = $helper['functions'];
        } elseif ($helper['functions'] !== []) {
            $this->runsOnLoad[$file] = $helper['functions'];
        }

        if (! $helper['runsCode'] || $runnable) {
            return;
        }

        $this->codeOnLoad[$file] = true;
        $this->topLevelCode[$file] = true;
    }

    /**
     * The names in an indented `use A, B;` inside a class body, and in a Pest `uses(A::class)`.
     *
     * @return list<string>
     */
    private function traitUses(string $source): array
    {
        $names = [];

        if (preg_match_all('/^[ \t]+use\s+([\w\\\\]+(?:\s*,\s*[\w\\\\]+)*)\s*[;{]/m', $source, $matches) > 0) {
            foreach ($matches[1] as $list) {
                array_push($names, ...array_map(trim(...), explode(',', $list)));
            }
        }

        // `uses(A::class)`, and the same binding in the chained form: `pest()->extend(A::class)`,
        // `->use(B::class)`. A file that only binds this way must still read as a user of A, or the
        // tests under the directory it binds are missing from A's users with nothing to say so.
        if (preg_match_all('/(?:\buses|->(?:extend|extends|use|uses))\(([^;]*?)\)/', $source, $calls) > 0) {
            foreach ($calls[1] as $arguments) {
                if (preg_match_all('/([\w\\\\]+)::class/', $arguments, $classes) > 0) {
                    array_push($names, ...$classes[1]);
                }
            }
        }

        return $names;
    }
}
