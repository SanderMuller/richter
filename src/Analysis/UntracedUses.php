<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Graph\BladeViews;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\ComposerAutoloadPaths;

/**
 * Whether the application uses a method name in a place where the graph shows no call to a method of
 * that name.
 *
 * The graph leaves out a call on a value it cannot type, such as `$post->summary()` in a Blade view
 * or on an untyped local. A test that runs such a place runs the method, and neither the graph nor
 * the test names it. So a method name is safe to ask a test for only when there is no such place.
 *
 * A place calls the name on an object or a class, or holds it as a quoted string. A method with an
 * edge to a method of that name is explained, on any class: a call to another class's `summary()` is
 * not a call to this one. The same holds for a view or a route file with such an edge. Comments do not
 * count. Tests do not either, because a test that uses the name is selected for that.
 *
 * The answer is per method. A method that calls one `summary()` the graph shows and another it does
 * not counts as explained, so that second call stays unseen.
 *
 * @internal
 */
final class UntracedUses
{
    /** A method call on an object or a class, a callable string such as `Post::summary`, or a quoted word. */
    private const string USE = '/(?:->|::|@)\s*(\w+)\s*[(\'"]|([\'"])(\w+)\2/';

    /** A method call on a value, or a callable array such as `[$post, 'summary']`. */
    private const string CALL = '/->\s*(\w+)\s*\(|,\s*([\'"])(\w+)\2\s*\]/';

    /** @var array<string, list<string>>|null name => the files that use it, the tests left out */
    private ?array $filesByName = null;

    /** @var array<string, bool> */
    private array $answers = [];

    /** @var array<string, array<string, true>> name => the nodes with an edge to a method of the name */
    private array $callers = [];

    public function __construct(private readonly ?CodeGraph $graph, private readonly string $projectRoot) {}

    public function hasUseOf(string $name): bool
    {
        return $this->answers["use {$name}"] ??= $this->read($name, self::USE);
    }

    /** Leaves out a static call, which names its class, and a quoted word, which can mean something else. */
    public function hasCallOf(string $name): bool
    {
        return $this->answers["call {$name}"] ??= $this->read($name, self::CALL);
    }

    /** Without a graph no use is explained. */
    private function read(string $name, string $pattern): bool
    {
        if (! $this->graph instanceof CodeGraph) {
            return true;
        }

        $graph = $this->graph;
        $this->filesByName ??= $this->index();
        $callers = $this->callers[$name] ??= $this->callersOf($name, $graph);

        return array_any($this->filesByName[$name] ?? [], fn (string $file): bool => in_array($name, $this->namesIn($this->unexplained($file, $callers, $graph), $pattern), strict: true));
    }

    /**
     * The source of the file without its comments and without the methods that the graph explains.
     *
     * @param  array<string, true>  $callers
     */
    private function unexplained(string $file, array $callers, CodeGraph $graph): string
    {
        $source = (string) file_get_contents("{$this->projectRoot}/{$file}");
        $classLikes = new NodeFinder()->findInstanceOf(AppFiles::parseResolved($source) ?? [], ClassLike::class);

        if ($classLikes === [] && array_any([(string) BladeViews::seedForChangedFile($file), ...$graph->nodesDefinedIn($file)], static fn (string $node): bool => isset($callers[$node]))) {
            return '';
        }

        $lines = explode("\n", $source);

        foreach ($classLikes as $classLike) {
            foreach ($classLike->getMethods() as $method) {
                if (isset($callers["{$classLike->namespacedName?->toString()}::{$method->name->toString()}"])) {
                    $lines = array_replace($lines, array_fill($method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1, ''));
                }
            }
        }

        return $this->withoutComments(implode("\n", $lines));
    }

    /** @return array<string, list<string>> */
    private function index(): array
    {
        $index = [];

        foreach (SourceMentions::files($this->projectRoot, ComposerAutoloadPaths::in($this->projectRoot)) as $file) {
            foreach (str_starts_with($file, 'tests/') ? [] : $this->namesIn((string) file_get_contents("{$this->projectRoot}/{$file}"), self::USE) as $name) {
                $index[$name][] = $file;
            }
        }

        return $index;
    }

    /** @return list<string> */
    private function namesIn(string $source, string $pattern): array
    {
        preg_match_all($pattern, $source, $matches);

        return array_values(array_unique(array_filter([...$matches[1], ...$matches[3]], static fn (string $name): bool => $name !== '')));
    }

    /** @return array<string, true> the nodes with an edge to a method of the name */
    private function callersOf(string $name, CodeGraph $graph): array
    {
        $callers = [];

        // One method at a time: a walk from all of them leaves out a `summary()` that calls another one.
        foreach ($graph->nodes() as $node) {
            if (str_ends_with($node, "::{$name}")) {
                $callers += array_fill_keys(array_column($graph->callersOf([$node], 1, CodeGraph::STRUCTURAL_EDGE_TYPES), 'node'), true);
            }
        }

        return $callers;
    }

    /** A Blade comment stays: it is no PHP comment, and a use too many only keeps a test too many. */
    private function withoutComments(string $source): string
    {
        $tokens = array_filter(token_get_all($source), static fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true));

        return implode('', array_map(static fn (array|string $token): string => is_array($token) ? $token[1] : $token, $tokens));
    }
}
