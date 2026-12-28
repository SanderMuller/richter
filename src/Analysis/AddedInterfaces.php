<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use PhpParser\Node;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\InlineHTML;
use PhpParser\Node\UseItem;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Changes\InterfaceAddition;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\ComposerAutoloadPaths;
use SanderMuller\Richter\Support\RichterConfig;

/**
 * Changed classes that gained an app interface which no application code checks for.
 *
 * Code only sees that a class implements an interface when it names the interface: a type, an
 * `instanceof`, a string. When the application names it in `implements` clauses, imports and
 * comments alone, the class behaves as before, and its class seed selects every test that reaches it.
 * Only a test can still see the interface, so the tests that name it are selected too, and the ones
 * that use a support file that names it.
 *
 * Code that lists the interfaces of a class it is given, such as `class_implements($class)`, needs no
 * name, so it counts as naming each of them, unless it looks up one name in that list.
 *
 * The scan reads the working tree, so a diff against another head keeps the class uncertain.
 *
 * @phpstan-import-type UnreadImpact from UnreadFileImpact
 *
 * @internal
 */
final class AddedInterfaces
{
    /** Looks one interface up in the list, by a name that stands beside it. */
    private const string LOOKS_UP_A_NAME = '\bin_array\s*+\(\s*+[\w\\\\]++::class\s*+,\s*+class_implements\b|\bisset\s*+\(\s*+class_implements\s*+\([^()]*+\)\s*+\[\s*+[\w\\\\]++::class';

    /** A class that lists its own interfaces is left out too: what it looks for in the list is a name. */
    private const string LISTS_INTERFACES = '/(?:' . self::LOOKS_UP_A_NAME . ')(*SKIP)(*FAIL)|\bclass_implements\s*+\((?!\s*(?:static::class|self::class|__CLASS__|\$this)\s*[,)])|\bgetInterface(?:Name)?s\s*\(/i';

    /**
     * The changed files, with each such class declaration marked as settled, and the unread impact
     * with the tests that name the interfaces.
     *
     * @param  list<ChangedFileSymbols>  $changed
     * @param  UnreadImpact  $unread
     * @return array{changed: list<ChangedFileSymbols>, unread: UnreadImpact}
     */
    public static function settle(array $changed, array $unread, string $head, string $projectRoot, TestReferenceIndex $tests): array
    {
        $added = array_filter(array_map(self::addedTo(...), $changed));

        if ($added === [] || ! RichterConfig::analysesWorkingTree($head)) {
            return ['changed' => $changed, 'unread' => $unread];
        }

        $interfaces = array_values(array_unique(array_merge(...$added)));
        $reached = self::testsNaming($interfaces, $projectRoot, $tests);

        foreach ($added as $index => $names) {
            $selected = array_intersect_key($reached, array_flip($names));

            if (count($selected) !== count($names)) {
                continue;
            }

            $file = $changed[$index];
            $changed[$index] = $file->withSettledDeclaration();

            foreach (array_unique(array_merge(...array_values($selected))) as $test) {
                $unread['selected'][$test][] = ['file' => $file->file, 'via' => 'interface'];
            }
        }

        return ['changed' => array_values($changed), 'unread' => $unread];
    }

    /**
     * The changed files whose only uncertainty was such a declaration.
     *
     * @param  list<ChangedFileSymbols>  $changed
     * @return list<ChangedFileSymbols>
     */
    public static function settledIn(array $changed): array
    {
        return array_values(array_filter($changed, static fn (ChangedFileSymbols $file): bool => $file->needsCoarseSeed() && $file->uncertainMembers() === []));
    }

    /** @return list<string> the interfaces the class declaration gained ({@see InterfaceAddition}) */
    private static function addedTo(ChangedFileSymbols $file): array
    {
        return array_merge(...array_map(static fn (MemberChange $member): array => $member->addedInterfaces, $file->unpinnableMembers()));
    }

    /**
     * The tests that can see each interface. One that application code names is left out, and so is
     * one that a support file names whose users cannot be listed.
     *
     * @param  list<string>  $interfaces
     * @return array<string, list<string>>
     */
    private static function testsNaming(array $interfaces, string $projectRoot, TestReferenceIndex $tests): array
    {
        $short = array_map(static fn (string $fqcn): string => substr((string) strrchr('\\' . $fqcn, '\\'), 1), array_combine($interfaces, $interfaces));
        $patterns = array_map(static fn (string $name): string => '/\b' . preg_quote($name, '/') . '\b/i', $short);
        $mentions = SourceMentions::in($projectRoot, [...$patterns, ' lists' => self::LISTS_INTERFACES], ComposerAutoloadPaths::in($projectRoot));
        $reached = [];

        foreach ($short as $fqcn => $name) {
            $naming = array_filter($mentions[$fqcn], static fn (string $file): bool => self::names((string) file_get_contents("{$projectRoot}/{$file}"), $fqcn, $name));
            $files = [...$naming, ...$mentions[' lists']];

            if (! array_all($files, static fn (string $file): bool => str_starts_with($file, 'tests/'))) {
                continue;
            }

            $runnable = $tests->runnableReachedBy($files);

            if ($runnable !== null) {
                $reached[$fqcn] = $runnable;
            }
        }

        return $reached;
    }

    /** Whether the source names the interface outside an `implements` clause, an import and a comment. A source that does not parse can. */
    private static function names(string $source, string $fqcn, string $short): bool
    {
        $ast = AppFiles::parseResolved($source);

        if ($ast === null) {
            return true;
        }

        $finder = new NodeFinder();
        $harmless = [];

        foreach ($finder->find($ast, static fn (Node $node): bool => $node instanceof Class_ || $node instanceof Enum_ || $node instanceof UseItem) as $node) {
            foreach ($node instanceof UseItem ? [$node->name] : ($node instanceof Class_ || $node instanceof Enum_ ? $node->implements : []) as $name) {
                $harmless[spl_object_id($name)] = true;
            }
        }

        return $finder->findFirst($ast, static fn (Node $node): bool => match (true) {
            $node instanceof Name => ! isset($harmless[spl_object_id($node)]) && strcasecmp(AppFiles::resolveName($node), $fqcn) === 0,
            $node instanceof String_, $node instanceof InterpolatedStringPart, $node instanceof InlineHTML => stripos($node->value, $short) !== false,
            default => false,
        }) instanceof Node;
    }
}
