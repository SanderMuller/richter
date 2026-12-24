<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SanderMuller\Richter\Support\ComposerAutoloadPaths;
use SanderMuller\Richter\Support\RichterConfig;
use SplFileInfo;

/**
 * What a changed file means for a test selection, for the files that are reached by NAME: a config
 * file through its key, a seeder through its class, any other file through the directory it is in.
 *
 * A config file the application owns is read through `config('plans.basic')`, so the code and the
 * tests that hold a string starting with `plans.` are the ones a change can reach. When the keys
 * whose values changed are known, only the strings that can read one of those keys count
 * ({@see ConfigKeyChanges::pattern()}). A config file a
 * package ships as well (`config/services.php`, `config/app.php`) is read by code this never scans,
 * so it has no such list.
 *
 * A seeder runs when a test names its class, or when a test runs the default seeder and that one
 * calls it.
 *
 * Every other file is outside the directories a Laravel application loads: a script, a Dockerfile,
 * another service of a monorepo. Such a file can only change a PHP test's result when PHP code
 * reads it, and code that reads a file names its path. So what names its top-level directory as a
 * path is what can read it, and a file nothing names is inert.
 *
 * Only a path written as a literal that starts with the name is found. A path put together at
 * runtime (`"{$root}/stubs/x"`), and one that only package code names, reads as inert.
 *
 * Each answer is the tests to select and the files to analyse as if they had changed, or null when
 * the file withdraws the selection outright. A reader is any file that names the changed one and
 * is no test: application code, a route file, a view, another config file. Whether the graph can
 * place it is the caller's question. `inComments` lists the readers that name it only in a line or
 * block comment, and is empty for a seeder: a comment reads nothing, so the caller need not place
 * one. `closely` lists the readers under `app/` whose code can read or run the file
 * ({@see closely()}). `unmapped` lists the support
 * files under `tests/` that name it and whose users are not known, or that no test is seen to use:
 * a non-empty list withdraws the selection too, and the tests are then what the other files reach.
 * `unnamed` lists the changed keys of a config file that nothing names: it withdraws the selection
 * the same way, and the tests are what names the other keys.
 *
 * @phpstan-type NamedImpact array{tests: list<string>, readers: list<string>, inComments: list<string>, closely: array<string, list<string>>, unmapped: list<string>, unnamed?: list<string>}
 *
 * @internal
 */
final class NamedFileImpact
{
    private const string CONFIG = 'config/';

    /**
     * richter's own config file. Only richter's commands read it, and its service provider reads
     * none of it on boot, so it reaches only what names one of its keys or runs a richter command.
     */
    private const string OWN_CONFIG = RichterConfig::FILE;

    private const string SEEDERS = 'database/seeders/';

    private const string DEFAULT_SEEDER = 'DatabaseSeeder';

    /** The most files of a fixture directory one pattern lists; see {@see notAnotherFileOf()}. */
    private const int MAX_LISTED_FILES = 200;

    /** The longest lookahead {@see notAnotherFileOf()} builds, well under PCRE's pattern limit. */
    private const int MAX_LOOKAHEAD_BYTES = 8_000;

    /** The most bytes {@see notReferringTo()} reads before it keeps every file of the directory. */
    private const int MAX_READ_BYTES = 32_000_000;

    /**
     * Code that runs the default seeder: the test property, the bare call, or the artisan forms.
     * Read in `tests/`, `app/` and `routes/` only: a migration or another seeder that holds one of
     * these words is not what decides whether a test seeds.
     */
    private const string RUNS_DEFAULT_SEEDER = '/\$seed\s*=\s*true|function\s+shouldSeed\b|->seed\(\s*\)|[\'"]db:seed[\'"]|--seed\b/';

    /**
     * Paths the framework, the test runner or Composer loads whatever the code names. A change to
     * one can reach any test, and nothing lists which.
     */
    private const array LOADED_REGARDLESS = [
        'composer.json', 'composer.lock', 'phpunit*', '.env*', 'artisan',
        'app/*', 'bootstrap/*', 'config/*', 'database/*', 'lang/*', 'resources/lang/*', 'routes/*', 'storage/*',
        // The Vite manifest: a test that renders a page reads it.
        'public/build/*', 'public/hot',
    ];

