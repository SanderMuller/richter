<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Instanceof_;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\Types\ContainerRequest;
use SanderMuller\Richter\Support\Types\ReceiverType;
use SanderMuller\Richter\Support\Types\TypeReader;
use SanderMuller\Richter\Support\Types\TypeTerm;
use SanderMuller\Richter\Support\Types\UntypedWrites;
use SanderMuller\Richter\Support\Types\VariableScope;

/**
 * Reads one method body for {@see TypedCallTracer}: what each variable is bound to, and every method
 * call with the term for its receiver, and every ability check with the term for its model. A closure is
 * a scope of its own, and its calls belong to the method that writes it. Of an anonymous class only the
 * ability checks count, because `$this` in it is that class.
 *
 * @internal
 */
final class TypedCallCollector extends NodeVisitorAbstract
{
    /** @var list<array{on: TypeTerm, method: string, onThis: bool, static: bool}> */
    public array $calls = [];

    /** @var list<array{abilities: list<string>, model: TypeTerm|null}> one per check, with the term for its model */
    public array $abilityChecks = [];

    /** @var list<TypeTerm|null> the value of each `return` of the method itself */
    private array $returns = [];

    /** @var array<int, TypeTerm> closure node id => what the call it is passed to gives its first parameter */
    private array $callbackValues = [];

    /** @var non-empty-list<VariableScope> the scope being read, last */
    private array $scopes;

    private function __construct(private readonly string $fqcn, private readonly TypeReader $reader, private readonly ClassMethod $method)
    {
        $this->scopes = [new VariableScope()];
        $this->bindParameters($method, $this->scopes[0]);
    }

    public static function read(ClassMethod $method, string $fqcn, TypeReader $reader): self
    {
        $collector = new self($fqcn, $reader, $method);
        new NodeTraverser($collector)->traverse($method->stmts ?? []);

        return $collector;
    }

    /** What the method returns. Null when it has `return` statements and none can be typed. No `return` gives {@see TypeTerm::nothing()}. */
    public function returned(): ?TypeTerm
    {
        return $this->returns === [] ? TypeTerm::nothing() : TypeTerm::any($this->returns);
    }

    public function enterNode(Node $node): ?int
    {
        if ($node instanceof ClassLike) {
            foreach (new NodeFinder()->find($node->stmts, static fn (Node $inner): bool => $inner instanceof MethodCall || $inner instanceof NullsafeMethodCall || $inner instanceof StaticCall) as $call) {
                /** @var MethodCall|NullsafeMethodCall|StaticCall $call */
                $this->recordAbilityChecks($call, isInner: true);
            }

            return NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof Closure || $node instanceof ArrowFunction) {
            $this->enterFunction($node);
        } elseif ($node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof StaticCall) {
            $this->recordCall($node);
            $this->recordAbilityChecks($node);
        } elseif ($node instanceof Return_) {
            $this->recordReturn($node);
        } else {
            $this->recordBinding($node);
        }

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if (($node instanceof Closure || $node instanceof ArrowFunction) && count($this->scopes) > 1) {
            array_pop($this->scopes);
        }

        return null;
    }

    private function scope(): VariableScope
    {
        return $this->scopes[count($this->scopes) - 1];
    }

    private function enterFunction(Closure|ArrowFunction $function): void
    {
        $outer = $this->scope();
        $scope = new VariableScope($function instanceof ArrowFunction ? $outer : null);

        foreach ($function instanceof Closure ? $function->uses : [] as $use) {
            if (is_string($use->var->name)) {
                $scope->bind($use->var->name, TypeTerm::variable($outer, $use->var->name));
            }

            // The closure can write a variable it takes by reference.
            if ($use->byRef) {
                $this->bind($use->var, null);
            }
        }

        $this->bindParameters($function, $scope);
        $first = $function->params[0] ?? null;

        if ($first?->type === null && $first?->var instanceof Variable && is_string($first->var->name)) {
            $scope->bind($first->var->name, $this->callbackValues[spl_object_id($function)] ?? null);
        }

        $this->scopes[] = $scope;
    }

