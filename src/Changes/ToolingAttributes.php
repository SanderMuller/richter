<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use PhpParser\Node;
use PhpParser\Node\Attribute;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;
use PhpToken;
use SanderMuller\Richter\Analysis\UnreadFileImpact;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\RichterConfig;

/**
 * The changed attributes that only a tool reads, as `richter.tests.tooling_attributes` lists them.
 * Their lines are taken out of the hunk, so the class or member they sit on reads as unchanged. The
 * entries whose attributes changed select their own tests instead.
 *
 * A line counts only when listed attributes fill it. An attribute group that holds an attribute
 * the list does not name, or code on the same line, keeps the line in the hunk. Either way, a
 * changed line selects the tests of the listed attributes it touches. A changed import or
 * namespace can make an unchanged attribute name another class, so it selects the tests of every
 * listed attribute in the file.
 *
 * @phpstan-import-type UnreadImpact from UnreadFileImpact
 *
 * @phpstan-type ListedGroup array{from: int, to: int, first: int, last: int, entries: list<string>, filled: bool}
 *
 * @internal
 */
final class ToolingAttributes
{
    /**
     * @param  array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>}  $hunk
     * @param  list<string>  $entries  attribute classes, or namespaces that end in `\`
     * @return array{hunk: array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>}, entries: list<string>, onlyAttributes: bool}
     *   the hunk without the listed attribute lines, the entries whose attributes it changed, and
     *   whether nothing but listed attributes changed ({@see leftOnlyImports()})
     */
    public static function strip(array $hunk, string $headSrc, ?string $baseSrc, array $entries): array
    {
        if ($entries === []) {
            return ['hunk' => $hunk, 'entries' => [], 'onlyAttributes' => false];
        }

        $head = self::listedGroups($headSrc, $entries);
        $base = $baseSrc === null ? [] : self::listedGroups($baseSrc, $entries);
        $stripped = [
            'added' => self::unfilled($hunk['added'], self::filledLines($headSrc, $head)),
            'removed' => $baseSrc === null ? $hunk['removed'] : self::unfilled($hunk['removed'], self::filledLines($baseSrc, $base)),
        ];
        $changed = $baseSrc !== null && self::imports($headSrc) !== self::imports($baseSrc)
            ? [...array_merge(...array_column($head, 'entries')), ...array_merge(...array_column($base, 'entries'))]
            : [...self::touched($head, $hunk['added']), ...self::touched($base, $hunk['removed'])];

        $changed = array_values(array_unique($changed));

        return ['hunk' => $stripped, 'entries' => $changed, 'onlyAttributes' => $changed !== [] && self::leftOnlyImports($stripped, $headSrc, $baseSrc ?? '', $entries)];
    }

    /**
     * Whether the hunk that {@see strip()} left holds only blank lines and imports of listed
     * attributes, outside every string, comment and inline HTML. A comment counts as a change,
     * because a package can read a docblock at runtime.
     *
     * @param  array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>}  $hunk
     * @param  list<string>  $entries
     */
    private static function leftOnlyImports(array $hunk, string $headSrc, string $baseSrc, array $entries): bool
    {
        $headText = self::textLines($headSrc);
        $baseText = self::textLines($baseSrc);

        return array_all($hunk['added'], static fn (array $line): bool => self::isBlankOrImport($line, $headText, $entries))
            && array_all($hunk['removed'], static fn (array $line): bool => self::isBlankOrImport($line, $baseText, $entries));
    }

    /**
     * @param  array{line: int, text: string}  $line
     * @param  array<int, true>  $text  the lines a string, a comment or inline HTML spans
     * @param  list<string>  $entries
     */
    private static function isBlankOrImport(array $line, array $text, array $entries): bool
    {
        if (isset($text[$line['line']])) {
            return false;
        }

        return trim($line['text']) === ''
            || (preg_match('/^\s*use\s+\\\\?([\w\\\\]+)(?:\s+as\s+\w+)?\s*;\s*$/', $line['text'], $import) === 1 && self::entriesNaming($import[1], $entries) !== []);
    }