    /** @var list<string>|null the paths Composer loads PHP from, read once */
    private ?array $autoloaded = null;

    /** @var array<string, string>|false|null false when they are too large to read */
    private array|false|null $dataFiles = null;

    /** @var array<string, list<string>> a changed seeder => the regexes that find what runs it */
    private array $seederPatterns = [];

    /** @var array<string, SourceCode> */
    private array $code = [];

    public function __construct(private readonly string $projectRoot) {}

    /**
     * @param  list<string>  $files  changed files that are neither a support file nor a factory
     * @param  callable(list<string>): (list<string>|null)  $usersOfSupportFiles  the runnable tests
     *   that use a support file under `tests/`, or null when they cannot be listed
     * @param  (callable(string): bool)|null  $runsInNoTest  whether a file under `tests/` runs in no
     *   test, such as a script the project lists as one no test starts: its mention counts for nothing
     * @param  array<string, list<string>|null>  $changedConfigKeys  a config file => the keys whose
     *   value changed ({@see ConfigKeyChanges}). What names only other keys of the file reads nothing
     *   that changed. A file that is absent, or null, is named by any of its keys.
     * @return array<string, NamedImpact|null>
     */
    public function of(array $files, callable $usersOfSupportFiles, ?callable $runsInNoTest = null, array $changedConfigKeys = []): array
    {
        $runsInNoTest ??= static fn (string $file): bool => false;
        $patterns = [];
        $answers = [];
        /** @var array<string, array<string, string>> $byKey a config file => its pattern id per changed key */
        $byKey = [];

        foreach ($files as $file) {
            $pattern = $this->patternFor($file);
            $answers[$file] = $pattern === null ? null : ['tests' => [], 'readers' => [], 'inComments' => [], 'closely' => [], 'unmapped' => []];
            $keys = $pattern === null || $file === self::OWN_CONFIG ? null : $changedConfigKeys[$file] ?? null;

            if ($keys === null) {
                $patterns[$file] = $pattern;

                continue;
            }

            $root = str_replace('/', '.', substr($file, strlen(self::CONFIG), -4));
            $byKey[$file] = [];

            foreach ($keys as $key) {
                $byKey[$file][$key] = "{$file}#{$key}";
                $patterns["{$file}#{$key}"] = ConfigKeyChanges::pattern($root, $key);
            }
        }

        $patterns = array_filter($patterns, is_string(...));
        $seeders = array_values(array_filter(array_keys($patterns), static fn (string $file): bool => str_starts_with($file, self::SEEDERS)));
        $mentions = $this->mentionsWithCallingSeeders($patterns, $seeders);
        $mentioning = static fn (string $id, string $file): array => array_values(array_filter(
            $mentions[$id] ?? [],
            static fn (string $mention): bool => $mention !== $file && ! $runsInNoTest($mention),
        ));

        $keyIds = array_merge([], ...array_map(array_values(...), array_values($byKey)));

        foreach (array_diff_key($patterns, array_flip($keyIds)) as $id => $pattern) {
            $answers[$id] = $this->answer($id, [$pattern], $mentioning($id, $id), $usersOfSupportFiles, keyed: $id === self::OWN_CONFIG);
        }

        foreach ($byKey as $file => $ids) {
            // Each changed key is read, or the file is not known: one key that only a computed key
            // reaches is not covered by what names the others. A comment covers no key, but a file
            // under `app/` or `tests/` that holds one can read the key through a computed key, so it
            // stays in the answer.
            $perKey = array_map(fn (string $id): array => array_values(array_filter(
                $mentioning($id, $file),
                fn (string $mention): bool => str_starts_with($mention, 'tests/') || (str_starts_with($mention, 'app/') && str_ends_with($mention, '.php')) || $this->codeOf($mention)->matches([$patterns[$id]]),
            )), $ids);
            $keyPatterns = array_values(array_map(static fn (string $id): string => $patterns[$id], $ids));
            $unnamed = array_keys(array_filter($perKey, fn (array $mentions, int|string $key): bool => ! $this->isNamedInCode($mentions, [$patterns[$ids[$key]]]), ARRAY_FILTER_USE_BOTH));
            $root = str_replace('/', '.', substr($file, strlen(self::CONFIG), -4));
            $answer = $unnamed !== [] && count($unnamed) === count($perKey) ? null : $this->answer($file, $keyPatterns, array_values(array_unique(array_merge(...array_values($perKey)))), $usersOfSupportFiles, keyed: true);

            if ($answer !== null) {
                $answer['unnamed'] = array_map(static fn (int|string $key): string => "{$root}.{$key}", $unnamed);
            }

            $answers[$file] = $answer;
        }

        return $answers;
    }

