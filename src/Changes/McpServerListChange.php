<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Tracers\McpServerTracer;

/**
 * A change to the `$tools`, `$resources` or `$prompts` list of a `laravel/mcp` server.
 *
 * A property has no graph node, so the change read as a coarse class seed and withdrew the
 * selection at low confidence. The list decides what the server runs, so the change reaches what
 * reaches the server: its `mcp::` node ({@see McpServerTracer}) and the route in front of it. A
 * class that is no registered server has no such node, and the change then stays unplaced.
 *
 * Only on a final class: a subclass that inherits the list would run the change through a server
 * node this does not seed.
 *
 * A change to the server's own `laravel/mcp` attributes, such as `#[Version]` or `#[Instructions]`,
 * reaches the same node: the server reads them when a client connects
 * ({@see McpMetadataChange::serverMetadataChanged()}).
 *
 * @internal
 */
final class McpServerListChange
{
    private const array LISTS = ['tools', 'resources', 'prompts'];

    /**
     * The members without the changed lists, the server node that stands for them, and whether the
     * change is cosmetic: no member and no seed left. Unchanged when the class is not final or
     * changed neither a list nor its metadata attributes. A new file (no base) has no metadata edit.
     *
     * @param  list<MemberChange>  $members
     * @return array{members: list<MemberChange>, seeds: list<string>, cosmeticOnly: bool}
     */
    public static function split(array $members, string $fqcn, string $headSrc, ?string $baseSrc): array
    {
        $isList = static fn (MemberChange $member): bool => $member->kind === MemberChange::KIND_PROPERTY && in_array($member->name, self::LISTS, true);

        if ($baseSrc !== null && McpMetadataChange::serverMetadataChanged($headSrc, $baseSrc)) {
            return ['members' => array_values(array_filter($members, static fn (MemberChange $member): bool => ! $isList($member))), 'seeds' => [McpServerTracer::NODE_PREFIX . $fqcn], 'cosmeticOnly' => false];
        }

        if (! array_any($members, $isList) || ! str_contains($headSrc, 'Laravel\\Mcp\\')) {
            return ['members' => $members, 'seeds' => [], 'cosmeticOnly' => $members === []];
        }

        $classes = new NodeFinder()->findInstanceOf(AppFiles::parseResolved($headSrc) ?? [], Class_::class);

        if (count($classes) !== 1 || ! $classes[0]->isFinal()) {
            return ['members' => $members, 'seeds' => [], 'cosmeticOnly' => false];
        }

        return [
            'members' => array_values(array_filter($members, static fn (MemberChange $member): bool => ! $isList($member))),
            'seeds' => [McpServerTracer::NODE_PREFIX . $fqcn],
            'cosmeticOnly' => false,
        ];
    }
}
