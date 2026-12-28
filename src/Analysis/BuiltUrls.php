<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * The tests that request a route by a URL they build, as `'/posts/' . $post->id . '/comments'` or
 * `"/api/{$path}"`. {@see TestReferenceIndex} reads only a string that starts with `/` and has literal
 * text wherever the route has it.
 *
 * A route name that a test builds, as `route("posts.{$action}")`, is matched the same way, with the
 * parts between its dots for the path segments.
 *
 * Each such URL is a pattern ({@see BuiltUrlPatterns}). A variable part fits a route parameter. It can
 * also stand for text that the route has literally, as `posts` in `url('posts')` for
 * `"/api/{$path}"`. That fits when a string in the test, or in a support file it uses, has that
 * text ({@see MemberMentions}). When the strings of a test give the pattern no such route, it counts for each route it can
 * mean.
 *
 * For test selection only: a match is too loose to grade a route in the report.
 *
 * @internal
 */
final class BuiltUrls
{
    /** A string next to a dot, a variable in a string, a heredoc, or a call that joins strings. */
    private const string BUILDS_A_STRING = '/[\'"]\s*\.|\.=?\s*[\'"]|\{\$|"[^"\n]*\$\w|<<<|(?:sprintf|implode|join|url|URL::to)\s*\(/';

    /** A route name that is not one literal. The key of these files in {@see $files}. */
    private const string BUILDS_A_ROUTE_NAME = '/route\s*\(\s*(?![\'"][^\'"$]*[\'"]\s*[,)])/i';

    /** @var array<string, list<string>> path segment, or {@see BUILDS_A_ROUTE_NAME} => the files that hold it and build a string */
    private array $files = [];

    /** @var array<string, list<array{path: non-empty-list<string>, isName: bool, callers: list<string>|null}>> */
    private array $patterns = [];

    /** @var array<string, array<string, bool>> text after `/` or `.` => test file => whether a string of the test has it */
    private array $having = [];

    /** @var array<string, list<string>> file and pattern => {@see fittingNoRoute()} */
    private array $fittingNoRoute = [];

    /** @var list<array{uri: list<string>, name: list<string>}>|null the path segments of each registered route, and the parts of its name */
    private ?array $routes = null;

    public function __construct(private readonly MemberMentions $mentions, private readonly TestSupportUsers $supportUsers, private readonly ?string $projectRoot = null) {}

    public function add(string $source, string $file): void
    {
        if (preg_match(self::BUILDS_A_STRING, $source) !== 1) {
            return;
        }

        if (preg_match(self::BUILDS_A_ROUTE_NAME, $source) === 1) {
            $this->files[self::BUILDS_A_ROUTE_NAME][] = $file;
        }

        // `url('posts', [$id])` adds the slash itself.
        if (! str_contains($source, '/') && preg_match('/\burl\s*\(|\bURL::to\s*\(/', $source) !== 1) {
            return;
        }

        // `(*SKIP)(*F)` is only for speed: without it the regex tries a run that no `/` follows again from
        // each character.
        preg_match_all('#(?<=[/\'"])[\w.\-]++|[\w.\-]++(?:(?=/)|(*SKIP)(*F))#', $source, $matches);

        // The empty segment holds every file, for a route such as `/@{user}`.
        foreach (array_unique(['', ...$matches[0]]) as $segment) {
            $this->files[$segment][] = $file;
        }
    }

    /**
     * The tests that build a URL or the name of the route, and each support file that does and whose users cannot
     * be listed.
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
        $names = array_column(array_filter($this->registeredRoutes(), static fn (array $registered): bool => $registered['uri'] === $route && $registered['name'] !== ['']), 'name');
        $literals = array_values(array_filter($route, static fn (string $segment): bool => ! str_contains($segment, '{')));
        $keys = [...$literals === [] ? [''] : $literals, ...$names === [] ? [] : [self::BUILDS_A_ROUTE_NAME]];
        $files = array_map(fn (string $key): array => $this->files[$key] ?? [], $keys);
        $requesting = [];

        foreach (array_unique(array_merge(...$files)) as $file) {
            foreach ($this->patternsIn($file) as $pattern) {
                foreach ($pattern['isName'] ? $names : [$route] as $target) {
                    $texts = self::textsToFit($pattern['path'], $target);

                    if ($texts !== null) {
                        $requesting = [...$requesting, ...$this->testsFitting($file, $pattern, $texts)];
                    }
                }
            }
        }

        return array_values(array_unique($requesting));
    }

    /**
     * @param  array{path: non-empty-list<string>, isName: bool, callers: list<string>|null}  $pattern
     * @param  list<string>  $texts
     * @return list<string>
     */
    private function testsFitting(string $file, array $pattern, array $texts): array
    {
        ['path' => $path, 'isName' => $isName, 'callers' => $callers] = $pattern;
        $tests = $this->mentions->isSupport($file) ? $this->supportUsers->runnableUsersOf([$file]) ?? [] : [$file];

        if ($tests === []) {
            return [$file];
        }

        // Every test uses the base test case, and only some call the method that builds the URL. When none
        // does, a package can call it.
        if ($callers !== null && $callers !== [] && $tests !== [$file]) {
            $calling = $this->mentions->among($tests, $callers, $file);
            $tests = $calling === [] ? $tests : $calling;
        }

        return $texts === [] ? $tests : [
            ...$this->having($texts, $tests, $isName),
            ...$this->fittingNoRoute[implode('/', [$file, $isName ? 'name' : 'uri', ...$callers ?? [], ...$path])] ??= $this->fittingNoRoute($path, $tests, $isName),
        ];
    }