    /**
     * The seeders that build a model through one of the given model or factory classes:
     * `Post::factory()`, `PostFactory::new()`. A test that runs such a seeder runs the factory.
     *
     * @param  list<string>  $classes  model and factory class names
     * @return list<string> seeder files
     */
    public function seedersBuilding(array $classes): array
    {
        $names = array_map(static fn (string $class): string => preg_quote(basename(str_replace('\\', '/', $class)), '/'), $classes);
        $pattern = '/\b(?:' . implode('|', array_map(
            static fn (string $name): string => str_ends_with($name, 'Factory') ? $name : "{$name}::factory",
            $names,
        )) . ')\b/';

        return array_values(array_filter(
            $names === [] ? [] : SourceMentions::in($this->projectRoot, ['seeders' => $pattern])['seeders'],
            static fn (string $file): bool => str_starts_with($file, self::SEEDERS),
        ));
    }

    /** The regex that finds what names the file, or null when the file withdraws the selection outright. */
    private function patternFor(string $file): ?string
    {
        if ($file === self::OWN_CONFIG) {
            return "/['\"]richter[.:]|(?:\\bconfig|(?:->|::)\\w+)\\s*\\(\\s*(?:key\\s*:\\s*)?['\"]richter['\"]/i";
        }

        if (str_starts_with($file, self::CONFIG) && str_ends_with($file, '.php')) {
            $key = str_replace('/', '.', substr($file, strlen(self::CONFIG), -4));

            $key = preg_quote($key, '/');

            // A dotted key under the file, or the whole file asked for by name through `config()`,
            // the facade or the repository: `config()->array('plans')`, `$app['config']['plans']`.
            // The bare word alone is not enough: `'site'` is also an array key.
            return $this->shippedByAPackage($file)
                ? null
                : "/['\"]{$key}\.[^'\"]*['\"]|" . ConfigKeyChanges::WHOLE_FILE . "['\"]{$key}['\"]/i";
        }

        if (str_starts_with($file, self::SEEDERS) && str_ends_with($file, '.php')) {
            return '/\b' . preg_quote(basename($file, '.php'), '/') . '\b/';
        }

        // A fixture, a snapshot, a stub: a test reads it by its file name or by its directory.
        if (str_starts_with($file, 'tests/')) {
            return '/[\'"\/]' . preg_quote(basename($file), '/') . '[\'"]|[\'"\/]' . preg_quote(basename(dirname($file)), '/') . '\/' . $this->notAnotherFileOf($file) . '/';
        }

        if (array_any(self::LOADED_REGARDLESS, static fn (string $glob): bool => fnmatch($glob, $file)) && ! str_ends_with($file, '.example')) {
            return null;
        }

        if (str_ends_with($file, '.php') && $this->isAutoloaded($file)) {
            return null;
        }

        // `resources/` holds views and frontend sources, which are read elsewhere, and whatever else
        // the application keeps there. The directory under it is the name code reads it by.
        $segments = explode('/', $file);

        // A file directly under `resources/` has no directory of its own, so it is named whole,
        // as a file in the root is: `resource_path('countries.json')`.
        $inResources = $segments[0] === 'resources';

        if ($inResources) {
            array_shift($segments);
        }

        $name = preg_quote($segments[0], '/');

        // A path that STARTS with the name, after any `/`, `./` or `../`: `'stubs/report.stub'`,
        // `__DIR__ . '/../stubs/x'`. Or the name alone, where code builds a path from it. A string
        // that merely contains it is not a path to it: a URL holds `/tools/`, and `'tools'` is also
        // an array key.
        $above = $inResources ? '(?:resources\/)?' : '';
        $start = "['\"](?:\.{0,2}\/)*{$above}{$name}";

        return match (true) {
            count($segments) === 1 => "/{$start}['\"]/",
            $segments[0] === 'public' => "/{$start}\/|" . SourceCode::directory('public') . "|public_?path\(\s*(?:(?:path\s*:\s*)?['\"]\/?|\)\s*\.\s*['\"]\/)" . preg_quote($segments[1], '/') . "(?:\/|['\"])/i",
            default => "/{$start}\/|" . SourceCode::directory($segments[0], $above) . '/',
        };
    }

