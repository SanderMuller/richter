<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

use SanderMuller\Richter\Analysis\ImpactAnalyzer;
use SanderMuller\Richter\Tracers\PolicyChecks;

/**
 * Splits the association surfaces a report lists into the ones worth a reader's eye and the ones that
 * only say "this class is in a registry".
 *
 * Every entry in that section is context rather than reach, but they are not equally weak, and a flat
 * list spends the reader's attention as though they were. A `model-relationship` or a `model-to-policy`
 * link names ONE model or policy: it says something true of this change and not of every other change
 * to a sibling. A `config-registry-fanout` names no single class — the surfaces behind it are identical
 * for every class the registry lists, which is precisely why the edge is excluded from reach in the
 * first place ({@see ImpactAnalyzer::ASSOCIATION_EDGE_TYPES}). Fifty of those are one fact about a
 * registry, not fifty facts about the diff. An ability check whose policy is not known is the same:
 * it leads to every policy that has the ability ({@see PolicyChecks}).
 *
 * The weakest link on a path decides: a surface whose path carries a fan-out hop collapses under the
 * single cause it shares, and only surfaces reached entirely by named links stay in front of the
 * reader. Nothing is dropped: a caller that collapses a group still prints its count,
 * because a section that silently shortened itself would be the falsely-reassuring report this package
 * refuses to write.
 *
 * A surface with no recorded reason stays with the discriminating group. Absence of a reason is not
 * evidence of a weak one, and hiding what the walk could not classify is the wrong direction to fail.
 *
 * @internal
 */
final class AssociationSurfaces
{
    /** The edge types that name no single class. An enumerated `config-registry` read is a real call, so it is not one. */
    public const array FANOUT_EDGE_TYPES = ['config-registry-fanout', PolicyChecks::POSSIBLE];

    /**
     * @param  list<string>  $surfaces  the reported association entry points
     * @param  array<string, list<string>>  $via  surface => the association edge types on the path the surface DEPENDS on; a fan-out is named only where it is required
     * @return array{0: list<string>, 1: list<string>} the discriminating surfaces, then the ones
     *                                                reached only by a fan-out
     */
    public static function partition(array $surfaces, array $via): array
    {
        $discriminating = [];
        $fanoutOnly = [];

        foreach ($surfaces as $surface) {
            $reasons = $via[$surface] ?? [];

            // CONTAINS, not equals. A fan-out hop anywhere on the path means the identical path
            // exists for every class the registry names, so the surface cannot tell one of them from
            // another — a named relation further along does not restore what the fan-out destroyed.
            // Keying on `=== ['config-registry-fanout']` instead put 42 of 44 surfaces back inline on a
            // real admin-panel application, because most of those paths carry a model relation too.
            if (array_intersect(self::FANOUT_EDGE_TYPES, $reasons) !== []) {
                $fanoutOnly[] = $surface;

                continue;
            }

            $discriminating[] = $surface;
        }

        return [$discriminating, $fanoutOnly];
    }
}
