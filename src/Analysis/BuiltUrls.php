<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use SanderMuller\Richter\Support\AppFiles;
use Throwable;

/**
 * The tests that request a route by a URL they build, as `"/posts/{$post->id}/comments"` or
 * `config('app.url') . '/posts/' . $post->id`. {@see TestReferenceIndex} reads only a URL that stands
 * in the test as one string.
 *
 * Each such expression becomes a pattern, in which every part that is no literal can be anything. A
 * variable part that stands where the route has a parameter always fits. It can also stand for text
 * that the route has literally, as `Groups` in `url('Groups')` for `"/scim/v2/{$path}"`. That fits when
 * the test, or a support file it uses, has that text. When that leaves the pattern with no route at
 * all, it counts for each route it can mean.
 *
 * For test selection only: the report grades a route by the references {@see TestReferenceIndex} reads.
 *
 * @internal
 */
final class BuiltUrls
{
    /** Stands for a part of the URL that is no literal. */
    private const string ANY = "\0";

    /** Stands for a variable part before the path: a host, or a base path such as `/api/v2`. */
    private const string BASE = "?\0";

    /** A string next to a dot, a variable in a string, or a `sprintf()`. */
    private const string BUILDS_A_STRING = '/[\'"]\s*\.|\.\s*[\'"]|\{\$|"[^"\n]*\$\w|sprintf\s*\(/';

    /** @var array<string, list<string>> path segment => the files that hold it and build a string */
    private array $files = [];

    /** @var array<string, list<list<string>>> file => the path segments of each URL that it builds */
    private array $patterns = [];

    /** @var array<string, array<string, bool>> text => test file => whether the test has it */
    private array $having = [];

    /** @var array<string, list<string>> file and pattern => {@see fittingNoRoute()} */
    private array $fittingNoRoute = [];

    /** @var list<list<string>>|null the path segments of each registered route, null when the router is not available */
    private ?array $routes = null;

    private bool $routesRead = false;

    public function __construct(private readonly MemberMentions $mentions, private readonly TestSupportUsers $supportUsers, private readonly ?string $projectRoot = null) {}

    public function add(string $source, string $file): void
    {
        if (preg_match(self::BUILDS_A_STRING, $source) !== 1 || preg_match_all('#/([\w.\-]+)#', $source, $matches) === 0) {
            return;
        }

        foreach (array_unique($matches[1]) as $segment) {
            $this->files[$segment][] = $file;
        }
    }

    /**
     * The files that build a URL of the route. A support file stands for all the tests that use it.
     * When only some of them have the text that makes it a URL of this route, those tests are given.
     *
     * @return list<string>
     */
    public function requesting(string $routeNode): array
    {
        $parts = explode('::', $routeNode, 3);

        if ($parts[0] !== 'route' || ! isset($parts[2])) {
            return [];
        }

        $route = self::segmentsOf($parts[2]);
        $literals = array_filter($route, static fn (string $segment): bool => ! str_contains($segment, '{'));
        $requesting = [];

        foreach (array_unique(array_merge(...array_map(fn (string $segment): array => $this->files[$segment] ?? [], array_values($literals)))) as $file) {
            foreach ($this->patternsIn($file) as $pattern) {
                $texts = self::textsToFit($pattern, $route);
                $requesting = [...$requesting, ...$texts === null ? [] : $this->testsFitting($file, $pattern, $texts)];
            }
        }

        return array_values(array_unique($requesting));
    }

    /**
     * @param  list<string>  $pattern
     * @param  list<string>  $texts
     * @return list<string>
     */
    private function testsFitting(string $file, array $pattern, array $texts): array
    {
        if ($texts === []) {
            return [$file];
        }

        $tests = TestReferenceIndex::runnableOnly([$file]) === [] ? $this->supportUsers->runnableUsersOf([$file]) : [$file];

        if ($tests === null) {
            return [$file];
        }

        return [...$this->having($texts, $tests), ...$this->fittingNoRoute[implode('/', [$file, ...$pattern])] ??= $this->fittingNoRoute($pattern, $tests)];
    }

    /**
     * The tests that have the texts of no registered route for the pattern.
     *
     * @param  list<string>  $pattern
     * @param  list<string>  $tests
     * @return list<string>
     */
    private function fittingNoRoute(array $pattern, array $tests): array
    {
        foreach ($this->registeredRoutes() ?? [] as $route) {
            $texts = $tests === [] ? null : self::textsToFit($pattern, $route);
            $tests = $texts === null ? $tests : array_values(array_diff($tests, $this->having($texts, $tests)));
        }

        return $tests;
    }

    /**
     * The tests that have each of the texts, themselves or through a support file.
     *
     * @param  list<string>  $texts
     * @param  list<string>  $tests
     * @return list<string>
     */
    private function having(array $texts, array $tests): array
    {
        foreach ($texts as $text) {
            $known = $this->having[$text] ?? [];
            $asked = array_values(array_filter($tests, static fn (string $test): bool => ! isset($known[$test])));
            $having = $asked === [] ? [] : $this->mentions->among($asked, [$text]);
            $known += array_fill_keys($having, true) + array_fill_keys($asked, false);
            $this->having[$text] = $known;
            $tests = array_values(array_filter($tests, static fn (string $test): bool => $known[$test]));
        }

        return $tests;
    }