    private function bindParameters(ClassMethod|Closure|ArrowFunction $function, VariableScope $scope): void
    {
        foreach ($this->reader->parameters($function->params, $function->getDocComment()?->getText()) as $name => $types) {
            $scope->bind($name, $this->stated($types));
        }
    }

    private function recordCall(MethodCall|NullsafeMethodCall|StaticCall $call): void
    {
        if (! $call->name instanceof Identifier) {
            return;
        }

        $receiver = $call instanceof StaticCall ? $this->staticReceiver($call) : $this->term($call->var);

        if ($receiver instanceof TypeTerm) {
            foreach ($call->getRawArgs() as $argument) {
                if ($argument instanceof Arg && ($argument->value instanceof Closure || $argument->value instanceof ArrowFunction)) {
                    $this->callbackValues[spl_object_id($argument->value)] = TypeTerm::callbackValue($receiver, $call->name->toString());
                }
            }

            $this->calls[] = [
                'on' => $receiver,
                'method' => $call->name->toString(),
                'onThis' => $call instanceof StaticCall || ($call->var instanceof Variable && $call->var->name === 'this'),
                'static' => $call instanceof StaticCall,
            ];
        }
    }

    /** @param  bool  $isInner  whether the call is in an anonymous class, where this method's variables do not exist */
    private function recordAbilityChecks(MethodCall|NullsafeMethodCall|StaticCall $call, bool $isInner = false): void
    {
        foreach (AbilityCheck::in($call, $this->fqcn, $this->method->name->toString()) as $check) {
            $isClassName = $check->model instanceof ClassConstFetch && $check->model->class instanceof Name && $check->model->name instanceof Identifier && $check->model->name->toString() === 'class';

            $this->abilityChecks[] = [
                'abilities' => $check->abilities,
                'model' => match (true) {
                    $isClassName => $this->objectTerm($check->model->class),
                    $isInner => null,
                    default => $this->term($check->model),
                },
            ];
        }
    }

    private function staticReceiver(StaticCall $call): ?TypeTerm
    {
        return $call->class instanceof Name ? $this->objectTerm($call->class) : null;
    }

    /** A `return` in a closure returns from the closure. */
    private function recordReturn(Return_ $return): void
    {
        if (count($this->scopes) === 1) {
            $this->returns[] = $return->expr instanceof Expr ? $this->term($return->expr) : TypeTerm::nothing();
        }
    }

    private function recordBinding(Node $node): void
    {
        if (UntypedWrites::anyName($node)) {
            $this->scope()->openToAnyWrite();
        }

        foreach (UntypedWrites::of($node) as $name) {
            $this->scope()->bind($name, null);
        }

        if ($node instanceof Assign && $node->var instanceof Variable) {
            $this->bind($node->var, $this->term($node->expr));
        } elseif ($node instanceof Foreach_) {
            $this->bind($node->valueVar, $this->elementTerm($node->expr));
        } elseif ($node instanceof Instanceof_ && $node->class instanceof Name) {
            $this->bind($node->expr, $this->stated($this->reader->native($node->class)));
        } elseif ($node instanceof Catch_ && $node->var instanceof Variable) {
            $this->bind($node->var, $this->stated(array_merge(...array_map($this->reader->native(...), array_values($node->types)))));
        }

        $docblock = $node->getDocComment()?->getText();

        if ($docblock !== null && str_contains($docblock, '@var')) {
            $this->recordVarTags($node, $docblock);
        }
    }

    /** A `@var Type $name` tag types that variable, and a `@var Type` tag the one the statement assigns. */
    private function recordVarTags(Node $node, string $docblock): void
    {
        foreach ($this->reader->named($docblock, 'var') as $name => $types) {
            $this->scope()->bind($name, $this->stated($types));
        }

        if ($node instanceof Expression && $node->expr instanceof Assign) {
            $this->bind($node->expr->var, $this->stated($this->reader->unnamed($docblock, 'var')));
        }
    }

    private function bind(Expr $target, ?TypeTerm $term): void
    {
        if ($target instanceof Variable && is_string($target->name)) {
            $this->scope()->bind($target->name, $term);
        }
    }

    /** @param  list<ReceiverType>  $types */
    private function stated(array $types): ?TypeTerm
    {
        return $types === [] ? null : TypeTerm::stated(ReceiverType::unique(array_map(fn (ReceiverType $type): ReceiverType => $type->on($this->fqcn), $types)));
    }

