<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use Closure;
use PhpParser\Node;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use SanderMuller\Richter\Support\AppFiles;

/**
 * Changes that a line diff cannot show on a member.
 *
 * Three shapes reach here. A swapped or removed `use` import changes what a short name inside an
 * untouched member means. A file of top-level functions has no class members at all, so an edit
 * to a function body maps to nothing. A changed space inside a string, or a statement that moved,
 * gives added and removed lines with equal texts ({@see unitComparison()}).
 *
 * Each side is printed with every name resolved and every comment dropped, and the prints are
 * compared per unit. A reordered import, an import nothing uses, or a comment edit prints the
 * same and stays cosmetic.
 *
 * @internal
 */
final class NameResolvedChange
{
    private const string OUTSIDE = 'outside';

    private const string OWNER = 'owner|';

    public const string HEADER = 'header|';

    /**
     * The members plus what an edit outside every class changed: each member whose resolved code
     * differs, a coarse class change for a class header that resolves differently, and a coarse
     * class change for changed code outside every class. A new file (no base) is additive as a
     * whole and gets nothing.
     *
     * When the line-based class-level check fired (`$classLevelChange`), it already answered for
     * the header, and pins some header edits more precisely than a coarse change
     * ({@see McpMetadataChange}). The header is compared here only when that check did not fire.
     *
     * An attribute group that only `$toolingAttributes` fills is left out of every print, as the
     * line diff leaves it out ({@see ToolingAttributes}).
     *
     * @param  list<MemberChange>  $members
     * @param  array{added: list<array{line: int, text: string}>, removed: list<array{line: int, text: string}>}  $hunk
     * @param  array{members: list<array{name: string, kind: string, resolvable: bool, start: int, end: int}>, classRanges: list<array{start: int, end: int}>, ...}  $head
     * @param  array{classRanges: list<array{start: int, end: int}>, ...}  $base
     * @param  list<string>  $toolingAttributes  the `richter.tests.tooling_attributes` entries
     * @return list<MemberChange>
     */
    public static function addTo(array $members, array $hunk, array $head, array $base, string $headSrc, ?string $baseSrc, bool $classLevelChange, array $toolingAttributes): array
    {
        if ($baseSrc === null || (! self::touchesOutside($hunk['added'], $head['classRanges']) && ! self::touchesOutside($hunk['removed'], $base['classRanges']))) {
            return $members;
        }

        $headUnits = self::units($headSrc, $toolingAttributes);
        $baseUnits = self::units($baseSrc, $toolingAttributes);

        if ($headUnits === null || $baseUnits === null) {
            return $members;
        }

        $coarse = false;

        foreach ($headUnits as $key => $print) {
            if (! isset($baseUnits[$key]) || $baseUnits[$key] === $print) {
                continue;
            }

            $member = self::headMember($head['members'], $key);

            if ($member === null) {
                $coarse = $coarse || ! $classLevelChange || ! str_starts_with($key, self::HEADER);
            } elseif (! self::listed($members, $member['kind'], $member['name'])) {
                $members[] = new MemberChange($member['name'], $member['kind'], MemberChange::CHANGE_MODIFIED, $member['resolvable']);
            }
        }

        if ($coarse && ! self::listed($members, MemberChange::KIND_CLASS, '')) {
            $members[] = new MemberChange('', MemberChange::KIND_CLASS, MemberChange::CHANGE_MODIFIED, resolvable: false);
        }

        return $members;
    }

    /**
     * Whether the two sides print differently, or cannot be compared. Unlike the line diff, this
     * sees a changed space inside a string, and no change in an edited comment of a method.
     *
     * @param  list<string>  $toolingAttributes  the `richter.tests.tooling_attributes` entries
     */
    public static function differs(?string $headSrc, ?string $baseSrc, array $toolingAttributes): bool
    {
        $headUnits = $headSrc === null ? null : self::units($headSrc, $toolingAttributes);

        $baseUnits = $baseSrc === null ? null : self::units($baseSrc, $toolingAttributes);

        return $headUnits === null || $baseUnits === null || self::sorted($headUnits) !== self::sorted($baseUnits);
    }

    /**
     * Tells whether a unit prints differently on the two sides, or stands in another place where the
     * place counts. The key is `kind|name`, or {@see self::HEADER} for any class header. A side that
     * does not parse holds no unit.
     *
     * @param  list<string>  $toolingAttributes  the `richter.tests.tooling_attributes` entries
     * @return Closure(string): bool
     */
    public static function unitComparison(string $headSrc, ?string $baseSrc, array $toolingAttributes): Closure
    {
        $head = null;
        $base = null;

        return static function (string $key) use (&$head, &$base, $headSrc, $baseSrc, $toolingAttributes): bool {
            $head ??= self::units($headSrc, $toolingAttributes) ?? [];
            $base ??= self::units($baseSrc ?? '', $toolingAttributes) ?? [];

            if ($key !== self::HEADER) {
                return ($head[$key] ?? null) !== ($base[$key] ?? null)
                    || ($head[self::OWNER . $key] ?? null) !== ($base[self::OWNER . $key] ?? null)
                    || self::order($key, $head, $base) !== self::order($key, $base, $head);
            }

            return self::sorted($head, self::HEADER) !== self::sorted($base, self::HEADER);
        };
    }

