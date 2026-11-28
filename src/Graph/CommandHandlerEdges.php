<?php declare(strict_types=1);

namespace SanderMuller\Richter\Graph;

use LaraMint\LaravelBrain\Graph\Node;

/**
 * Brain folds a command's `handle()` into its `command::` node: the node takes the callees of
 * `handle()` as its own edges, and nothing leads from the class back to it. A change to the body of
 * `handle()` then reaches no command. This edge from each command node to its `handle()` closes that.
 *
 * @internal
 */
final class CommandHandlerEdges
{
    public const string TYPE = 'command-handler';

    /**
     * @param  array<Node>  $nodes  Brain's nodes
     * @param  array<string, string>  $canonical  Brain node id => canonical id
     * @return list<array{source: string, target: string, type: string}>
     */
    public static function from(array $nodes, array $canonical): array
    {
        $edges = [];

        foreach ($nodes as $node) {
            $class = $node->data['class'] ?? null;

            if ($node->type === 'command' && is_string($class) && $class !== '') {
                $edges[] = ['source' => $canonical[$node->id] ?? $node->id, 'target' => $class . '::handle', 'type' => self::TYPE];
            }
        }

        return $edges;
    }
}