    /** The term for an expression's type, or null when nothing in it can state an app type. */
    private function term(Expr $expression): ?TypeTerm
    {
        return match (true) {
            $expression instanceof Variable => $this->variableTerm($expression),
            $expression instanceof Assign, $expression instanceof Clone_ => $this->term($expression->expr),
            $expression instanceof Coalesce => TypeTerm::any([$this->term($expression->left), $this->term($expression->right)]),
            $expression instanceof Ternary => TypeTerm::any([$this->term($expression->if ?? $expression->cond), $this->term($expression->else)]),
            $expression instanceof Match_ => TypeTerm::any(array_values(array_map(fn (MatchArm $arm): ?TypeTerm => $this->term($arm->body), $expression->arms))),
            $expression instanceof PropertyFetch, $expression instanceof NullsafePropertyFetch => $this->memberTerm($expression->var, $expression->name, TypeTerm::property(...)),
            $expression instanceof ArrayDimFetch => $this->elementTerm($expression->var),
            $expression instanceof ClassConstFetch => $this->constantTerm($expression),
            $expression instanceof New_ => $expression->class instanceof Name ? $this->builtTerm($expression->class) : null,
            $expression instanceof Throw_, $expression instanceof ConstFetch && $expression->name->toLowerString() === 'null' => TypeTerm::nothing(),
            $expression instanceof CallLike => $this->callTerm($expression),
            default => null,
        };
    }

    private function variableTerm(Variable $variable): ?TypeTerm
    {
        if (! is_string($variable->name)) {
            return null;
        }

        return $variable->name === 'this' ? TypeTerm::stated([ReceiverType::object($this->fqcn)]) : TypeTerm::variable($this->scope(), $variable->name);
    }

    /** @param  \Closure(TypeTerm, string): TypeTerm  $make */
    private function memberTerm(Expr $on, Node $name, \Closure $make): ?TypeTerm
    {
        $receiver = $name instanceof Identifier ? $this->term($on) : null;

        return $receiver instanceof TypeTerm && $name instanceof Identifier ? $make($receiver, $name->toString()) : null;
    }

    private function elementTerm(Expr $list): ?TypeTerm
    {
        $items = $this->term($list);

        return $items instanceof TypeTerm ? TypeTerm::element($items) : null;
    }

    private function constantTerm(ClassConstFetch $fetch): ?TypeTerm
    {
        $class = $fetch->class instanceof Name && $fetch->name instanceof Identifier ? $this->className($fetch->class) : null;

        return $class !== null && $fetch->name instanceof Identifier ? TypeTerm::constant($class, $fetch->name->toString()) : null;
    }

    private function callTerm(CallLike $call): ?TypeTerm
    {
        if ($call->isFirstClassCallable()) {
            return null;
        }

        $resolved = ContainerRequest::classOf($call);

        if ($resolved instanceof Name) {
            return $this->objectTerm($resolved);
        }

        if ($call instanceof MethodCall || $call instanceof NullsafeMethodCall) {
            return $this->memberTerm($call->var, $call->name, TypeTerm::call(...));
        }

        $class = $call instanceof StaticCall && $call->class instanceof Name ? $this->className($call->class) : null;

        return $class !== null && $call instanceof StaticCall && $call->name instanceof Identifier ? TypeTerm::staticCall($class, $call->name->toString()) : null;
    }

    private function objectTerm(Name $name): ?TypeTerm
    {
        $class = $this->className($name);

        return $class === null ? null : TypeTerm::stated([ReceiverType::object($class)]);
    }

    /** `new self` in a trait builds the class that uses the trait, and `new static` can build a subclass. */
    private function builtTerm(Name $name): ?TypeTerm
    {
        $class = $name->isSpecialClassName() ? null : $this->className($name);

        return $class === null ? $this->objectTerm($name) : TypeTerm::built($class);
    }

    private function className(Name $name): ?string
    {
        $class = AppFiles::receiverClass($name, $this->fqcn);

        return $class !== null && AppNamespace::isInApp($class) ? $class : null;
    }
}
