<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Graph\InstanceCallResolution;
use SanderMuller\Richter\Support\AppFiles;

/**
 * Without this lane a call a class makes on itself draws no edge. Brain resolves calls only along its
 * route-anchored lanes (`action-to-service`, `controller-to-action` and the rest), and richter's own
 * tracers cover static calls, constants, relations, facades and dispatches — so for every class a route
 * does not reach, `$this->doTheWork()` is invisible.
 *
 * This lane draws the two shapes whose receiver needs no type inference: `$this->method()`, where the
 * receiver is the enclosing class by definition, and `new Foo(...)->method()`, where the expression
 * names its own class. A call on a property, a parameter or a local needs the type of that value and is
 * left to {@see TypedCallTracer}. A first-class callable of either shape
 * (`$this->method(...)`) is drawn as a call, the same as a call inside a closure the method writes.
 *
 * Emits an `instance-call` edge from the calling member node to `Class::method`, the same member-level
 * shape {@see StaticCallEdgeTracer} uses. The target member may be inherited rather than declared
 * here; that is deliberate, since {@see ClassHierarchyTracer::inheritedEdges()} then links the
 * referenced `Subclass::method` node to the ancestor whose body runs, which is the lane that exists
 * for exactly this.
 *
 * One receiver that reads as `$this` is refused: inside an anonymous class `$this` is that class,
 * not the method's own, so a nested call draws nothing rather than a confidently wrong edge — the
 * same rule {@see StaticCallEdgeTracer} applies to `self`/`static`.
 *
 * A trait needs the same care for a different reason — `$this` there is the consuming class at
 * runtime, so naming the trait for a method it does not have would name a class that never ran it —
 * but whether the trait HAS the method is a whole-tree question once traits use other traits.
 * {@see InstanceCallResolution} answers it at the merge step, for classes and traits alike.
 *
 * Dev/CI tooling only.
 */
final class InstanceCallEdgeTracer
{
    /** @return list<array{source: string, target: string, type: string}> */
    public function edgesForSource(string $source): array
    {
        $ast = AppFiles::parseResolved($source);

        return $ast === null ? [] : $this->edgesForClassLikes(array_values(new NodeFinder()->findInstanceOf($ast, ClassLike::class)));
    }

    /**
     * @param  list<ClassLike>  $classLikes  every class-like in the file, any depth
     * @return list<array{source: string, target: string, type: string}>
     */
    public function edgesForClassLikes(array $classLikes): array
    {
        $edges = [];

        foreach ($classLikes as $classLike) {
            $fqcn = $classLike->namespacedName?->toString();

            if ($fqcn === null) {
                continue;
            }

            foreach ($classLike->getMethods() as $method) {
                foreach ($this->edgesForMethod($method, ltrim($fqcn, '\\')) as $edge) {
                    $edges[] = $edge;
                }
            }
        }

        return AppFiles::dedupeEdges($edges, byType: true);
    }

    /**
     * @return list<array{source: string, target: string, type: string}>
     */
    private function edgesForMethod(ClassMethod $method, string $fqcn): array
    {
        $source = $fqcn . '::' . $method->name->toString();
        $edges = [];

        foreach (AppFiles::nodesOwnedByWithNesting($method, $this->isResolvableCall(...)) as [$call, $nested]) {
            /** @var MethodCall|NullsafeMethodCall $call */
            $receiver = $call->var instanceof New_ ? $this->constructedClass($call->var) : ($nested ? null : $fqcn);

            // A first-class callable (`$this->build(...)`) is linked like a call. It makes a closure
            // that calls the method, and a call inside a written closure (`fn () => $this->build()`)
            // is linked too. Without the edge, a method that only such a callable names reads as
            // reached by no call, and a change to it seeds every node its file defines.
            if ($receiver === null || ! $call->name instanceof Identifier) {
                continue;
            }

            $callee = $call->name->toString();
            $target = "{$receiver}::{$callee}";

            // Recursion is not reach: a member that calls itself tells a reader nothing, and the
            // self-edge would draw a loop in every rendered chain through it.
            if ($target === $source) {
                continue;
            }

            $edges[] = ['source' => $source, 'target' => $target, 'type' => 'instance-call'];
        }

        return $edges;
    }

    private function isResolvableCall(Node $node): bool
    {
        if (! $node instanceof MethodCall && ! $node instanceof NullsafeMethodCall) {
            return false;
        }

        return $node->var instanceof New_ || ($node->var instanceof Variable && $node->var->name === 'this');
    }

    /** `static` can name a subclass with its own override, so the special names are refused. */
    private function constructedClass(New_ $new): ?string
    {
        if (! $new->class instanceof Name || $new->class->isSpecialClassName()) {
            return null;
        }

        return AppFiles::resolveName($new->class);
    }
}
