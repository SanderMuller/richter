<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use SanderMuller\Richter\Tracers\LivewireViews;

/**
 * The test files that name a Blade view, or a Livewire component that is a view of its own: a test can
 * render either one with no route and no class. A dotted name counts wherever it stands in quotes, since
 * a test can keep it in a data set. A plain word counts only in a call or a tag that renders a view.
 *
 * A regex scan.
 *
 * @internal
 */
final class ViewReferences
{
    private const string NAME_PATTERN = '/(?:(?:->|::)(?:test|view|make|mount|visit)|(?<![\w$>:])@?(?:view|livewire))\s*\(\s*[\'"]([\w.\/\-]+)[\'"]|<(?:livewire:|x-)([\w.\-]+)|[\'"]([\w\/\-]+(?:\.[\w\/\-]+)+)[\'"]/';

    /** @var array<string, array<string, true>> name, as {@see LivewireViews::key()} gives it => test files */
    private array $files = [];

    public function add(string $source, string $file): void
    {
        preg_match_all(self::NAME_PATTERN, $source, $matches);

        foreach (array_filter(array_merge(...array_slice($matches, 1)), static fn (string $name): bool => $name !== '') as $name) {
            $this->files[LivewireViews::key($name)][$file] = true;
        }
    }

    /**
     * @param  list<string>  $nodes  what changed, and what reaches the change
     * @return list<string>
     */
    public static function testsRendering(array $nodes, TestReferenceIndex $tests, SelectionProvenance $provenance): array
    {
        $selected = [];

        foreach ($nodes as $node) {
            $rendering = $tests->testsRendering($node);
            $provenance->referencingEntryPoint($rendering, $node);
            $selected = [...$selected, ...$rendering];
        }

        return $selected;
    }

    /** @return list<string> */
    public function naming(string $viewNode): array
    {
        if (! str_starts_with($viewNode, 'view::')) {
            return [];
        }

        return array_map(strval(...), array_keys(array_merge(...array_map(fn (string $name): array => $this->files[$name] ?? [], LivewireViews::namesOf($viewNode)))));
    }
}
