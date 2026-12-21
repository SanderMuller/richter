<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use ReflectionClass;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Support\LoadableClass;
use Throwable;

/**
 * A Livewire component whose class seed is complete for a change that pins to no member node.
 *
 * Only code that runs as the component reads its properties and its class declaration: its own
 * methods, its view, and the Livewire runtime that mounts it. Each of those runs through a route,
 * a view that embeds the component, or a test that names it. The class seed reaches every caller of
 * the class and its members, so a property or class-level change selects at least the tests that a
 * change to one of its methods selects.
 *
 * A subclass reads the properties of its parent through code that the parent's class seed does not
 * reach, so an abstract component, or one that an app class extends, does not count.
 *
 * @internal
 */
final class SelfContainedComponent
{
    private const string LIVEWIRE_COMPONENT = 'Livewire\\Component';

    /**
     * The file, when its coarse seed lowers the confidence: it seeds a class that is no self-contained
     * component.
     *
     * @param  list<string>  $coarse  the file's coarse seeds
     * @return list<ChangedFileSymbols>
     */
    public static function uncertain(ChangedFileSymbols $file, array $coarse, CodeGraph $graph): array
    {
        return $coarse !== [] && ! self::covers($file, $graph) ? [$file] : [];
    }

    /**
     * The changed files that are no self-contained component. Without a graph, every file.
     *
     * @param  list<ChangedFileSymbols>  $changed
     * @return list<ChangedFileSymbols>
     */
    public static function withoutComponents(array $changed, ?CodeGraph $graph): array
    {
        return $graph instanceof CodeGraph
            ? array_values(array_filter($changed, static fn (ChangedFileSymbols $file): bool => ! self::covers($file, $graph)))
            : $changed;
    }

    private static function covers(ChangedFileSymbols $file, CodeGraph $graph): bool
    {
        if ($file->fqcn === '' || ! LoadableClass::exists($file->fqcn) || in_array($file->fqcn, $graph->parentClasses(), strict: true)) {
            return false;
        }

        try {
            $class = new ReflectionClass($file->fqcn);

            return ! $class->isAbstract() && $class->isSubclassOf(self::LIVEWIRE_COMPONENT);
        } catch (Throwable) {
            return false;
        }
    }
}
