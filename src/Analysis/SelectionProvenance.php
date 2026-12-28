<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

/**
 * Why each file ended up in — or out of — an `affected-tests` selection, recorded by
 * {@see AffectedTests::select()} as it selects rather than reconstructed afterwards.
 *
 * Recorded rather than recomputed on purpose. A second pass that re-derived "which axis would have
 * matched this file" is a second implementation of the selection rule, and two implementations of
 * one rule drift — this codebase has paid for that once already, which is why
 * {@see EntryPointKeepSet} owns the entry-point ordering outright.
 *
 * It never enters the selection document. Every document field reaches MCP structured content
 * wholesale, so a key that rode along would have to be stripped by each consumer — the shape
 * `untrackedFiles` already works around.
 *
 * @phpstan-import-type UnreadWithheld from UnreadFileImpact
 *
 * @internal
 */
final class SelectionProvenance
{
    /** A file the diff itself touched. Needs no graph reasoning, and gets none. */
    public const string AXIS_CHANGED_FILE = 'changed-file';

    /** A file referencing an entry point the change reaches. */
    public const string AXIS_ENTRY_POINT = 'entry-point';

    /** A file that imports, or builds through a factory or a support file, a changed class or one that reaches the change. */
    public const string AXIS_IMPORT = 'import';

    /** A file reached from a changed file that no analysis lane reads, such as a support class or a model factory, or from a changed attribute that only a tool reads. */
    public const string AXIS_UNREAD_FILE = 'unread-file';

    /** A file that calls a changed method by a name only that method has ({@see ChangedMethodNames}). */
    public const string AXIS_METHOD_CALL = 'method-call';

    /** @var array<string, list<array{axis: string, node?: string, class?: string, origin?: string, file?: string, via?: string}>> */
    private array $reasons = [];

    /** @var array<string, string> file => the configured glob that removed it */
    private array $excluded = [];

    /** @var array<string, list<UnreadWithheld>> test => the changed files that would select it but withdraw the selection */
    private array $withheld = [];

    /** @var array<string, list<array{class: string, origin: string, members: list<string>}>> test => the changed classes and the callers of the change that it imports, with the members of which it uses none */
    private array $unusedImports = [];

    private int $entryPointsConsidered = 0;

    private int $classesConsidered = 0;

    private int $methodsConsidered = 0;

    public function changedFile(string $file): void
    {
        $this->add($file, ['axis' => self::AXIS_CHANGED_FILE]);
    }

    /** @param  list<string>  $files */
    public function referencingEntryPoint(array $files, string $node): void
    {
        foreach ($files as $file) {
            $this->add($file, ['axis' => self::AXIS_ENTRY_POINT, 'node' => $node]);
        }
    }

    /**
     * @param  list<string>  $files
     * @param  'changed'|'caller'|'reader'|'builder'|'pivot'|'child'  $origin
     * @param  'factory'|'support'|'support-factory'|null  $via  how the test names the class when it
     *   does not import it: through a factory class that builds it, or through a support file that
     *   imports it or names such a factory
     * @param  string|null  $support  that support file
     */
    public function importing(array $files, string $class, string $origin, ?string $via = null, ?string $support = null): void
    {
        $reason = ['axis' => self::AXIS_IMPORT, 'class' => $class, 'origin' => $origin];

        if ($via !== null) {
            $reason['via'] = $via;
        }

        if ($support !== null) {
            $reason['file'] = $support;
        }

        foreach ($files as $file) {
            $this->add($file, $reason);
        }
    }

    /**
     * The tests that import, or build through a factory or a support file, a changed class or a caller
     * of the change, and use none of its members that changed or reach the change, so the import selects
     * nothing ({@see ReachedMembers}).
     *
     * @param  list<string>  $files
     * @param  list<string>  $members
     */
    public function importingOnly(array $files, string $class, string $origin, array $members): void
    {
        $unused = ['class' => $class, 'origin' => $origin, 'members' => $members];

        foreach ($files as $file) {
            if (! in_array($unused, $this->unusedImports[$file] ?? [], strict: true)) {
                $this->unusedImports[$file][] = $unused;
            }
        }
    }

    /**
     * @param  list<string>  $files
     * @param  string  $member  the changed method's node, `Class::method`
     */
    public function callingMethod(array $files, string $member): void
    {
        foreach ($files as $file) {
            $this->add($file, ['axis' => self::AXIS_METHOD_CALL, 'node' => $member]);
        }
    }

    /**
     * @param  'support'|'factory'|'config'|'seeder'|'path'|'class'|'attribute'|'interface'  $via  how the changed file reaches the
     *   test: the test uses the support class or calls the helper functions it declares, imports the
     *   model or the factory class, names the config key, the seeder or the path, names the changed
     *   wire-only class or runs its type generator, runs the tool that reads a changed attribute, or
     *   names an interface that the changed class gained
     */
    public function reachedFromUnreadFile(string $test, string $file, string $via): void
    {
        $this->add($test, ['axis' => self::AXIS_UNREAD_FILE, 'file' => $file, 'via' => $via]);
    }