    /**
     * The mentions of every pattern, with a changed seeder's widened to the seeders that call it:
     * `DatabaseSeeder` runs `$this->call([PostSeeder::class])`, so what names `DatabaseSeeder` runs
     * `PostSeeder` too.
     *
     * @param  array<string, string>  $patterns  file => regex
     * @param  list<string>  $seeders  the changed seeder files
     * @return array<string, list<string>> file => the files that mention it
     */
    private function mentionsWithCallingSeeders(array $patterns, array $seeders): array
    {
        $mentions = SourceMentions::in($this->projectRoot, $patterns, $this->autoloadPaths());

        foreach ($seeders as $seeder) {
            $seen = [$seeder => true];
            $queue = [$seeder];

            for ($head = 0; isset($queue[$head]); ++$head) {
                $current = $queue[$head];
                $this->seederPatterns[$seeder][] = '/\b' . preg_quote(basename($current, '.php'), '/') . '\b/';
                $found = $current === $seeder
                    ? $mentions[$seeder]
                    : SourceMentions::in($this->projectRoot, [$current => '/\b' . preg_quote(basename($current, '.php'), '/') . '\b/'], $this->autoloadPaths())[$current];

                if (basename($current, '.php') === self::DEFAULT_SEEDER) {
                    $this->seederPatterns[$seeder][] = self::RUNS_DEFAULT_SEEDER;
                    $found = [...$found, ...array_filter(
                        SourceMentions::in($this->projectRoot, ['default' => self::RUNS_DEFAULT_SEEDER])['default'],
                        static fn (string $file): bool => str_starts_with($file, 'tests/') || str_starts_with($file, 'app/') || str_starts_with($file, 'routes/'),
                    )];
                }

                foreach ($found as $file) {
                    if (str_starts_with($file, self::SEEDERS) && ! isset($seen[$file])) {
                        $seen[$file] = true;
                        $queue[] = $file;
                    }
                }

                $mentions[$seeder] = [...$mentions[$seeder], ...$found];
            }

            $mentions[$seeder] = array_values(array_unique(array_filter(
                $mentions[$seeder],
                static fn (string $file): bool => ! str_starts_with($file, self::SEEDERS),
            )));
        }

        return $mentions;
    }

