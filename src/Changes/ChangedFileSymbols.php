<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use SanderMuller\Richter\Analysis\AddedInterfaces;
use SanderMuller\Richter\Analysis\Hazard;
use SanderMuller\Richter\Analysis\HazardFindings;
use SanderMuller\Richter\Analysis\Hazards\GuardArrival;
use SanderMuller\Richter\Analysis\Hazards\HazardLanes;
use SanderMuller\Richter\Analysis\ImpactAnalyzer;
use SanderMuller\Richter\Analysis\PayloadParityChecker;
use SanderMuller\Richter\Analysis\ResourceKeyParser;
use SanderMuller\Richter\Analysis\SentFields;

/**
 * The member-level change set for one changed PHP file. `cosmeticOnly` files seed nothing; a file
 * with no resolvable member change but a real non-resolvable one (enum case / constant / property /
 * class modifier) drives the coarse, low-confidence class seed in {@see ImpactAnalyzer}.
 *
 * A changed file with no PHP members — a Blade view — instead carries `directSeeds`: graph node ids
 * to seed verbatim (its `view::…` node). Such a file is always a real, precise change, never additive.
 */
final readonly class ChangedFileSymbols
{
    /**
     * @param  list<MemberChange>  $members
     * @param  list<string>  $directSeeds  graph node ids to seed as-is (changed Blade views, frontend-referenced routes); empty for PHP files
     * @param  list<string>  $findings  advisory notes about the changed source itself (e.g. an eager-load string matching no relation)
     * @param  bool  $unresolvedFrontendReferences  a frontend file contained endpoint references the
     *   scan could not resolve (a dynamic route() argument, an unmatched Wayfinder import) — the
     *   file must read as UNRESOLVED, never as "touches nothing"
     * @param  list<string>  $modelFieldSet  a changed `app/Models` file's head-side `$fillable`/`$casts`/`casts()`
     *   field union — the {@see PayloadParityChecker} denominator; empty
     *   for a non-model file, a new model file, or an unreadable base
     * @param  list<string>  $addedModelFields  the subset of `$modelFieldSet` added by this diff (present
     *   at head, absent at base) — the check's trigger; empty unless the file is an existing model
     *   whose base source was readable
     * @param  bool  $isNewFile  the diff's old side was `/dev/null` — a genuinely new file, which is a
     *   real change even though every member of it reads as added ({@see hasOnlyAdditiveOrCosmeticChanges()})
     * @param  list<string>  $removedResourceKeys  a changed resource file's `toArray()` keys present at
     *   base and absent at head, strict-mode-parsed ({@see ResourceKeyParser}) —
     *   the consumer-parity lane's trigger; empty for a non-resource file, a new file, an unreadable
     *   base, or a `null` strict parse on either side
     * @param  list<string>  $addedResourceKeys  the inverse diff (head − base), feeding the finding's
     *   rename hint; same emptiness rules as `$removedResourceKeys`
     * @param  list<string>  $removedRequestFields  a changed form-request file's `rules()` field names
     *   present at base and absent at head ({@see RequestFieldParser}) — the request-parity lane's
     *   trigger, with the same emptiness rules as `$removedResourceKeys`
     * @param  array<string, array{0: list<string>, 1: list<string>}>  $inlineRequestFields  the same
     *   diff for validation written inline in a method (`$request->validate([...])`), keyed by the
     *   fully qualified member id so a controller's several actions — and two classes in one file —
     *   stay apart
     * @param  list<string>  $addedRequestFields  the inverse diff (head − base), feeding that finding's
     *   rename hint
     * @param  list<Hazard>  $hazards  this file's change hazards, already parsed from both sides by
     *   {@see HazardLanes} — source text is not carried, so a lane that ran later would have nothing
     *   left to compare. Still unfiltered: {@see HazardFindings} runs the whole-diff
     *   moved-not-removed guard over them.
     * @param  list<string>  $addedHazardTokens  the guard tokens this file ADDED, which suppress a
     *   matching removal reported by any other file in the same diff
     */
    public function __construct(
        public string $file,
        public string $fqcn,
        public array $members,
        public bool $cosmeticOnly,
        public array $directSeeds = [],
        public array $findings = [],
        public bool $unresolvedFrontendReferences = false,
        public array $modelFieldSet = [],
        public array $addedModelFields = [],
        public bool $isNewFile = false,
        public array $removedResourceKeys = [],
        public array $addedResourceKeys = [],
        public array $removedRequestFields = [],
        public array $addedRequestFields = [],
        public array $inlineRequestFields = [],
        public array $hazards = [],
        public array $addedHazardTokens = [],
        /** @var array<string, array<string, list<string>>> `Fqcn->property` => style => site, for the members this diff changed */
        public array $siblingReads = [],
        /** @var array<string, list<string>> route node the head still calls => send-shaped field names a changed frontend file sent at base and no longer sends ({@see SentFields}); empty when either side is missing or the head sends opaquely */
        public array $droppedSentFields = [],
        /** @var list<GuardArrival> where this file gained a guard, so a removal it answers can name the place */
        public array $guardArrivals = [],
        /** @var list<string> the `richter.tests.tooling_attributes` entries whose attributes this diff changed ({@see ToolingAttributes}) */
        public array $toolingAttributes = [],
        /** @var bool whether the diff changed only listed attributes, their imports and blank lines, so the tests that run the tool stand in for the tests that import the class */
        public bool $onlyToolingAttributes = false,
        /** @var bool whether the diff deletes this PHP file, so its members are all removed */
        public bool $isDeletedFile = false,
        /** @var bool whether the diff changes a service provider under `app/`, and not only its comments, formatting or listed attributes ({@see ServiceProviderChange}) */
        public bool $isServiceProvider = false,
    ) {}

    /**
     * The same change, also seeding the given graph nodes, and never cosmetic. For a file that has
     * to be walked from more than its changed members: one that reads a changed config key in
     * another member than the diff touched.
     *
     * @param  list<string>  $seeds
     */
    public function alsoSeeding(array $seeds): self
    {
        return $this->copy($this->members, array_values(array_unique([...$this->directSeeds, ...$seeds])));
    }

    /**
     * The same file with no member change, for a deleted class that nothing can still reach
     * ({@see DeletedClass}), and for a service provider whose code is the same on both sides
     * ({@see ServiceProviderChange}). It keeps its direct seeds and what every other lane read.
     */
    public function withoutMembers(): self
    {
        return $this->copy([], $this->directSeeds);
    }

    /** The same change, marked as a change to a service provider, and never cosmetic ({@see ServiceProviderChange}). */
    public function asServiceProvider(): self
    {
        return $this->copy($this->members, $this->directSeeds, isServiceProvider: true);
    }

    /**
     * The same change, with the given removed enum cases marked as read by no code
     * ({@see RemovedEnumCase}).
     *
     * @param  list<string>  $cases
     */
    public function withUnreadCases(array $cases): self
    {
        return $this->copy(array_map(
            static fn (MemberChange $member): MemberChange => $member->kind === MemberChange::KIND_ENUM_CASE && $member->change === MemberChange::CHANGE_REMOVED && in_array($member->name, $cases, strict: true)
                ? new MemberChange($member->name, $member->kind, $member->change, $member->resolvable, unread: true)
                : $member,
            $this->members,
        ), $this->directSeeds);
    }

    /** The same change, with the class declaration marked as settled: it only gained interfaces that no application code checks for ({@see AddedInterfaces}). */
    public function withSettledDeclaration(): self
    {
        return $this->copy(array_map(
            static fn (MemberChange $member): MemberChange => $member->addedInterfaces === []
                ? $member
                : new MemberChange($member->name, $member->kind, $member->change, $member->resolvable, addedInterfaces: $member->addedInterfaces, settled: true),
            $this->members,
        ), $this->directSeeds);
    }

    /**
     * @param  list<MemberChange>  $members
     * @param  list<string>  $directSeeds
     */
    private function copy(array $members, array $directSeeds, ?bool $isServiceProvider = null): self
    {
        return new self(
            $this->file,
            $this->fqcn,
            $members,
            cosmeticOnly: false,
            directSeeds: $directSeeds,
            findings: $this->findings,
            unresolvedFrontendReferences: $this->unresolvedFrontendReferences,
            modelFieldSet: $this->modelFieldSet,
            addedModelFields: $this->addedModelFields,
            isNewFile: $this->isNewFile,
            removedResourceKeys: $this->removedResourceKeys,
            addedResourceKeys: $this->addedResourceKeys,
            removedRequestFields: $this->removedRequestFields,
            addedRequestFields: $this->addedRequestFields,
            inlineRequestFields: $this->inlineRequestFields,
            hazards: $this->hazards,
            addedHazardTokens: $this->addedHazardTokens,
            siblingReads: $this->siblingReads,
            droppedSentFields: $this->droppedSentFields,
            guardArrivals: $this->guardArrivals,
            toolingAttributes: $this->toolingAttributes,
            isDeletedFile: $this->isDeletedFile,
            isServiceProvider: $isServiceProvider ?? $this->isServiceProvider,
        );
    }

    /** @return list<MemberChange> */
    public function resolvableMembers(): array
    {
        return array_values(array_filter(
            $this->members,
            static fn (MemberChange $member): bool => $member->resolvable && ! $member->reachesNothing(),
        ));
    }

    /**
     * Has a non-additive change the graph cannot pin to a member node — the trigger for the
     * coarse, MEDIUM-capped class seed.
     */
    public function needsCoarseSeed(): bool
    {
        return $this->unpinnableMembers() !== [];
    }

    /**
     * The members that trigger the coarse seed: changed, not merely added, and with no member node for
     * the graph to pin them to.
     *
     * Expressed as the list rather than as a second copy of the predicate, and {@see needsCoarseSeed()}
     * now asks it, so the two cannot drift. The reason `richter:affected-tests` prints for a
     * low-confidence run names these, because a bare "a changed member could not be pinned" leaves a
     * reader with nothing to look at — no member, no file, no way to judge whether the veto is right.
     * The KIND is the actionable half: a property or a class-level modifier has no member node by
     * design ({@see MemberChange}), so there is nothing in the code to change to clear it.
     *
     * @return list<MemberChange>
     */
    public function unpinnableMembers(): array
    {
        if ($this->cosmeticOnly) {
            return [];
        }

        return array_values(array_filter(
            $this->members,
            static fn (MemberChange $member): bool => ! $member->isAdditive() && ! $member->resolvable,
        ));
    }

    /**
     * The members of the coarse seed that leave the selection uncertain.
     *
     * @return list<MemberChange>
     */
    public function uncertainMembers(): array
    {
        return array_values(array_filter($this->unpinnableMembers(), static fn (MemberChange $member): bool => ! $member->settled));
    }

    public function hasOnlyAdditiveOrCosmeticChanges(): bool
    {
        // A genuinely new file is never "additive with no impact". Its members all read CHANGE_ADDED
        // for one reason only — there is no base side to diff them against — but the class itself is
        // new: it can be an entry surface (a command, job, listener) and it can reach existing code.
        // Checked first, so a new file with no members at all (a marker interface, an empty class),
        // which classifies `cosmeticOnly`, is covered too.
        if ($this->isNewFile) {
            return false;
        }

        if ($this->directSeeds !== [] || $this->unresolvedFrontendReferences) {
            return false;
        }

        if ($this->cosmeticOnly) {
            return true;
        }

        return array_all($this->members, static fn (MemberChange $member): bool => $member->reachesNothing());
    }
}