    /** @param  UnreadWithheld  $withheld */
    public function withheldByUnreadFile(string $test, array $withheld): void
    {
        if (! in_array($withheld, $this->withheld[$test] ?? [], strict: true)) {
            $this->withheld[$test][] = $withheld;
        }
    }

    /**
     * A frontend spec is never excluded: the runner globs remove PHP tests from the selection, not
     * the specs beside it.
     *
     * @param  array<string, string>  $excluded
     */
    public function excludedBy(array $excluded): void
    {
        $this->excluded = [...$this->excluded, ...array_filter($excluded, static fn (string $file): bool => ! FrontendTestIndex::isSpecFile($file), ARRAY_FILTER_USE_KEY)];
    }

    public function considered(int $entryPoints, int $classes, int $methods = 0): void
    {
        $this->entryPointsConsidered = $entryPoints;
        $this->classesConsidered = $classes;
        $this->methodsConsidered = $methods;
    }

    /**
     * The answer for one queried path. Sparse: a key that does not apply is absent, never null.
     *
     * `notSelected` carries the whole set of answers this can give — `not-a-test-file`, `excluded`,
     * `withheld`, `import-not-used`, `no-axis-matched`. The `withheld` answer is for a test a changed
     * file reached by name would select, had that file not withdrawn the selection; the `withheld` key
     * then lists each such file and the files that blocked it. The `import-not-used` answer is for a
     * test that imports or builds a changed class or a caller of the change, and uses no member of it
     * that matters; the `unusedImports` key lists them. Anything past those would be a guess, and a diagnostic that
     * guesses is worse than one that stops.
     *
     * @return array{test: string, selected: bool, determinable: bool, reasons?: list<array{axis: string, node?: string, class?: string, origin?: string, file?: string, via?: string}>, notSelected?: string, excludedBy?: string, withheld?: list<UnreadWithheld>, unusedImports?: list<array{class: string, origin: string, members: list<string>}>, entryPointsConsidered: int, classesConsidered: int, methodsConsidered: int}
     */
    public function explain(string $query, bool $determinable): array
    {
        $file = self::normalise($query);
        $reasons = $this->reasons[$file] ?? [];
        $glob = $this->excluded[$file] ?? null;

        $document = ['test' => $file, 'selected' => $reasons !== [] && $glob === null, 'determinable' => $determinable];

        if ($reasons !== []) {
            // Listed even when the file was excluded: a caller who configured the glob wants to see
            // what the file nearly qualified on, not just that a glob won.
            $document['reasons'] = $reasons;
        }

        if ($glob !== null) {
            $document['notSelected'] = 'excluded';
            $document['excludedBy'] = $glob;
        } elseif ($reasons === [] && isset($this->withheld[$file])) {
            $document['notSelected'] = 'withheld';
            $document['withheld'] = $this->withheld[$file];
        } elseif ($reasons === [] && isset($this->unusedImports[$file])) {
            $document['notSelected'] = 'import-not-used';
            $document['unusedImports'] = $this->unusedImports[$file];
        } elseif ($reasons === []) {
            $document['notSelected'] = $this->isSelectable($file) ? 'no-axis-matched' : 'not-a-test-file';
        }

        return $document + ['entryPointsConsidered' => $this->entryPointsConsidered, 'classesConsidered' => $this->classesConsidered, 'methodsConsidered' => $this->methodsConsidered];
    }

    /**
     * Whether any axis could ever have named this path — a helper or a fixture gets a different
     * answer from a test nothing matched, which is a different problem for the reader.
     *
     * A PHP file qualifies only under {@see TestReferenceIndex::runnableOnly()}'s rule AND under
     * `tests/`, because that is the only tree the index is built from: a `src/Support/HelperTest.php`
     * is conventionally named and still unreachable by every axis. A frontend spec is matched on
     * {@see FrontendTestIndex}'s patterns alone, since specs live outside `tests/` by convention.
     */
    private function isSelectable(string $file): bool
    {
        if (FrontendTestIndex::isSpecFile($file)) {
            return true;
        }

        return str_starts_with($file, 'tests/') && TestReferenceIndex::runnableOnly([$file]) !== [];
    }

    /**
     * A queried path as the selection records it: forward slashes and no `./` prefix. Without this a
     * Windows caller pasting a path from their shell never matches, since every recorded path comes
     * from a git diff or from a normalised scan.
     */
    public static function normalise(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));

        // Exactly `./`, repeated — not `ltrim($path, './')`, which is a character set and would eat
        // the leading dot of a legitimately dot-prefixed directory.
        while (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }

        return $path;
    }

    /** @param  array{axis: string, node?: string, class?: string, origin?: string, file?: string, via?: string}  $reason */
    private function add(string $file, array $reason): void
    {
        $existing = $this->reasons[$file] ?? [];

        // A file reached twice through the same class or node is one reason, not two — the entry
        // point loop walks registry surfaces as well as plain ones and can revisit a node.
        if (! in_array($reason, $existing, strict: true)) {
            $existing[] = $reason;
        }

        $this->reasons[$file] = $existing;
    }
}
