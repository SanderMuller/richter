<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Changes\MigrationChanges;
use SanderMuller\Richter\Changes\RouteFileChanges;
use SanderMuller\Richter\Changes\ServiceProviderChange;

/**
 * Changed files a reader claims but whose effect on tests nothing traces.
 *
 * A route file, `bootstrap/app.php` and a migration are read for the guards and columns they lose
 * ({@see RouteFileChanges}, {@see MigrationChanges}), so they never reach the veto of
 * {@see UnreadFileImpact}. They seed nothing either, yet a route's URI or middleware decides what a
 * request test gets, and `RefreshDatabase` runs every migration before the tests run.
 *
 * A service provider is analysed as any other class under `app/`, but a test that boots the app runs
 * it without naming it ({@see ServiceProviderChange}).
 *
 * @internal
 */
final class UntracedFiles
{
    /** Files named in the reason before the rest collapses into a count, as {@see UnreadFileImpact} does. */
    private const int NAMED_FILES = 15;

    /**
     * @param  list<ChangedFileSymbols>  $changed
     * @return list<string> the reason that withdraws the selection, or none
     */
    public static function reasons(array $changed): array
    {
        $files = array_column(array_filter(
            $changed,
            static fn (ChangedFileSymbols $change): bool => $change->isServiceProvider || RouteFileChanges::handles($change->file) || MigrationChanges::handles($change->file),
        ), 'file');

        if ($files === []) {
            return [];
        }

        $shown = array_slice($files, 0, self::NAMED_FILES);
        $rest = count($files) - count($shown);

        return ['changed file(s) whose effect on tests is not traced: ' . implode(', ', $shown) . ($rest > 0 ? ", … and {$rest} more" : '')];
    }
}
