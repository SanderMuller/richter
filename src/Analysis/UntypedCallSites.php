<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Changes\MemberResolver;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Support\AppNamespace;
use SplFileInfo;

/**
 * The graph nodes that may call a method through a receiver the graph cannot type, found by the
 * method's name, for {@see ImpactAnalyzer}.
 *
 * Brain draws no edge for `$widget->label()` when `$widget` has no type, so a changed `label()`
 * that only such calls reach has no caller in the graph. Every one of those calls still names the
 * method in the source, so the methods that hold a text hit for the name are a superset of its
 * untyped callers, and usually far smaller than the whole class file the analyzer falls back to.
 *
 * It answers null, and the analyzer keeps that fallback, whenever the name cannot vouch for every
 * caller: a magic or framework convention name the framework calls without writing it, a class
 * with any type in its hierarchy that is not the application's (a framework base calls its
 * methods), a name with no hit at all, or a hit no graph node holds.
 *
 * @internal
 */
final class UntypedCallSites
{
    /**
     * Methods a framework calls by convention, so a call site need not name them.
     *
     * @var list<string>
     */
    private const array CONVENTION_NAMES = [
        'handle', 'register', 'boot', 'booted', 'booting', 'mount', 'render', 'rules', 'authorize',
        'messages', 'attributes', 'prepareforvalidation', 'passedvalidation', 'failedvalidation',
        'via', 'toarray', 'tojson', 'tomail', 'todatabase', 'tobroadcast', 'broadcaston', 'broadcastas',
        'broadcastwith', 'definition', 'configure', 'up', 'down', 'run', 'failed', 'middleware',
        'retryuntil', 'backoff', 'uniqueid', 'tags', 'before', 'after', 'viewany', 'view', 'create',
        'update', 'delete', 'restore', 'forcedelete', 'retrieved', 'creating', 'created', 'updating',
        'updated', 'saving', 'saved', 'deleting', 'deleted', 'restoring', 'restored', 'replicating',
        'forcedeleting', 'forcedeleted', 'schedule', 'commands', 'report', 'shouldreport',
    ];

    /** The enum markers PHP adds to every enum; their methods are not the application's. */
    private const array ENUM_INTERFACES = ['UnitEnum', 'BackedEnum'];

    /** @var array<string, string>|null project-relative path => source, read once per run */
    private ?array $sources = null;

    public function __construct(private readonly string $projectRoot) {}

    /**
     * The extra seeds for the changed members that no call reaches: {@see callersOf()} for each of
     * them. Empty when a call reaches every member, and null when any one of them needs the
     * whole-file lane.
     *
     * @param  array<string, list<string>>  $memberSeeds  each changed member's own nodes
     * @return list<string>|null
     */
    public function seedsFor(CodeGraph $graph, string $class, array $memberSeeds, int $fallbackSize): ?array
    {
        $callers = [];

        foreach ($memberSeeds as $method => $seeds) {
            if ($graph->reachesACall($seeds, ImpactAnalyzer::SELECTION_EXCLUDED_EDGE_TYPES, ImpactAnalyzer::SELECTION_FREE_EDGE_TYPES)) {
                continue;
            }

            $found = $this->callersOf($graph, $class, (string) $method, $fallbackSize);

            if ($found === null) {
                return null;
            }

            $callers = [...$callers, ...$found];
        }

        return $callers;
    }

    /**
     * The nodes that may call `$class::$method` untyped, or null when the name cannot vouch for
     * every caller. `$fallbackSize` is the size of the whole-file seed set; a result that is not
     * smaller answers null, because it would only cost more.
     *
     * @return list<string>|null
     */
    public function callersOf(CodeGraph $graph, string $class, string $method, int $fallbackSize): ?array
    {
        if (! $this->vouchesFor($class, $method)) {
            return null;
        }

        $seeds = [];
        $found = false;

        foreach ($this->hits($method) as $file => $lines) {
            $nodes = $this->nodesHolding($graph, $file, $lines);

            if ($nodes === null) {
                return null;
            }

            $found = $found || $nodes !== [];
            $seeds = [...$seeds, ...$nodes];
        }

        $seeds = array_values(array_unique($seeds));

        return $found && count($seeds) < $fallbackSize ? $seeds : null;
    }

