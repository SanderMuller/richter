<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use PhpParser\Node;
use PhpParser\Node\Attribute;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\Property;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\LoadableClass;
use SanderMuller\Richter\Tracers\McpServerTracer;

/**
 * A class-level edit that only changes `laravel/mcp` metadata on a tool, resource, prompt or server.
 *
 * `#[Description]`, `#[Name]`, `#[Uri]` and the rest are read by the server when it lists the
 * primitive or calls it. The server reaches the primitive through `handle()`
 * ({@see McpServerTracer}), so an edit to that metadata changes what `handle()`'s callers get.
 * Pinning the edit to `handle()` keeps the server, its route and the tests behind them in the
 * selection, where a coarse class seed withdraws it at low confidence.
 *
 * Only on a final class: `laravel/mcp` reads the attributes up the parent chain, so a subclass that
 * declares its own `handle()` would show the edit through a `handle()` this pin does not reach.
 *
 * A server has no `handle()`. Its metadata edit seeds the server node instead
 * ({@see McpServerListChange}).
 *
 * @internal
 */
final class McpMetadataChange
{
    private const string ATTRIBUTES = 'Laravel\\Mcp\\Server\\Attributes\\';

    private const string SERVER = 'Laravel\\Mcp\\Server';

    private const array PRIMITIVES = ['Laravel\\Mcp\\Server\\Tool', 'Laravel\\Mcp\\Server\\Resource', 'Laravel\\Mcp\\Server\\Prompt'];

    /**
     * The changed members with `handle()` among them, standing for the class-level edit. For a final
     * server, the members as they are: {@see McpServerListChange} seeds the server node. Null when
     * anything else at class level changed too, or the class is neither a final server nor a final
     * primitive that declares its own `handle()`.
     *
     * The declarations are compared as code, with the metadata attributes and the members taken
     * out. Members are diffed on their own, so only the class header and its non-member statements,
     * such as a trait `use`, are left to differ.
     *
     * @param  list<MemberChange>  $members
     * @return list<MemberChange>|null
     */
    public static function pinnedTo(array $members, string $headSrc, string $baseSrc): ?array
    {
        if (! str_contains($headSrc, 'Laravel\\Mcp\\') && ! str_contains($baseSrc, 'Laravel\\Mcp\\')) {
            return null;
        }

        $head = self::declaration($headSrc);
        $base = self::declaration($baseSrc);

        if (! $head instanceof Class_ || ! $head->isFinal() || ! $base instanceof Class_ || ! self::sameHeader($head, $base)) {
            return null;
        }

        if (self::isServer($head)) {
            return self::serverMetadataChanged($headSrc, $baseSrc) ? $members : null;
        }

        if (! $head->getMethod('handle') instanceof ClassMethod || ! self::isPrimitive($head)) {
            return null;
        }

        $listed = array_any($members, static fn (MemberChange $member): bool => $member->kind === MemberChange::KIND_METHOD && strtolower($member->name) === 'handle');

        return $listed ? $members : [...$members, new MemberChange('handle', MemberChange::KIND_METHOD, MemberChange::CHANGE_MODIFIED, resolvable: true)];
    }

    /**
     * Whether a final `laravel/mcp` server changed its metadata attributes and nothing else at
     * class level. The server reads them when a client connects, so the change reaches what
     * reaches the server ({@see McpServerListChange}).
     */
    public static function serverMetadataChanged(string $headSrc, string $baseSrc): bool
    {
        if (! str_contains($headSrc, 'Laravel\\Mcp\\') && ! str_contains($baseSrc, 'Laravel\\Mcp\\')) {
            return false;
        }

        $head = self::declaration($headSrc);
        $base = self::declaration($baseSrc);

        if (! $head instanceof Class_ || ! $head->isFinal() || ! $base instanceof Class_ || ! self::isServer($head) || ! self::sameHeader($head, $base)) {
            return false;
        }

        $printer = new Standard();

        return $printer->prettyPrint([self::attributes($head)]) !== $printer->prettyPrint([self::attributes($base)]);
    }

    private static function sameHeader(Class_ $head, Class_ $base): bool
    {
        $printer = new Standard();

        return $printer->prettyPrint([self::header($head)]) === $printer->prettyPrint([self::header($base)]);
    }

    /** The declaration with only its attribute groups, for comparing them alone. */
    private static function attributes(Class_ $class): Class_
    {
        $attributes = clone $class;
        $attributes->setAttribute('comments', []);
        $attributes->stmts = [];

        return $attributes;
    }

    /** A direct `laravel/mcp` server, or a loadable subclass of one. */
    private static function isServer(Class_ $class): bool
    {
        if (! $class->extends instanceof Name) {
            return false;
        }

        $parent = AppFiles::resolveName($class->extends);

        return $parent === self::SERVER || (LoadableClass::exists($parent) && is_subclass_of($parent, self::SERVER));
    }

    /**
     * The one class-like the source declares, or null for none, several, or a parse failure. Every
     * name is replaced by the name it resolves to, so a header compares by what it means: an import
     * swap that changes what `implements Countable` names changes the header.
     */
    private static function declaration(string $source): ?ClassLike
    {
        $resolved = new class extends NodeVisitorAbstract {
            public function leaveNode(Node $node): ?Name
            {
                $name = $node instanceof Name ? $node->getAttribute('resolvedName') : null;

                return $name instanceof Name ? $name : null;
            }
        };
        $classes = new NodeFinder()->findInstanceOf(AppFiles::parseResolved($source, $resolved) ?? [], ClassLike::class);

        return count($classes) === 1 ? $classes[0] : null;
    }

    /**
     * The parent decides it. When the parent cannot be loaded, only a direct `laravel/mcp` parent
     * counts.
     */
    private static function isPrimitive(Class_ $class): bool
    {
        if (! $class->extends instanceof Name) {
            return false;
        }

        $parent = AppFiles::resolveName($class->extends);

        return in_array($parent, self::PRIMITIVES, strict: true)
            || (LoadableClass::exists($parent) && is_subclass_of($parent, McpServerTracer::PRIMITIVE));
    }

    /** The declaration without its comments, its members, and the attribute groups that hold only metadata. */
    private static function header(Class_ $class): Class_
    {
        $header = clone $class;
        $header->setAttribute('comments', []);
        $header->attrGroups = array_values(array_filter($class->attrGroups, static fn (AttributeGroup $group): bool => ! self::isMetadata($group)));
        $header->stmts = array_values(array_filter(
            $class->stmts,
            static fn (Stmt $stmt): bool => ! $stmt instanceof ClassMethod && ! $stmt instanceof Property && ! $stmt instanceof ClassConst && ! $stmt instanceof EnumCase,
        ));

        return $header;
    }

    /** Whether every attribute in the group is a `laravel/mcp` one, read by its resolved name. */
    private static function isMetadata(AttributeGroup $group): bool
    {
        return array_all($group->attrs, static fn (Attribute $attribute): bool => str_starts_with(AppFiles::resolveName($attribute->name), self::ATTRIBUTES));
    }
}
