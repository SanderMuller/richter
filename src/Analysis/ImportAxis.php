<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

/**
 * The tests of the import axis in {@see AffectedTests::select()}: the runnable tests that name a
 * class the selection considers, by import or through a factory class that builds it, and the tests
 * that use a support file which does either.
 *
 * A factory counts because a test can build a model with `PostFactory::new()` and never name
 * `Post`. A support file counts because a trait or base class can build the data its tests run on:
 * the tests that use it need not name the class themselves. A support file whose users cannot be
 * listed, or a fixture nothing uses, adds nothing and blocks nothing. Imports are a weak signal, so
 * this axis never withdraws a selection.
 *
 * The test must also use one of the names that {@see ReachedMembers} gives for the class, where it can
 * give them: a member that changed or reaches the change, or a call that writes a pivot. A reached method of another class counts too, when
 * its name can mean one method only.
 *
 * @internal
 */
final class ImportAxis
{
    /**
     * @param  array<string, 'changed'|'caller'|'reader'|'builder'|'pivot'|'child'>  $classes  each class, and why it qualified
     * @return list<string>
     */
    public static function testsOf(array $classes, TestReferenceIndex $tests, SelectionProvenance $provenance, ReachedMembers $reached): array
    {
        $selected = [];
        $usersOf = [];
        $elsewhere = null;

        foreach ($classes as $class => $origin) {
            $names = $origin === 'reader' ? null : $reached->namesFor($class);
            $importing = $tests->testsImporting($class);
            $building = $tests->testsNamingFactoryOf($class);
            $direct = TestReferenceIndex::runnableOnly($importing);
            $byFactory = TestReferenceIndex::runnableOnly($building);
            $found = [
                ['tests' => $direct, 'via' => null, 'support' => null],
                ['tests' => array_values(array_diff($byFactory, $direct)), 'via' => 'factory', 'support' => null],
            ];

            foreach (['support' => array_diff($importing, $direct), 'support-factory' => array_diff($building, $byFactory)] as $via => $supportFiles) {
                foreach ($supportFiles as $support) {
                    $usersOf[$support] ??= $tests->runnableUsersOf([$support]) ?? [];
                    $found[] = ['tests' => $usersOf[$support], 'via' => $via, 'support' => $support];
                }
            }

            foreach ($found as ['tests' => $files, 'via' => $via, 'support' => $support]) {
                $using = $names === null ? $files : $tests->testsMentioning($files, $names);

                if (count($using) !== count($files)) {
                    $elsewhere ??= self::testsCalling($reached->distinctNames(), $tests);
                    $using = array_values(array_intersect($files, [...$using, ...$elsewhere]));
                }

                $provenance->importing($using, $class, $origin, $via, $support);
                $provenance->importingOnly(array_values(array_diff($files, $using)), $class, $origin, $names ?? []);
                $selected = [...$selected, ...$using];
            }
        }

        return $selected;
    }

    /**
     * The tests that call a method of one of the names, themselves or through a support file.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function testsCalling(array $names, TestReferenceIndex $tests): array
    {
        $calling = array_values(array_unique(array_merge(...array_map($tests->testsCalling(...), $names))));
        $direct = TestReferenceIndex::runnableOnly($calling);
        $users = array_map(static fn (string $support): array => $tests->runnableUsersOf([$support]) ?? [], array_values(array_diff($calling, $direct)));

        return array_values(array_unique([...$direct, ...array_merge(...$users)]));
    }
}