    /**
     * The texts that the variable parts of the pattern stand for when it is a URL of the route, or null
     * when it cannot be one. A variable part can hold more than one segment. Of several ways to fit, the
     * one with the fewest texts counts.
     *
     * @param  list<string>  $pattern
     * @param  list<string>  $route
     * @return list<string>|null
     */
    private static function textsToFit(array $pattern, array $route): ?array
    {
        if ($pattern === [] || $route === []) {
            return $pattern === [] && array_all($route, static fn (string $segment): bool => str_ends_with($segment, '?}')) ? [] : null;
        }

        if ($pattern[0] === self::BASE) {
            $path = array_slice($pattern, 1);

            return self::shortest([self::textsToFit($path, $route), self::textsToFit([self::ANY, ...$path], $route)]);
        }

        [$part, $segment] = [$pattern[0], $route[0]];
        $texts = str_contains($segment, '{') ? [] : self::textsInSegment($part, $segment);
        $ways = str_ends_with($segment, '?}') ? [self::textsToFit($pattern, array_slice($route, 1))] : [];

        if ($texts !== null) {
            foreach ([array_slice($pattern, 1), ...str_ends_with($part, self::ANY) ? [[self::ANY, ...array_slice($pattern, 1)]] : []] as $rest) {
                $after = self::textsToFit($rest, array_slice($route, 1));
                $ways[] = $after === null ? null : [...$texts, ...$after];
            }
        }

        return self::shortest($ways);
    }

    /**
     * @param  list<list<string>|null>  $ways
     * @return list<string>|null
     */
    private static function shortest(array $ways): ?array
    {
        $ways = array_filter($ways, is_array(...));
        usort($ways, static fn (array $a, array $b): int => count($a) <=> count($b));

        return $ways[0] ?? null;
    }

    /** @return list<string>|null */
    private static function textsInSegment(string $part, string $segment): ?array
    {
        $regex = '/^' . implode('(.*)', array_map(static fn (string $literal): string => preg_quote($literal, '/'), explode(self::ANY, $part))) . '$/';

        return preg_match($regex, $segment, $matches) === 1 ? array_values(array_filter(array_slice($matches, 1), static fn (string $text): bool => $text !== '')) : null;
    }

    /** @return list<list<string>>|null */
    private function registeredRoutes(): ?array
    {
        if (! $this->routesRead) {
            $this->routesRead = true;

            try {
                $this->routes = array_values(array_map(static fn (RoutingRoute $route): array => self::segmentsOf($route->uri()), Route::getRoutes()->getRoutes()));
            } catch (Throwable) {
                // Without the routes, a pattern counts for each route it can mean.
            }
        }

        return $this->routes;
    }

    /** @return list<list<string>> */
    private function patternsIn(string $file): array
    {
        return $this->patterns[$file] ??= $this->read($file);
    }

    /** @return list<list<string>> */
    private function read(string $file): array
    {
        $path = $this->projectRoot === null ? $file : "{$this->projectRoot}/{$file}";
        $ast = is_file($path) ? AppFiles::parseResolved((string) file_get_contents($path)) : null;
        $patterns = [];
        $inner = [];

        foreach (new NodeFinder()->find($ast ?? [], static fn (Node $node): bool => $node instanceof Concat || $node instanceof InterpolatedString || $node instanceof FuncCall) as $node) {
            // The outermost concatenation comes first, and holds the text of those inside it.
            if (! $node instanceof Expr || isset($inner[spl_object_id($node)])) {
                continue;
            }

            $pattern = $this->pathOf(self::textOf($node, $inner));

            if ($pattern !== null) {
                $patterns[] = $pattern;
            }
        }

        return $patterns;
    }

    /**
     * The text of the expression, with {@see ANY} for each part that is no literal.
     *
     * @param  array<int, true>  $read  the expressions whose text the result holds
     */
    private static function textOf(Expr $expression, array &$read): string
    {
        $read[spl_object_id($expression)] = true;

        if ($expression instanceof String_) {
            return $expression->value;
        }

        if ($expression instanceof Concat) {
            return self::textOf($expression->left, $read) . self::textOf($expression->right, $read);
        }

        if ($expression instanceof InterpolatedString) {
            return implode('', array_map(static fn (Node $part): string => $part instanceof InterpolatedStringPart ? $part->value : self::ANY, $expression->parts));
        }

        $format = $expression instanceof FuncCall && $expression->name instanceof Name && $expression->name->toLowerString() === 'sprintf' ? ($expression->args[0] ?? null) : null;

        return $format instanceof Arg && $format->value instanceof String_
            ? (string) preg_replace('/%(?:\d+\$)?[-+0-9.\']*[a-zA-Z]/', self::ANY, $format->value->value)
            : self::ANY;
    }

    /**
     * The path segments of a URL, without the host and the query. Null for a text that is no URL, or
     * that names no segment.
     *
     * @return list<string>|null
     */
    private function pathOf(string $text): ?array
    {
        $path = (string) preg_replace(['#^(?:https?|\x00)://[^/]*#', '/[?\#].*$/s'], '', $text);
        $isUrl = preg_match('#^(?:/|\x00.*/)#', $path) === 1 && preg_match('/[\s"\'<>]/', $path) !== 1 && preg_match('#[^/\x00]#', $path) === 1;

        if (! $isUrl) {
            return null;
        }

        $segments = self::segmentsOf((string) preg_replace('#^\x00+/#', '/', $path));

        return str_starts_with($path, self::ANY) ? [self::BASE, ...$segments] : $segments;
    }

    /** @return list<string> */
    private static function segmentsOf(string $path): array
    {
        return array_values(array_filter(explode('/', $path), static fn (string $segment): bool => $segment !== ''));
    }
}