    /**
     * The lines that a string, a comment or inline HTML spans, where a blank line is text.
     *
     * @return array<int, true>
     */
    private static function textLines(string $source): array
    {
        $lines = [];

        foreach (PhpToken::tokenize($source) as $token) {
            if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_START_HEREDOC, T_END_HEREDOC, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML])) {
                $lines += array_fill_keys(range($token->line, $token->line + substr_count($token->text, "\n")), true);
            }
        }

        return $lines;
    }

    /**
     * The changed files without those whose diff changed only listed attributes, their imports and
     * blank lines ({@see ChangedFileSymbols::$onlyToolingAttributes}).
     *
     * @param  list<ChangedFileSymbols>  $changed
     * @return list<ChangedFileSymbols>
     */
    public static function withoutAttributeOnlyFiles(array $changed): array
    {
        return array_values(array_filter($changed, static fn (ChangedFileSymbols $file): bool => ! $file->cosmeticOnly || ! $file->onlyToolingAttributes));
    }

    /**
     * The unread impact with the tests that the changed attributes select, each with the file the
     * attribute changed in. A glob matches as `tests.unrunnable_paths` does: its `*` crosses `/`.
     * A file with a changed entry that selects no test the runner can execute goes to
     * `untestedAttributes` with those entries, which makes the selection not determinable:
     * nothing else runs the tool for it.
     *
     * @param  UnreadImpact  $unread
     * @param  list<ChangedFileSymbols>  $changed
     * @param  array<string, list<string>>  $attributes  entry => test globs ({@see RichterConfig::toolingAttributes()})
     * @param  list<string>  $tests  the project-relative test files the runner can execute
     * @return UnreadImpact
     */
    public static function addTo(array $unread, array $changed, array $attributes, array $tests): array
    {
        foreach ($changed as $file) {
            $selects = array_map(
                static fn (string $entry): array => array_filter($tests, static fn (string $test): bool => array_any($attributes[$entry] ?? [], static fn (string $glob): bool => fnmatch($glob, $test))),
                $file->toolingAttributes,
            );

            $untested = array_values(array_intersect_key($file->toolingAttributes, array_filter($selects, static fn (array $selected): bool => $selected === [])));

            if ($untested !== []) {
                $unread['untestedAttributes'][$file->file] = $untested;
            }

            foreach (array_unique(array_merge(...$selects)) as $test) {
                $unread['selected'][$test][] = ['file' => $file->file, 'via' => 'attribute'];
            }
        }

        return $unread;
    }

    /**
     * The attribute groups whose attributes the list names, in source order.
     *
     * @param  list<string>  $entries
     * @return list<ListedGroup>
     */
    private static function listedGroups(string $source, array $entries): array
    {
        $groups = [];

        foreach (new NodeFinder()->findInstanceOf(AppFiles::parseResolved($source) ?? [], AttributeGroup::class) as $group) {
            $matches = array_values(array_unique(array_merge(...array_map(static fn (Attribute $attribute): array => self::entriesFor($attribute, $entries), $group->attrs))));

            if ($matches !== []) {
                $groups[] = [
                    'from' => $group->getStartFilePos(),
                    'to' => $group->getEndFilePos(),
                    'first' => $group->getStartLine(),
                    'last' => $group->getEndLine(),
                    'entries' => $matches,
                    'filled' => self::listsEvery($group, $entries),
                ];
            }
        }

        return $groups;
    }

    /**
     * The entries of the groups that a changed line touches.
     *
     * @param  list<ListedGroup>  $groups
     * @param  list<array{line: int, text: string}>  $lines
     * @return list<string>
     */
    private static function touched(array $groups, array $lines): array
    {
        $changed = array_column($lines, 'line');
        $touched = array_filter($groups, static fn (array $group): bool => array_any($changed, static fn (int $line): bool => $line >= $group['first'] && $line <= $group['last']));

        return array_merge(...array_column($touched, 'entries'));
    }

    /** The namespaces and imports of a source, in source order and without their layout. */
    private static function imports(string $source): string
    {
        $printer = new Standard();
        $statements = new NodeFinder()->find(AppFiles::parse($source) ?? [], static fn (Node $node): bool => $node instanceof Namespace_ || $node instanceof Use_ || $node instanceof GroupUse);

        return implode("\n", array_map(static fn (Node $statement): string => $statement instanceof Namespace_ ? 'namespace ' . $statement->name?->toString() : $printer->prettyPrint([$statement]), $statements));
    }

    /**
     * @param  list<array{line: int, text: string}>  $lines
     * @param  array<int, true>  $filled
     * @return list<array{line: int, text: string}>
     */
    private static function unfilled(array $lines, array $filled): array
    {
        return array_values(array_filter($lines, static fn (array $line): bool => ! isset($filled[$line['line']])));
    }

    /**
     * The lines that listed groups fill: nothing but those groups is written on them.
     *
     * @param  list<ListedGroup>  $groups
     * @return array<int, true>
     */
    private static function filledLines(string $source, array $groups): array
    {
        $groups = array_filter($groups, static fn (array $group): bool => $group['filled']);
        $lines = explode("\n", $source);
        $offsets = [];
        $offset = 0;

        foreach ($lines as $index => $text) {
            $offsets[$index + 1] = $offset;
            $offset += strlen($text) + 1;
        }

        $listed = [];

        foreach ($groups as $group) {
            for ($line = $group['first']; $line <= $group['last']; ++$line) {
                $listed[$line] = true;
            }
        }

        return array_filter($listed, static function (int $line) use ($groups, $lines, $offsets): bool {
            $text = $lines[$line - 1];

            foreach ($groups as $group) {
                $from = max($group['from'], $offsets[$line]) - $offsets[$line];
                $to = min($group['to'], $offsets[$line] + strlen($text) - 1) - $offsets[$line];

                if ($from <= $to) {
                    $text = substr_replace($text, str_repeat(' ', $to - $from + 1), $from, $to - $from + 1);
                }
            }

            return trim($text) === '';
        }, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Whether the list names every attribute of the group. The names must be resolved.
     *
     * @param  list<string>  $entries
     */
    public static function listsEvery(AttributeGroup $group, array $entries): bool
    {
        return array_all($group->attrs, static fn (Attribute $attribute): bool => self::entriesFor($attribute, $entries) !== []);
    }

    /**
     * Every entry that names the attribute: a class entry and a namespace entry can both name it.
     *
     * @param  list<string>  $entries
     * @return list<string>
     */
    private static function entriesFor(Attribute $attribute, array $entries): array
    {
        return self::entriesNaming(AppFiles::resolveName($attribute->name), $entries);
    }

    /**
     * @param  list<string>  $entries
     * @return list<string>
     */
    private static function entriesNaming(string $class, array $entries): array
    {
        return array_values(array_filter($entries, static fn (string $entry): bool => $entry === $class || (str_ends_with($entry, '\\') && str_starts_with($class, $entry))));
    }
}
