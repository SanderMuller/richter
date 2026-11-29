<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use Closure;
use SanderMuller\Richter\Graph\BladeViews;
use SanderMuller\Richter\Tracers\FeatureGateChecker;

/**
 * The diff loop's dispatch for the changed files no hazard lane reaches — a route file, the
 * middleware-group bootstrap, a migration, a Blade view. Each has its own collaborator; this picks
 * between them. A migration is PHP, but its anonymous class is invisible to the lanes' class-like
 * gate, so it belongs to this dispatch too.
 *
 * Separate from {@see ChangedSymbols} because that class's diff loop sits at its complexity ceiling,
 * and because the choice is genuinely one concern: which non-class file kind is this, and who reads it.
 *
 * @internal
 */
final class NonPhpFileChange
{
    /**
     * A route file or migration the diff renamed to a path no reader here claims, read as the
     * deletion it is from the old path. The new path is still sorted by the caller. A copy carries
     * an old path too, and its source still exists at head, so it is no deletion.
     *
     * @param  Closure(): ?string  $baseSrc  the old path's source at the base
     * @param  Closure(): ?string  $headSrc  the old path's source at head, null when it is gone
     * @return list<ChangedFileSymbols> the deletion, or none
     */
    public static function renamedAway(string $file, string $oldPath, Closure $baseSrc, Closure $headSrc): array
    {
        if ($oldPath === $file || self::claims($file) || ! self::claims($oldPath) || $headSrc() !== null) {
            return [];
        }

        return match (true) {
            RouteFileChanges::handles($oldPath) => [RouteFileChanges::resolve($oldPath, null, $baseSrc(), isNew: false, hasAdditions: false)],
            MigrationChanges::handles($oldPath) => [MigrationChanges::resolve($oldPath, null, $baseSrc(), isNew: false, hasAdditions: false)],
            default => [],
        };
    }

    private static function claims(string $file): bool
    {
        return RouteFileChanges::handles($file) || MigrationChanges::handles($file);
    }

    /**
     * Null when no reader here claims the file — the caller's signal to keep looking.
     *
     * The two sources are resolved LAZILY. Most changed files reach this dispatch and are claimed by
     * nothing, and each source costs a `git show`; reading them up front would spend two subprocesses
     * per unrelated file in the diff.
     *
     * @param  Closure(): ?string  $headSrc
     * @param  Closure(): ?string  $baseSrc
     * @param  bool  $hasAdditions  whether the diff adds lines, which proves the file exists at head
     */
    public static function resolve(string $file, Closure $headSrc, Closure $baseSrc, bool $isNew, bool $hasAdditions, FrontendChanges $frontend, FeatureGateChecker $gates): ?ChangedFileSymbols
    {
        if (RouteFileChanges::handles($file)) {
            return RouteFileChanges::resolve($file, $headSrc(), $baseSrc(), $isNew, $hasAdditions);
        }

        if (MigrationChanges::handles($file)) {
            return MigrationChanges::resolve($file, $headSrc(), $baseSrc(), $isNew, $hasAdditions);
        }

        if (BladeViews::seedForChangedFile($file) === null) {
            return null;
        }

        return BladeViewChange::resolve($file, $headSrc(), $baseSrc(), $frontend, $gates);
    }
}
