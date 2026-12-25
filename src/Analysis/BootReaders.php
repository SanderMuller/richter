<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Closure;
use SanderMuller\Richter\Changes\ClassSources;
use SanderMuller\Richter\Changes\MemberResolver;
use SanderMuller\Richter\Changes\ServiceProviderChange;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\Fqcn;
use SanderMuller\Richter\Support\FrameworkHooks;

/**
 * The files that name a changed file, sorted by what the analysis can do with each: analyse it as if
 * it had changed, or withdraw the selection.
 *
 * Every test that boots the app runs the service providers, and most of those tests do not name
 * them. So a file that a provider runs reaches tests that nothing lists: the provider itself, a trait
 * it uses, and a class its code calls, at any distance. The whole file counts, whichever method the
 * provider calls. A class that a provider only names, as in `bind(Foo::class)`, runs later: a class
 * that it names for the framework to call at once, as in `call([Foo::class, 'bar'])`, is not found.
 *
 * @phpstan-import-type UnreadBlocker from UnreadFileImpact
 *
 * @internal
 */
final class BootReaders
{
    /** The edges that say one member runs another, or that a class holds the member or the trait. */
    private const array RUNS = [
        'static-call', 'instance-call', 'facade-resolves-to', 'action-to-action', 'constructs', FrameworkHooks::BUILDS_SELF, 'hook',
        'inherits', 'override', 'uses-trait', 'declares',
    ];

    /** @var array<string, bool> an app class => whether it is a service provider */
    private array $providers = [];

    /** @var Closure(string, bool): ?string */
    private readonly Closure $classSource;

    /**
     * @param  Closure(): CodeGraph  $graph
     * @param  Closure(string): ?string  $sourceOf  a file's source on disk, or null when it is gone
     */
    public function __construct(private readonly Closure $graph, private readonly Closure $sourceOf)
    {
        $this->classSource = ClassSources::reader($sourceOf, $sourceOf);
    }

    /**
     * The readers to analyse as changed, and the ones that withdraw the selection. A reader that a
     * provider runs is in both lists: the tests it reaches are withheld through it.
     *
     * @param  list<string>  $readers
     * @param  list<string>  $inComments  the readers that name the file only in a comment; empty for a seeder
     * @param  array<string, list<string>>  $closely  the readers under `app/` whose code can read or run
     *   the file => their constants that name it, for a provider that reads only the constant
     * @return array{list<string>, list<UnreadBlocker>}
     */
    public function sort(array $readers, array $inComments, array $closely): array
    {
        $analysable = [];
        $blockers = [];

        foreach ($readers as $reader) {
            $provider = isset($closely[$reader]) ? $this->providerRunning($reader, $closely[$reader]) : null;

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
     * A class under `app/` always can. Every node of an application class that is in an edge carries
     * its file, so a file the graph holds no node for is one nothing in the graph calls: it reaches
     * no entry point there, and the tests that import its class are still selected by name. A route
     * file or a view needs its nodes. Any other file has none: another config file, or a file of
     * functions under `app/`, whose callers the graph does not hold.
     */
    private function canBeAnalysed(string $reader): bool
    {
        return (str_starts_with($reader, 'app/') && str_ends_with($reader, '.php') && MemberResolver::resolve(($this->sourceOf)($reader) ?? '')['classRanges'] !== [])
            || ($this->graph)()->nodesAndEdgelessEntryPointsIn($reader) !== [];
    }

    /**
     * The file of the nearest service provider that runs the reader when the app boots, or null.
     *
     * @param  list<string>  $constants  the constants of the reader that count when a provider reads them
     */
    private function providerRunning(string $reader, array $constants): ?string
    {
        $class = Fqcn::fromPath($reader);

        if ($this->isProvider($class)) {
            return $reader;
        }

        $constants = array_map(static fn (string $name): string => "{$class}::{$name}", $constants);

        $graph = ($this->graph)();
        $queue = array_map(static fn (string $node): array => ['node' => $node, 'overridden' => false], $graph->nodesDefinedIn($reader));
        $seen = [];

        for ($head = 0; isset($queue[$head]); ++$head) {
            ['node' => $node, 'overridden' => $overridden] = $queue[$head];
            $class = explode('::', $node, 2)[0];

            if ($this->isProvider($class)) {
                return 'app/' . AppNamespace::relativePath($class) . '.php';
            }

            foreach ($graph->edgesTo($node) as $hop) {
                $next = ['node' => $hop['node'], 'overridden' => $hop['via'] === 'override'];
                $key = $next['node'] . ($next['overridden'] ? '|overridden' : '');
                $follows = $hop['via'] === 'references-constant'
                    ? in_array($node, $constants, true)
                    : in_array($hop['via'], self::RUNS, true) && (! $overridden || ! $this->runsTheParentOnly($node, $hop));

                if ($follows && ! isset($seen[$key])) {
                    $seen[$key] = true;
                    $queue[] = $next;
                }
            }
        }

        return null;
    }

    /**
     * Whether an edge into a method that the reader overrides leads to code that does not run the
     * override: `parent::handle()` in another child, or the class that declares the method.
     *
     * @param  array{node: string, via: string}  $hop
     */
    private function runsTheParentOnly(string $node, array $hop): bool
    {
        return $hop['via'] === 'declares'
            || ($hop['via'] === 'static-call' && strstr($hop['node'], '::') === strstr($node, '::'));
    }

    private function isProvider(string $class): bool
    {
        return $this->providers[$class] ??= ServiceProviderChange::declaresProvider(($this->classSource)($class, false) ?? '', false, $this->classSource);
    }
}
