<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Const_;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignOp\Concat as AppendAssign;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\Cast\String_ as StringCast;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\PropertyItem;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\StaticVar;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Global_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use SanderMuller\Richter\Support\AppFiles;

/**
 * The URLs and the route names that one test file builds from literals and variables. Each is a list of
 * path segments, or of the parts of the name between its dots, in which a variable part is {@see ANY} or
 * {@see KEY}.
 *
 * A constant, a property or a variable with one literal value in the file stands for that value.
 *
 * @internal
 */
final class BuiltUrlPatterns extends NodeVisitorAbstract
{
    /** Stands for a part of the URL that is no literal, and that can hold any text. */
    public const string ANY = "\0";

    /** Stands for the key of a model or a number. A segment that holds only a key is literal text of a route when the text is a number. */
    public const string KEY = "\1";

    /** Stands for a variable part before the path: a host, or a base path such as `/api/v2`. */
    public const string BASE = "?\0";

    /** Stands after a segment that can be absent, as for `$parts` in `url('/posts', $parts)`. */
    private const string OPTIONAL = "\2";

    private const string KEY_NAME = '/(?:^|_)(?:id|uuid|ulid)$|(?:Id|Uuid|Ulid)$|^get(?:Route)?Key$/';

    /** Methods that run without a call in the test. */
    private const string RUNS_UNCALLED = '/^(?:__\w+|setUp\w*|tearDown\w*|test\w*)$/';

    /** @var array<string, string|null> constant, property or variable => its literal value, null when it has more than one */
    private array $values = [];

    /** @var array<string, true> the names that a `.=` adds to, whose first value holds only there */
    private array $grown = [];

    /** @var list<array{expression: Expr, function: string|null}> the expressions that build a string, a larger one before its parts */
    private array $strings = [];

    /** @var array<string, array<string, true>> function => the names it reads or calls */
    private array $namesIn = [];

    /** @var array<string, true> functions that can run without a name in the test */
    private array $uncalled = [];

    /** @var list<string> the functions around the current node */
    private array $within = [];

    /** @var array<int|string, true> the expressions that are the name in a call such as `route()`, and the variables that hold one */
    private array $routeNames = [];

    /** @var array<int, string> the expression => the variable or the property it is assigned to */
    private array $assigned = [];

    /** @var array<int, true> the expressions whose text a larger expression holds */
    private array $read = [];

    private bool $isInConcreteClass = false;

    private function __construct(private readonly bool $isInherited) {}

    /**
     * @param  bool  $isInherited  whether a test can extend a class of the file or use its trait, and then
     *   give a property or a constant another value
     * @return list<array{path: non-empty-list<string>, isName: bool, callers: list<string>|null}> `callers` are the functions of the file that build the URL, themselves or by a call, null when
     *   the test need not name one
     */
    public static function in(string $source, bool $isInherited): array
    {
        $reader = new self($isInherited);
        new NodeTraverser($reader)->traverse(AppFiles::parse($source) ?? []);
        $patterns = [];

        foreach ($reader->strings as ['expression' => $expression, 'function' => $function]) {
            if (isset($reader->read[spl_object_id($expression)])) {
                continue;
            }

            $text = $reader->textOf($expression);

            foreach (array_unique([str_replace(self::OPTIONAL, '', $text), (string) preg_replace('#/?[^/]*\x02#', '', $text)]) as $variant) {
                // A test can have a `route()` method of its own that takes a path.
                $isName = $reader->isRouteName($expression) && ! str_contains($variant, '/');
                $path = $isName ? self::nameOfRoute($variant) : self::pathOf($variant);

                if ($path !== null) {
                    $patterns[] = ['path' => $path, 'isName' => $isName, 'callers' => $function === null ? null : $reader->callersOf($function)];
                }
            }
        }

        return $patterns;
    }

    public function enterNode(Node $node): null
    {
        if ($node instanceof ClassLike) {
            $this->isInConcreteClass = $node instanceof Class_ && ! $node->isAbstract();
        }

        if ($node instanceof ClassMethod || $node instanceof Function_) {
            $name = $node->name->toString();
            $this->within[] = $name;
            $this->namesIn[$name] ??= [];

            // A package can call a method of an object, such as `url()` of a Dusk page.
            if ($this->isInConcreteClass || $node->attrGroups !== [] || preg_match(self::RUNS_UNCALLED, $name) === 1 || str_contains((string) $node->getDocComment()?->getText(), '@test')) {
                $this->uncalled[$name] = true;
            }
        }

        $this->readValue($node);

        if (($node instanceof FuncCall || $node instanceof StaticCall || $node instanceof MethodCall) && in_array($this->nameOf($node), ['route', 'to_route', 'signedRoute', 'temporarySignedRoute'], strict: true)) {
            $this->readRouteName($node);
        }

        if ($node instanceof Assign) {
            $this->assigned[spl_object_id($node->expr)] = (string) $this->valueName($node->var);
        }

        if ($node instanceof Expr && $this->buildsAString($node)) {
            $this->strings[] = ['expression' => $node, 'function' => $this->within[0] ?? null];
        }

        $used = $this->nameOf($node);

        if ($used !== null) {
            foreach ($this->within as $function) {
                $this->namesIn[$function][$used] = true;
            }
        }

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if ($node instanceof ClassMethod || $node instanceof Function_) {
            array_pop($this->within);
        }

        return null;
    }