    /**
     * The units with a key that starts with `$prefix`, sorted by key, because two classes or two
     * methods that swap places changed nothing.
     *
     * @param  array<string, string>  $units
     * @return array<string, string>
     */
    private static function sorted(array $units, string $prefix = ''): array
    {
        $found = array_filter($units, static fn (string $key): bool => str_starts_with($key, $prefix), ARRAY_FILTER_USE_KEY);
        ksort($found);

        return $found;
    }

    /**
     * The enum cases or the properties that both sides hold, in the order of `$units`, when `$key` is
     * one of them. `cases()` and a serialized object follow that order.
     *
     * @param  array<string, string>  $units
     * @param  array<string, string>  $others
     * @return list<string>
     */
    private static function order(string $key, array $units, array $others): array
    {
        $kind = explode('|', $key, 2)[0];

        return in_array($kind, [MemberChange::KIND_ENUM_CASE, MemberChange::KIND_PROPERTY], true)
            ? array_values(array_filter(array_keys(array_intersect_key($units, $others)), static fn (string $unit): bool => str_starts_with($unit, "{$kind}|")))
            : [];
    }

    /**
     * @param  list<array{line: int, text: string}>  $lines
     * @param  list<array{start: int, end: int}>  $classRanges
     */
    private static function touchesOutside(array $lines, array $classRanges): bool
    {
        foreach ($lines as $line) {
            if (trim($line['text']) === '') {
                continue;
            }

            if (! array_any($classRanges, static fn (array $range): bool => $line['line'] >= $range['start'] && $line['line'] <= $range['end'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The resolved print of each unit: `kind|name` per class member, `owner|kind|name` for the names of
     * the classes that hold it, `header|Class` per named
     * class (its declaration, attributes and trait uses), and `outside` for the namespace names
     * and all code outside every class except imports. Null when the source does not parse.
     *
     * @param  list<string>  $toolingAttributes
     * @return array<string, string>|null
     */
    private static function units(string $src, array $toolingAttributes): ?array
    {
        $ast = self::resolved($src, $toolingAttributes);

        if ($ast === null) {
            return null;
        }

        $printer = new Standard();
        $classes = new NodeFinder()->findInstanceOf($ast, ClassLike::class);
        $units = [...self::headers($classes, $printer), self::OUTSIDE => $printer->prettyPrint(self::outsideStatements($ast))];

        /** @var ClassLike $class */
        foreach ($classes as $class) {
            foreach ($class->stmts as $stmt) {
                foreach (self::memberUnits($stmt) as $key => $unit) {
                    $units[$key] = ($units[$key] ?? '') . $printer->prettyPrint([$unit]);
                    $units[self::OWNER . $key] = ($units[self::OWNER . $key] ?? '') . '|' . $class->name?->toString();
                }
            }
        }

        return $units;
    }

    /**
     * The interfaces of the one named class or enum in the source, and the print of its header
     * without them, with the code outside it. Null for any other source.
     *
     * @param  list<string>  $toolingAttributes  the `richter.tests.tooling_attributes` entries
     * @return array{interfaces: list<string>, code: string}|null
     */
    public static function withoutInterfaces(string $src, array $toolingAttributes): ?array
    {
        $ast = self::resolved($src, $toolingAttributes) ?? [];
        $named = array_values(array_filter(new NodeFinder()->findInstanceOf($ast, ClassLike::class), static fn (ClassLike $class): bool => $class->name !== null));
        $class = $named[0] ?? null;

        if (count($named) !== 1 || (! $class instanceof Class_ && ! $class instanceof Enum_)) {
            return null;
        }

        $interfaces = array_map(static fn (Name $name): string => $name->toString(), array_values($class->implements));
        $class->implements = [];
        $printer = new Standard();

        return ['interfaces' => $interfaces, 'code' => implode("\n", self::headers([$class], $printer)) . "\n" . $printer->prettyPrint(self::outsideStatements($ast))];
    }

    /**
     * The statements without comments and listed attributes, and with every name resolved. Null when
     * the source does not parse.
     *
     * @param  list<string>  $toolingAttributes
     * @return array<Stmt>|null
     */
    private static function resolved(string $src, array $toolingAttributes): ?array
    {
        $ast = AppFiles::parse($src);

        if ($ast === null) {
            return null;
        }

        new NodeTraverser(new class extends NodeVisitorAbstract {
            public function enterNode(Node $node): null
            {
                $node->setAttribute('comments', []);

                return null;
            }

            /** A comment with no statement after it leaves an empty one. */
            public function leaveNode(Node $node): ?int
            {
                return $node instanceof Nop ? NodeVisitor::REMOVE_NODE : null;
            }
        })->traverse($ast);

        new NodeTraverser(new NameResolver(options: ['replaceNodes' => true]))->traverse($ast);

        if ($toolingAttributes !== []) {
            new NodeTraverser(new class ($toolingAttributes) extends NodeVisitorAbstract {
                /** @param  list<string>  $entries */
                public function __construct(private readonly array $entries) {}

                public function enterNode(Node $node): null
                {
                    if (property_exists($node, 'attrGroups') && is_array($node->attrGroups)) {
                        $node->attrGroups = array_values(array_filter($node->attrGroups, fn (mixed $group): bool => ! $group instanceof AttributeGroup || ! ToolingAttributes::listsEvery($group, $this->entries)));
                    }

                    return null;
                }
            })->traverse($ast);
        }

        return $ast;
    }

    /**
     * The print of each named class's declaration, attribute groups and trait uses, keyed
     * `header|Class`. The groups and the trait uses are sorted, so reordering them alone prints
     * the same, as the line-based class-level check reads it.
     *
     * @param  array<ClassLike>  $classes
     * @return array<string, string>
     */
    private static function headers(array $classes, Standard $printer): array
    {
        $headers = [];

        foreach ($classes as $class) {
            if ($class->name === null) {
                continue;
            }

            $declaration = clone $class;
            $declaration->attrGroups = [];
            $declaration->stmts = [];
            $parts = [
                ...array_map(static fn (AttributeGroup $group): string => $printer->prettyPrint([$group]), $class->attrGroups),
                ...array_map(static fn (Stmt $stmt): string => $printer->prettyPrint([$stmt]), array_filter($class->stmts, static fn (Stmt $stmt): bool => $stmt instanceof TraitUse)),
            ];
            sort($parts);
            $headers[self::HEADER . $class->name->toString()] = $printer->prettyPrint([$declaration]) . "\n" . implode("\n", $parts);
        }

        return $headers;
    }

    /**
     * @param  array<Stmt>  $stmts
     * @return list<Stmt>
     */
    private static function outsideStatements(array $stmts): array
    {
        $outside = [];

        foreach ($stmts as $stmt) {
            if ($stmt instanceof Namespace_) {
                $name = clone $stmt;
                $name->stmts = [];
                $outside = [...$outside, $name, ...self::outsideStatements($stmt->stmts)];
            } elseif (! ($stmt instanceof ClassLike || $stmt instanceof Use_ || $stmt instanceof GroupUse || $stmt instanceof Nop)) {
                $outside[] = $stmt;
            }
        }

        return $outside;
    }

    /**
     * Each member a statement declares, keyed `kind|name`. A grouped declaration splits into one
     * statement per item, so adding a sibling to the group leaves the other items' prints alone.
     *
     * @return array<string, Stmt>
     */
    private static function memberUnits(Stmt $stmt): array
    {
        $units = [];

        if ($stmt instanceof ClassMethod) {
            $units[MemberChange::KIND_METHOD . '|' . $stmt->name->toString()] = $stmt;
        } elseif ($stmt instanceof EnumCase) {
            $units[MemberChange::KIND_ENUM_CASE . '|' . $stmt->name->toString()] = $stmt;
        } elseif ($stmt instanceof Property) {
            foreach ($stmt->props as $item) {
                $single = clone $stmt;
                $single->props = [$item];
                $units[MemberChange::KIND_PROPERTY . '|' . $item->name->toString()] = $single;
            }
        } elseif ($stmt instanceof ClassConst) {
            foreach ($stmt->consts as $const) {
                $single = clone $stmt;
                $single->consts = [$const];
                $units[MemberChange::KIND_CONSTANT . '|' . $const->name->toString()] = $single;
            }
        }

        return $units;
    }

    /**
     * The head member a unit key names, or null for a class header or the code outside classes.
     *
     * @param  list<array{name: string, kind: string, resolvable: bool, start: int, end: int}>  $headMembers
     * @return array{name: string, kind: string, resolvable: bool, start: int, end: int}|null
     */
    private static function headMember(array $headMembers, string $key): ?array
    {
        foreach ($headMembers as $member) {
            if ($key === $member['kind'] . '|' . $member['name']) {
                return $member;
            }
        }

        return null;
    }

    /** @param  list<MemberChange>  $members */
    private static function listed(array $members, string $kind, string $name): bool
    {
        return array_any($members, static fn (MemberChange $member): bool => $member->kind === $kind && $member->name === $name);
    }
}