    /**
     * The tests whose strings make the pattern a URL of no registered route. A route that fits by its
     * parameters alone says nothing, because the variable part can still be text.
     *
     * @param  non-empty-list<string>  $path
     * @param  list<string>  $tests
     * @return list<string>
     */
    private function fittingNoRoute(array $path, array $tests, bool $isName): array
    {
        foreach (array_column($this->registeredRoutes(), $isName ? 'name' : 'uri') as $route) {
            $texts = $tests === [] ? null : self::textsToFit($path, $route);
            $tests = $texts === null || $texts === [] ? $tests : array_values(array_diff($tests, $this->having($texts, $tests, $isName)));
        }

        return $tests;
    }

    /**
     * The tests that have each of the texts at the start of a string, of a path segment, or of a part of a
     * route name, themselves or through a support file.
     *
     * @param  non-empty-list<string>  $texts
     * @param  list<string>  $tests
     * @return list<string>
     */
    private function having(array $texts, array $tests, bool $isName): array
    {
        foreach ($texts as $text) {
            $start = $isName ? ".{$text}" : "/{$text}";
            $known = $this->having[$start] ?? [];
            $asked = array_values(array_filter($tests, static fn (string $test): bool => ! isset($known[$test])));
            $having = $asked === [] ? [] : $this->mentions->among($asked, ["'{$text}", "\"{$text}", $start]);
            $known += array_fill_keys($having, true) + array_fill_keys($asked, false);
            $this->having[$start] = $known;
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

        if ($pattern[0] === BuiltUrlPatterns::BASE) {
            $path = array_slice($pattern, 1);

            return self::shortest([self::textsToFit($path, $route), self::textsToFit([BuiltUrlPatterns::ANY, ...$path], $route)]);
        }

        [$part, $segment] = [$pattern[0], $route[0]];
        $texts = self::textsInSegment($part, $segment);
        $ways = str_ends_with($segment, '?}') ? [self::textsToFit($pattern, array_slice($route, 1))] : [];

        if ($texts !== null) {
            foreach ([array_slice($pattern, 1), ...str_ends_with($part, BuiltUrlPatterns::ANY) ? [[BuiltUrlPatterns::ANY, ...array_slice($pattern, 1)]] : []] as $rest) {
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
        if (str_contains($segment, '{')) {
            // `/@{user}` and `/invoice-{id}.pdf`: the text before the parameter has to agree.
            $before = strstr($segment, '{', before_needle: true);
            $given = substr($part, 0, strcspn($part, BuiltUrlPatterns::ANY . BuiltUrlPatterns::KEY));

            return $given === $part || strlen($given) >= strlen((string) $before)
                ? (str_starts_with($given, (string) $before) ? [] : null)
                : (str_starts_with((string) $before, $given) ? [] : null);
        }

        $regex = '/^' . implode('(.*)', array_map(static fn (string $literal): string => preg_quote($literal, '/'), explode(BuiltUrlPatterns::ANY, $part))) . '$/';
        $regex = str_replace(BuiltUrlPatterns::KEY, $part === BuiltUrlPatterns::KEY ? '\d+' : '.+', $regex);

        return preg_match($regex, $segment, $matches) === 1 ? array_values(array_filter(array_slice($matches, 1), static fn (string $text): bool => $text !== '')) : null;
    }

    /** @return list<array{uri: list<string>, name: list<string>}> none when the router is not available, and a pattern then counts for each route it can mean */
    private function registeredRoutes(): array
    {
        try {
            return $this->routes ??= array_values(array_map(static fn (RoutingRoute $route): array => ['uri' => self::segmentsOf($route->uri()), 'name' => explode('.', (string) $route->getName())], Route::getRoutes()->getRoutes()));
        } catch (Throwable) {
            return $this->routes = [];
        }
    }

    /** @return list<array{path: non-empty-list<string>, isName: bool, callers: list<string>|null}> */
    private function patternsIn(string $file): array
    {
        $path = $this->projectRoot === null ? $file : "{$this->projectRoot}/{$file}";

        return $this->patterns[$file] ??= is_file($path) ? BuiltUrlPatterns::in((string) file_get_contents($path), $this->mentions->isInherited($file)) : [];
    }

    /** @return list<string> */
    private static function segmentsOf(string $path): array
    {
        return array_values(array_filter(explode('/', $path), static fn (string $segment): bool => $segment !== ''));
    }
}