    private function vouchesFor(string $class, string $method): bool
    {
        $name = strtolower($method);

        if (str_starts_with($name, '__') || str_starts_with($name, 'boot') || str_starts_with($name, 'initialize')
            || preg_match('/^(get|set)\w+attribute$|^scope[a-z]/', $name) === 1
            || in_array($name, self::CONVENTION_NAMES, true)) {
            return false;
        }

        if (! class_exists($class) && ! enum_exists($class)) {
            return false;
        }

        $reflection = new ReflectionClass($class);

        return array_all($this->hierarchyOf($reflection), static fn (string $type): bool => AppNamespace::isAppClass($type) || in_array($type, self::ENUM_INTERFACES, true));
    }

    /**
     * Every type the class takes code or a contract from: its parents, its interfaces and the traits
     * of each, nested traits included.
     *
     * @param  ReflectionClass<object>  $reflection
     * @return list<string>
     */
    private function hierarchyOf(ReflectionClass $reflection): array
    {
        $types = $reflection->getInterfaceNames();
        $pending = [$reflection];

        for ($class = $reflection->getParentClass(); $class !== false; $class = $class->getParentClass()) {
            $types[] = $class->getName();
            $pending[] = $class;
        }

        while ($pending !== []) {
            foreach (array_shift($pending)->getTraits() as $trait) {
                $types[] = $trait->getName();
                $pending[] = $trait;
            }
        }

        return array_values(array_unique($types));
    }

    /**
     * The lines of each file that name the method as a call, a property, a static or a string,
     * except its declarations.
     *
     * @return array<string, list<int>>
     */
    private function hits(string $method): array
    {
        $quoted = preg_quote($method, '/');
        $pattern = '/(?:->|::)\s*' . $quoted . '\b|\b' . $quoted . '\s*\(|[\'"]' . $quoted . '[\'"]/i';
        $declaration = '/\bfunction\s+&?\s*' . $quoted . '\s*\(/i';
        $hits = [];

        foreach ($this->sources() as $file => $source) {
            if (stripos($source, $method) === false) {
                continue;
            }

            foreach (explode("\n", $this->withoutComments($source)) as $index => $line) {
                if (preg_match($pattern, $line) === 1 && preg_match($declaration, $line) !== 1) {
                    $hits[$file][] = $index + 1;
                }
            }
        }

        return $hits;
    }

    /** The source with each comment blanked, its line breaks kept so the line numbers still hold. */
    private function withoutComments(string $source): string
    {
        $code = '';

        foreach (token_get_all($source) as $token) {
            $code .= is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)
                ? str_repeat("\n", substr_count($token[1], "\n"))
                : (is_array($token) ? $token[1] : $token);
        }

        return $code;
    }

    /**
     * The nodes of the methods that hold the hits, or of the whole file for a hit outside a method,
     * in a template, or in a method no call reaches. Null when the graph holds no node for the file.
     *
     * @param  list<int>  $lines
     * @return list<string>|null
     */
    private function nodesHolding(CodeGraph $graph, string $file, array $lines): ?array
    {
        $defined = $graph->nodesDefinedIn($file);

        if ($defined === []) {
            return null;
        }

        $members = str_ends_with($file, '.blade.php') ? [] : MemberResolver::resolve($this->sources()[$file])['members'];
        $nodes = [];

        foreach ($lines as $line) {
            $holder = array_find($members, static fn (array $member): bool => $member['kind'] === MemberChange::KIND_METHOD && $member['start'] <= $line && $line <= $member['end']);
            $held = $holder === null ? [] : array_values(array_filter($defined, static fn (string $node): bool => str_ends_with($node, '::' . $holder['name'])));

            if ($held === [] || ! $graph->reachesACall($held, ImpactAnalyzer::SELECTION_EXCLUDED_EDGE_TYPES, ImpactAnalyzer::SELECTION_FREE_EDGE_TYPES)) {
                return $defined;
            }

            $nodes = [...$nodes, ...$held];
        }

        return $nodes;
    }

    /**
     * The application's PHP and Blade sources, outside the dependency, build, storage and test
     * folders.
     *
     * @return array<string, string>
     */
    private function sources(): array
    {
        if ($this->sources !== null) {
            return $this->sources;
        }

        $this->sources = [];

        if (! is_dir($this->projectRoot)) {
            return $this->sources;
        }

        $skipped = ['vendor', 'node_modules', 'storage', 'tests', '.git', 'public', 'bootstrap/cache'];
        $root = rtrim($this->projectRoot, '/');
        $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $file): bool => ! $file->isDir() || ! in_array(substr($file->getPathname(), strlen($root) + 1), $skipped, true),
        ));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $this->sources[substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }

        return $this->sources;
    }
}