    private function readRouteName(FuncCall|StaticCall|MethodCall $call): void
    {
        foreach ($call->getRawArgs() as $position => $argument) {
            if ($argument instanceof Arg && ($argument->name?->toString() ?? $position) === ($argument->name === null ? 0 : 'name')) {
                $this->routeNames[spl_object_id($argument->value)] = true;
                $this->routeNames[(string) $this->valueName($argument->value)] = true;
            }
        }
    }

    private function isRouteName(Expr $expression): bool
    {
        $variable = $this->assigned[spl_object_id($expression)] ?? '';

        return isset($this->routeNames[spl_object_id($expression)]) || ($variable !== '' && isset($this->routeNames[$variable]));
    }

    /**
     * The function and those of the file that call it, or null when one of them runs without a call in
     * the test.
     *
     * @return list<string>|null
     */
    private function callersOf(string $function): ?array
    {
        $callers = [$function => true];

        do {
            $count = count($callers);
            $callers += array_filter(array_map(static fn (array $names): bool => array_intersect_key($names, $callers) !== [], $this->namesIn));
        } while (count($callers) !== $count);

        return array_intersect_key($callers, $this->uncalled) === [] ? array_map(strval(...), array_keys($callers)) : null;
    }

    private function buildsAString(Node $node): bool
    {
        return $node instanceof Concat || $node instanceof AppendAssign || $node instanceof InterpolatedString || $this->isSprintf($node) || JoinedSegments::in($node) !== [];
    }

    private function isSprintf(Node $node): bool
    {
        return $node instanceof FuncCall && $this->nameOf($node) === 'sprintf';
    }

    /** The name of the member, the variable or the function that the node reads or calls. */
    private function nameOf(Node $node): ?string
    {
        return match (true) {
            $node instanceof Variable => is_string($node->name) ? $node->name : null,
            $node instanceof PropertyFetch, $node instanceof NullsafePropertyFetch, $node instanceof StaticPropertyFetch,
            $node instanceof MethodCall, $node instanceof NullsafeMethodCall, $node instanceof StaticCall,
            $node instanceof ClassConstFetch => $node->name instanceof Identifier ? $node->name->toString() : null,
            $node instanceof FuncCall => $node->name instanceof Name ? $node->name->getLast() : null,
            default => null,
        };
    }

    private function readValue(Node $node): void
    {
        [$name, $value] = match (true) {
            $node instanceof Const_ => ["::{$node->name->toString()}", $node->value],
            $node instanceof PropertyItem => ["->{$node->name->toString()}", $node->default],
            $node instanceof Assign => [$this->valueName($node->var), $node->expr],
            $node instanceof Param => [$this->valueName($node->var), null],
            default => [null, null],
        };

        if ($name !== null) {
            $literal = $value instanceof String_ ? $value->value : null;
            $this->values[$name] = array_key_exists($name, $this->values) && $this->values[$name] !== $literal ? null : $literal;
        }

        $this->readWrites($node);
    }

    /** A variable that something other than a plain assignment writes has no known value. */
    private function readWrites(Node $node): void
    {
        $written = match (true) {
            $node instanceof Assign && ($node->var instanceof List_ || $node->var instanceof Array_) => [$node->var],
            $node instanceof Foreach_ => [$node->keyVar, $node->valueVar],
            $node instanceof AssignRef => [$node->var, $node->expr],
            $node instanceof AssignOp, $node instanceof StaticVar => [$node->var],
            $node instanceof Global_ => $node->vars,
            default => [],
        };

        foreach (new NodeFinder()->find(array_filter($written), fn (Node $part): bool => $this->valueName($part) !== null) as $part) {
            $name = (string) $this->valueName($part);
            $node instanceof AppendAssign ? $this->grown[$name] = true : $this->values[$name] = null;
        }
    }

