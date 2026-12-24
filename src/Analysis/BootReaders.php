<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Closure;
use SanderMuller\Richter\Changes\ClassSources;
use SanderMuller\Richter\Changes\ServiceProviderChange;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\Fqcn;

/**
 * The files that name a changed file, sorted by what the analysis can do with each: analyse it as if
 * it had changed, or withdraw the selection.
 *
 * Every test that boots the app runs the service providers, and most of those tests do not name
 * them. So a file that a provider runs reaches tests that nothing lists: the provider itself, a trait
 * it uses, and a class its code calls, at any distance. The whole file counts, whichever method the
 * provider calls. A class that a provider only names, as in `bind(Foo::class)`, runs later.
 *
 * @phpstan-import-type UnreadBlocker from UnreadFileImpact
 *
 * @internal
 */
final class BootReaders
{
    /** The edges that say one member runs another, or that a class holds the member or the trait. */
    private const array RUNS = ['static-call', 'instance-call', 'action-to-action', 'constructs', 'hook', 'inherits', 'uses-trait', 'declares'];

    /** @var array<string, bool> an app class => whether it is a service provider */
    private array $providers = [];

    /** @var Closure(string, bool): ?string */
    private readonly Closure $classSource;

    /**
     * @param  Closure(): CodeGraph  $graph
     * @param  Closure(string): ?string  $sourceOf  a file's source on disk, or null when it is gone
     */
    public function __construct(private readonly Closure $graph, Closure $sourceOf)
    {
        $this->classSource = ClassSources::reader($sourceOf, $sourceOf);
    }

    /**
     * The readers to analyse as changed, and the ones that withdraw the selection. A reader that a
     * provider runs is in both lists: the tests it reaches are withheld through it.
     *
     * @param  list<string>  $readers
     * @param  list<string>  $inComments  the readers that name the file only in a comment
     * @param  list<string>  $closely  the readers under `app/` whose code names this file, and not only
     *   something that looks like it
     * @return array{list<string>, list<UnreadBlocker>}
     */
    public function sort(array $readers, array $inComments, array $closely): array
    {
        $analysable = [];
        $blockers = [];

        foreach ($readers as $reader) {
            $provider = in_array($reader, $closely, true) ? $this->providerRunning($reader) : null;

            if ($provider !== null) {
                $blockers[] = ['file' => $reader, 'cause' => 'provider', 'provider' => $provider];
            }

            if ($this->canBeAnalysed($reader)) {
                $analysable[] = $reader;
            } elseif (! in_array($reader, $inComments, true)) {
                $blockers[] = ['file' => $reader, 'cause' => 'reader'];
            }
        }

        return [$analysable, $blockers];
    }

    /**
     * Whether a reader can be analysed as changed.
     *
     * A PHP file under `app/` always can. Every node of an application class that is in an edge
     * carries its file, so a file the graph holds no node for is one nothing in the graph calls: it
     * reaches no entry point there, and the tests that import its class are still selected by name. A
     * route file or a view needs its nodes, and any other file (another config file) has none.
     */
    private function canBeAnalysed(string $reader): bool
    {
        return (str_starts_with($reader, 'app/') && str_ends_with($reader, '.php')) || ($this->graph)()->nodesAndEdgelessEntryPointsIn($reader) !== [];
    }

    /** The file of the nearest service provider that runs the reader when the app boots, or null. */
    private function providerRunning(string $reader): ?string
    {
        if ($this->isProvider(Fqcn::fromPath($reader))) {
            return $reader;
        }

        $graph = ($this->graph)();
        $queue = $graph->nodesDefinedIn($reader);
        $seen = array_fill_keys($queue, true);

        for ($head = 0; isset($queue[$head]); ++$head) {
            $class = explode('::', $queue[$head], 2)[0];

            if (AppNamespace::isInApp($class) && $this->isProvider($class)) {
                return 'app/' . AppNamespace::relativePath($class) . '.php';
            }

            foreach ($graph->edgesTo($queue[$head]) as $hop) {
                if (! isset($seen[$hop['node']]) && in_array($hop['via'], self::RUNS, true)) {
                    $seen[$hop['node']] = true;
                    $queue[] = $hop['node'];
                }
            }
        }

        return null;
    }

    private function isProvider(string $class): bool
    {
        return $this->providers[$class] ??= ServiceProviderChange::declaresProvider(($this->classSource)($class, false) ?? '', false, $this->classSource);
    }
}