    /**
     * Who names the file, as the tests to select and the files to analyse as changed.
     *
     * A test that names it is selected. A support file under `tests/` stands for the tests that use
     * it. Every other file that names it is a reader: application code, a route file, a view. The
     * caller checks that the graph can place each one.
     *
     * @param  list<string>  $patterns  the regexes that found the mentions
     * @param  list<string>  $mentions  the files that name the changed one
     * @param  callable(list<string>): (list<string>|null)  $usersOfSupportFiles
     * @return NamedImpact|null
     */
    private function answer(string $file, array $patterns, array $mentions, callable $usersOfSupportFiles, bool $keyed = false): ?array
    {
        $mentions = array_values(array_filter($mentions, static fn (string $mention): bool => $mention !== $file));

        // A config key nothing names is read through a computed key, or not at all, and a fixture
        // nothing names is read through a directory listing. Not known. A seeder nothing runs, and
        // a file outside the application nothing reads, reach no test. A config file none of whose
        // values changed is read by nothing either.
        if (! $keyed && (str_starts_with($file, self::CONFIG) || str_starts_with($file, 'tests/')) && ! $this->isNamedInCode($mentions, $patterns)) {
            return null;
        }

        $tests = [];
        $readers = [];
        $support = [];

        foreach ($mentions as $mention) {
            match (true) {
                ! str_starts_with($mention, 'tests/') => $readers[] = $mention,
                TestReferenceIndex::runnableOnly([$mention]) !== [] => $tests[] = $mention,
                default => $support[] = $mention,
            };
        }

        $users = $support === [] ? [] : $usersOfSupportFiles($support);

        // A seeder's mentions come from the seeders that call it too, which another pattern found.
        $inComments = str_starts_with($file, self::SEEDERS) ? [] : array_values(array_filter(
            $readers,
            fn (string $reader): bool => ! $this->codeOf($reader)->matches($patterns),
        ));

        $closely = $this->closely($file, $patterns, $readers);

        if ($users !== null && ($support === [] || $users !== [])) {
            return ['tests' => array_values(array_unique([...$tests, ...$users])), 'readers' => $readers, 'inComments' => $inComments, 'closely' => $closely, 'unmapped' => []];
        }

        // Named by a support file whose users are unknown, or that no test uses. The answer still
        // carries the tests the other files reach, so an explanation can name what was withheld.
        $unmapped = [];

        foreach ($support as $supportFile) {
            $supportUsers = $usersOfSupportFiles([$supportFile]);

            if ($supportUsers === null) {
                $unmapped[] = $supportFile;
            } else {
                array_push($tests, ...$supportUsers);
            }
        }

        return ['tests' => array_values(array_unique($tests)), 'readers' => $readers, 'inComments' => $inComments, 'closely' => $closely, 'unmapped' => $unmapped === [] ? $support : $unmapped];
    }

    /**
     * The readers under `app/` that {@see BootReaders} checks for a provider: their code names this
     * file. For a seeder, code that runs a seeder that calls it counts too. The scan that found the
     * readers is looser: it also accepts a comment, and a path to another file. `config/richter.php`
     * has none: only richter's commands read it.
     *
     * @param  list<string>  $patterns  the regexes that found the readers
     * @param  list<string>  $readers
     * @return array<string, list<string>> reader => its constants and enum cases that hold the name
     */
    private function closely(string $file, array $patterns, array $readers): array
    {
        $names = match (true) {
            $file === self::OWN_CONFIG => static fn (SourceCode $code): bool => false,
            str_starts_with($file, self::CONFIG) => static fn (SourceCode $code): bool => $code->matches($patterns),
            str_starts_with($file, self::SEEDERS) => fn (SourceCode $code): bool => $code->matches($this->seederPatterns[$file]),
            // `resource_path('x')` and `public_path('x')` start under the directory.
            default => static fn (SourceCode $code): bool => $code->namesPath($file) || (preg_match('~^(?:resources|public)/(.+)~', $file, $under) === 1 && $code->namesPath($under[1])),
        };

        $closely = array_filter($readers, fn (string $reader): bool => str_starts_with($reader, 'app/') && str_ends_with($reader, '.php') && $names($this->codeOf($reader)));

        return array_combine($closely, array_map(fn (string $reader): array => $this->codeOf($reader)->constantsThat($names), $closely));
    }

    /**
     * @param  list<string>  $files
     * @param  list<string>  $patterns
     */
    private function isNamedInCode(array $files, array $patterns): bool
    {
        return array_any($files, fn (string $file): bool => $this->codeOf($file)->matches($patterns));
    }

    private function codeOf(string $file): SourceCode
    {
        return $this->code[$file] ??= SourceCode::of("{$this->projectRoot}/{$file}");
    }

    /**
     * Whether a package reads this config file: it ships one of the same name under its own
     * `config/`, or one of its service providers merges a file under this key or publishes one to
     * this name. The framework and the package then read the published copy in code this never scans.
     * A provider is found in the package's `src/` or one directory below it, by its file name.
     */
    private function shippedByAPackage(string $file): bool
    {
        $relative = substr($file, strlen(self::CONFIG));

        if (glob("{$this->projectRoot}/vendor/*/*/config/{$relative}") !== []) {
            return true;
        }

        $key = preg_quote(str_replace('/', '.', substr($relative, 0, -4)), '/');
        $name = preg_quote($relative, '/');
        $providers = [];

        foreach (['*ServiceProvider.php', '*/*ServiceProvider.php'] as $depth) {
            $found = glob("{$this->projectRoot}/vendor/*/*/src/{$depth}");
            array_push($providers, ...$found === false ? [] : $found);
        }

        return array_any($providers, static fn (string $provider): bool => preg_match(
            "/mergeConfigFrom\\([^;]*['\"]{$key}['\"]|config_path\\(\\s*['\"]{$name}['\"]/",
            (string) file_get_contents($provider),
        ) === 1);
    }