    /** The key of the expression in {@see $values}. */
    private function valueName(Node $node): ?string
    {
        $name = $this->nameOf($node);

        return match (true) {
            $name === null => null,
            $node instanceof Variable => "\${$name}",
            $node instanceof PropertyFetch => $node->var instanceof Variable && $node->var->name === 'this' ? "->{$name}" : null,
            $node instanceof StaticPropertyFetch => $node->class instanceof Name && $node->class->isSpecialClassName() ? "->{$name}" : null,
            $node instanceof ClassConstFetch => $node->class instanceof Name && $node->class->isSpecialClassName() ? "::{$name}" : null,
            default => null,
        };
    }

    /** The text of the expression, with {@see ANY} or {@see KEY} for each part that is no literal. */
    private function textOf(Node $node): string
    {
        $this->read[spl_object_id($node)] = true;

        if ($node instanceof String_ || $node instanceof Int_ || $node instanceof InterpolatedStringPart) {
            return (string) $node->value;
        }

        if ($node instanceof Concat) {
            return $this->textOf($node->left) . $this->textOf($node->right);
        }

        if ($node instanceof AppendAssign) {
            return ($this->values[(string) $this->valueName($node->var)] ?? $this->textOf($node->var)) . $this->textOf($node->expr);
        }

        if ($node instanceof InterpolatedString) {
            return implode('', array_map($this->textOf(...), $node->parts));
        }

        if ($node instanceof StringCast) {
            return $this->textOf($node->expr);
        }

        $parts = JoinedSegments::in($node);

        if ($parts !== []) {
            $texts = array_map(fn (Expr|ArrayItem $part): string => $part instanceof ArrayItem ? $this->textOf($part->value) . self::OPTIONAL : $this->textOf($part), $parts);

            // Laravel puts the segments before the query of the path.
            return implode('/', [(string) preg_replace('/\?.*$/s', '', $texts[0]), ...array_slice($texts, 1)]);
        }

        $format = $this->isSprintf($node) && $node instanceof FuncCall ? ($node->args[0] ?? null) : null;

        if ($format instanceof Arg && $format->value instanceof String_) {
            return (string) preg_replace(['/%(?:\d+\$)?[-+0-9.\']*[du]/', '/%(?:\d+\$)?[-+0-9.\']*[a-zA-Z]/', '/%%/'], [self::KEY, self::ANY, '%'], $format->value->value);
        }

        $value = $this->valueName($node);

        return $value === null || ! isset($this->values[$value]) || isset($this->grown[$value]) || $this->canBeReplaced($node)
            ? (preg_match(self::KEY_NAME, (string) $this->nameOf($node)) === 1 ? self::KEY : self::ANY)
            : $this->values[$value];
    }

    /** Whether a child class or a test that uses the trait can give the property or the constant another value. */
    private function canBeReplaced(Node $node): bool
    {
        return $this->isInherited && ($node instanceof PropertyFetch || $node instanceof StaticPropertyFetch
            || ($node instanceof ClassConstFetch && $node->class instanceof Name && $node->class->toLowerString() === 'static'));
    }

    /**
     * The path segments of a URL, without the host and the query. Null for a text that is no URL, or
     * that has too little literal text to say which route it means.
     *
     * @return non-empty-list<string>|null
     */
    private static function pathOf(string $text): ?array
    {
        $text = (string) preg_replace(['/\x00+/', '#^(?:https?|\x00)://[^/?\#]*#', '/[?\#].*$/s'], [self::ANY, '', ''], $text);

        if (! str_contains($text, '/') || preg_match('/[\s"\'<>\\\\]/', $text) === 1) {
            return null;
        }

        // `config('app.url') . '/posts'` and `"{$tenant}.example.test/posts"`
        $path = (string) preg_replace('#^\x00(?:[.:][^/]*)?/#', '/', $text);
        $segments = array_values(array_filter(explode('/', $path), static fn (string $segment): bool => $segment !== ''));

        if (str_starts_with($text, self::ANY)) {
            array_unshift($segments, self::BASE);
        }

        return self::withLiteral($segments);
    }

    /**
     * The parts of a route name between its dots, or null as for {@see pathOf()}.
     *
     * @return non-empty-list<string>|null
     */
    private static function nameOfRoute(string $text): ?array
    {
        return preg_match('/^[\w.\-:\x00\x01]+$/', $text) === 1 ? self::withLiteral(explode('.', (string) preg_replace('/\x00+/', self::ANY, $text))) : null;
    }

    /**
     * @param  list<string>  $segments
     * @return non-empty-list<string>|null
     */
    private static function withLiteral(array $segments): ?array
    {
        $isLiteral = array_any($segments, static fn (string $segment): bool => preg_match('/[\x00\x01]/', $segment) !== 1) || preg_match('/^[^\x00\x01?]/', $segments[0] ?? '') === 1;

        return $isLiteral && $segments !== [] ? $segments : null;
    }
}
