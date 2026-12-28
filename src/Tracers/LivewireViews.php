<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use SanderMuller\Richter\Graph\BladeViews;

/**
 * The Livewire components that are a Blade view with an anonymous class in it, or a Volt component. They
 * have no app class, so their name leads to a view: `profile.edit-form` to `livewire/profile/edit-form`
 * or `components/profile/edit-form`.
 *
 * Names are compared as {@see BladeViews} writes them in a node id, because that is all a reached view has.
 *
 * @internal
 */
final class LivewireViews
{
    /** The directories of `resources/views` where Livewire looks for a component by default. */
    private const string LOCATIONS = '/^(?:livewire|components)\./';

    /** Livewire puts an optional ⚡ before the name of the file. A node id has an underscore for each byte of it. */
    private const string BOLT = '/(^|\.)(?:_{3}|_{6})(?=[^._][^.]*$)/';

    /** What makes a view a component on its own. */
    private const string COMPONENT_SOURCE = '/\bnew\b(?:\s*#\[.*?\])*\s*(?:readonly\s+)?class\b|\bLivewire\\\\Volt\\\\/s';

    /**
     * The names that code can render the view by: its own, and those as a component.
     *
     * @return list<string> each as {@see key()} gives it
     */
    public static function namesOf(string $viewNode): array
    {
        $view = substr($viewNode, strlen(BladeViews::nodeId('')));
        $component = preg_replace([self::LOCATIONS, self::BOLT], ['', '$1'], $view, count: $replaced);

        if (! is_string($component) || $replaced === 0) {
            return [$view];
        }

        // `counter/index` and `counter/counter` are the component `counter` too.
        $short = (string) preg_replace('/(^|\.)([^.]+)\.(?:index|\2)$/', '$1$2', $component);

        return array_values(array_unique([$view, $component, $short]));
    }

    /** A name in code, in the form of {@see namesOf()}. */
    public static function key(string $name): string
    {
        return substr(BladeViews::nodeId($name), strlen(BladeViews::nodeId('')));
    }

    public static function isComponent(string $source): bool
    {
        return preg_match(self::COMPONENT_SOURCE, $source) === 1;
    }
}
