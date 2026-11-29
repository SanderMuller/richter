<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Closure;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Support\RichterConfig;

/**
 * For `--explain`: the tests that the application files in `withheldReaders` would add to the
 * selection. Each one runs through the analysis and the axes that a reader of a mapped file runs
 * through, one at a time, so that a test names the reader that reaches it. The verdict of that run
 * is not used: the selection it answers for was withdrawn.
 *
 * @phpstan-import-type UnreadImpact from UnreadFileImpact
 *
 * @internal
 */
final class WithheldReaders
{
    /**
     * @param  UnreadImpact  $unread
     * @param  bool  $explaining  whether `--explain` asked: the other callers do not pay for these walks
     * @param  Closure(): CodeGraph  $graph
     * @param  Closure(): ?FrontendTestIndex  $frontendTests
     * @return UnreadImpact the same impact, with what each such reader reaches added to `withheld`
     */
    public static function added(array $unread, bool $explaining, Closure $graph, string $head, Closure $frontendTests): array
    {
        if (! $explaining || ($unread['withheldReaders'] ?? []) === []) {
            return $unread;
        }

        $tests = TestReferenceIndex::forProject($graph());
        $frontend = $frontendTests();

        foreach ($unread['withheldReaders'] as $reader => $withheld) {
            $asMapped = ['selected' => [], 'vetoed' => [], 'readers' => [$reader => array_map(static fn (array $entry): array => ['file' => $entry['file'], 'via' => $entry['via']], $withheld)]];
            $changes = UnreadFileImpact::readersAsChanges($asMapped, [], $graph());
            $analysis = new ImpactAnalyzer($graph())->detectChanges(
                $changes,
                payloadParityEnabled: false,
                attributionEnabled: false,
                runtimeEvidenceRoot: RichterConfig::runtimeEvidenceRoot($head),
            );
            $selection = AffectedTests::select($analysis, $changes, $tests, [], $graph(), $frontend, unread: $asMapped);

            foreach ([...$selection['tests'], ...$selection['frontendTests']] as $test) {
                $unread['withheld'][$test] = [...$unread['withheld'][$test] ?? [], ...$withheld];
            }
        }

        return $unread;
    }
}