    /**
     * A lookahead that skips the directory when the full name of another file in it follows:
     * `'prices/premium.json'` names that file, not `prices/basic.json`. A file whose name begins
     * the changed file's name is not listed, because `'prices/basic.json' . $suffix` can still
     * name `basic.json.dist`. A directory with too many files to list gets no lookahead. A
     * directory taken from a sibling's path at runtime (`dirname(...)`) is a path put together at
     * runtime, which the class does not find.
     */
    private function notAnotherFileOf(string $file): string
    {
        $name = basename($file);
        $directory = "{$this->projectRoot}/" . dirname($file);
        $others = [];

        // The directory is gone when the change deleted its last file.
        $entries = is_dir($directory) ? scandir($directory) : false;

        foreach ($entries === false ? [] : $entries as $entry) {
            if (is_file("{$directory}/{$entry}") && ! str_starts_with($name, $entry)) {
                $others[] = $entry;
            }
        }

        if ($others === [] || count($others) > self::MAX_LISTED_FILES) {
            return '';
        }

        $others = $this->notReferringTo($name, $others, $directory);
        $lookahead = '(?!(?:' . implode('|', array_map(static fn (string $other): string => preg_quote($other, '/'), $others)) . '))';

        // PCRE refuses a pattern past its size limit, and a long list of long names reaches it.
        return $others === [] || strlen($lookahead) > self::MAX_LOOKAHEAD_BYTES ? '' : $lookahead;
    }

    /**
     * The files of the directory that do not name the changed one, directly or through another
     * file: a schema with `{"$ref": "address.json"}` loads `address.json`, and only PHP files are
     * scanned for mentions. The files read are the directory's and every other file under `tests/`
     * that is no PHP file, matched by file name. None is left out when they are too large to read.
     *
     * @param  list<string>  $others
     * @return list<string>
     */
    private function notReferringTo(string $name, array $others, string $directory): array
    {
        $sources = $this->dataFilesUnderTests();

        if ($sources === false) {
            return [];
        }

        foreach ($others as $other) {
            $sources["{$directory}/{$other}"] ??= (string) file_get_contents("{$directory}/{$other}");
        }

        $referring = [$name];

        do {
            $found = array_keys(array_filter($sources, static fn (string $source): bool => array_any(
                $referring,
                static fn (string $referred): bool => str_contains($source, $referred),
            )));
            $referring = [...$referring, ...array_map(basename(...), $found)];
            $sources = array_diff_key($sources, array_flip($found));
        } while ($found !== []);

        return array_values(array_filter($others, static fn (string $other): bool => isset($sources["{$directory}/{$other}"])));
    }

    /**
     * Every file under `tests/` that is no PHP file, by its path, read once. False when they are
     * too large to read.
     *
     * @return array<string, string>|false
     */
    private function dataFilesUnderTests(): array|false
    {
        if ($this->dataFiles !== null) {
            return $this->dataFiles;
        }

        $files = [];
        $bytes = 0;
        $root = "{$this->projectRoot}/tests";

        foreach (is_dir($root) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) : [] as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() === 'php') {
                continue;
            }

            $bytes += $file->getSize();

            if ($bytes > self::MAX_READ_BYTES) {
                return $this->dataFiles = false;
            }

            $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
        }

        return $this->dataFiles = $files;
    }

    /** Whether Composer loads the file: it is one of its paths, or sits under one. */
    private function isAutoloaded(string $file): bool
    {
        return array_any($this->autoloadPaths(), static fn (string $path): bool => $file === $path || str_starts_with($file, "{$path}/"));
    }

    /** @return list<string> */
    private function autoloadPaths(): array
    {
        return $this->autoloaded ??= ComposerAutoloadPaths::in($this->projectRoot);
    }
}
