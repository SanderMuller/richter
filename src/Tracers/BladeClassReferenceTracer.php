<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use Illuminate\Database\Eloquent\Model;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionException;
use ReflectionMethod;
use SanderMuller\Richter\Graph\BladeViews;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\FrameworkHooks;
use SanderMuller\Richter\Support\LoadableClass;
use Symfony\Component\Finder\Finder;

/**
 * A view that names an app class runs that class's code, but the PHP tracers do not read Blade. So an
 * enum whose cases a view lists, or a helper that a view calls, had no edge from the view, and a change
 * to it reached none of the tests that render the view.
 *
 * Draws the edge that the same expression gets in a PHP method: a `static-call` to a method that the
 * app declares, and a `references-constant` to a constant or an enum case on its declaring class. A
 * static call to a method that the app does not declare, such as `cases()`, a query on a model or a
 * magic method, links the class node: the view then works with values of the class, and the calls
 * on those values are untyped. Names resolve against the view's own imports, the `use` lines of a
 * `@php` block and the `@use` directive.
 *
 * An object that a view gets with `new`, `app()` or `@inject` links the whole class ({@see ViewClassUse}):
 * the calls on it can be anywhere in the view. A method called on an enum case links that method. A class
 * named by `::class` gets a `names-class` edge, as in PHP. There a model or a controller links nothing:
 * `@can('create', Post::class)` and `action([PostController::class, 'index'])` run neither, and most views
 * have one.
 *
 * Dev/CI tooling only.
 *
 * @internal
 */
final class BladeClassReferenceTracer
{
    private const string VIEWS_DIR = '/resources/views';

    private const string COMMENT_PATTERN = '/\{\{--.*?--\}\}/s';

    /**
     * A `use` statement at the start of a line, as in a `@php` block: `use App\Enums\Status as State;`,
     * `use App\Enums\Status, App\Enums\Tab;` or `use App\Enums\{Status, Tab};`.
     */
    private const string USE_PATTERN = '/^\s*use\s+(\\\\?[A-Za-z_][\w\\\\\s,{}]*?)\s*;/m';

    /** `@use('App\Enums\Status')`, `@use('App\Enums\Status', 'State')` or `@use('App\Enums\{Status, Tab}')`. */
    private const string USE_DIRECTIVE_PATTERN = '/@use\s*\(\s*[\'"]([^\'"]+)[\'"]\s*(?:,\s*[\'"](\w+)[\'"]\s*)?\)/';

    /** One name of an import clause, with its optional alias. */
    private const string IMPORT_NAME_PATTERN = '/^\\\\?([A-Za-z_][\w\\\\]*)(?:\s+as\s+(\w+))?$/';

    /** A group import: the prefix before `{`, and the names inside the braces. */
    private const string GROUP_PATTERN = '/^\\\\?([\w\\\\]*\\\\)\{([^{}]*)\}$/';

    private const string NAME = '\\\\?[A-Za-z_]\w*(?:\\\\[A-Za-z_]\w*)*';

    /**
     * `Status::cases()`, `\App\Enums\Status::Draft`, `Status::Draft->label()`; not `$status::cases()`. The last
     * group matches when nothing is called on what `label()` returns.
     */
    private const string STATIC_PATTERN = '/(?<![\w\\\\$])(' . self::NAME . ')::([A-Za-z_]\w*)(?:(\s*\()|\s*\??->\s*(\w+)\s*(?=\()(\((?:[^()]|\([^()]*+\))*+\)(?!\s*\??->))?)?/';

    /** `new Printer`, or the class in `app(Printer::class)`, `App::make(Printer::class)` and `app()->make(Printer::class)`. */
    private const string OBJECT_PATTERN = '/(?|\bnew\s+(' . self::NAME . ')|(?:(?<![\w\\\\$>:])(?:app|resolve)|\bApp::make|\bapp\(\)->make)\s*\(\s*(' . self::NAME . ')::class\b)/';

    /** `@inject('printer', 'App\Printer')`. */
    private const string INJECT_PATTERN = '/@inject\s*\(\s*[\'"]\w+[\'"]\s*,\s*[\'"]([\w\\\\]+)[\'"]/';

    /** @return list<array{source: string, target: string, type: string}> */
    public function trace(string $projectRoot): array
    {
        $viewsRoot = $projectRoot . self::VIEWS_DIR;

        if (! is_dir($viewsRoot)) {
            return [];
        }

        $edges = [];

        foreach (Finder::create()->files()->in($viewsRoot)->name('*.blade.php') as $file) {
            $view = BladeViews::viewNameFromPath(substr($file->getPathname(), strlen($projectRoot) + 1));

            if ($view === null) {
                continue;
            }

            $source = BladeViews::nodeId($view);

            foreach ($this->referencesIn((string) file_get_contents($file->getPathname())) as $reference) {
                $edges[] = ['source' => $source, ...$reference];
            }
        }

        return AppFiles::dedupeEdges($edges, byType: true);
    }

    /**
     * The app members and classes one view uses. Pure over the source, so the parsing is
     * testable without a filesystem.
     *
     * @return list<array{target: string, type: string}>
     */
    public function referencesIn(string $content): array
    {
        $content = (string) preg_replace(self::COMMENT_PATTERN, '', $content);

        $imports = $this->imports($content);
        $references = [];

        foreach ($this->objectsIn($content, $imports) as $class) {
            array_push($references, ...ViewClassUse::references($class));
        }

        preg_match_all(self::STATIC_PATTERN, $content, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        foreach ($matches as $match) {
            $class = $this->appClass($this->resolve((string) $match[1], $imports));

            if ($class !== null) {
                array_push($references, ...$this->memberReferences($class, (string) $match[2], isset($match[3]), $match[4], isset($match[5])));
            }
        }

        return array_values(array_unique($references, SORT_REGULAR));
    }

    /**
     * The classes of the objects a view builds, takes from the container or gets from `@inject`.
     *
     * @param  array<string, string>  $imports
     * @return list<class-string>
     */
    private function objectsIn(string $content, array $imports): array
    {
        preg_match_all(self::OBJECT_PATTERN, $content, $built);
        preg_match_all(self::INJECT_PATTERN, $content, $injected);

        $names = [
            ...array_map(fn (string $name): string => $this->resolve($name, $imports), $built[1]),
            ...array_map(static fn (string $name): string => ltrim(str_replace('\\\\', '\\', $name), '\\'), $injected[1]),
        ];

        return array_values(array_filter(array_map($this->appClass(...), $names), is_string(...)));
    }

    /**
     * What `Status::cases()`, `Status::Draft`, `Status::Draft->label()` or `Status::class` links.
     *
     * @param  class-string  $class
     * @return list<array{target: string, type: string}>
     */
    private function memberReferences(string $class, string $member, bool $isCall, ?string $method, bool $isLast): array
    {
        if ($member === 'class') {
            return is_subclass_of($class, Model::class) || str_ends_with($class, 'Controller') ? [] : ViewClassUse::references($class, FrameworkHooks::NAMES_CLASS);
        }

        if ($isCall) {
            return [$this->callReference($class, $member)];
        }

        $constant = $this->constantReference($class, $member);
        $references = $constant === null ? [] : [$constant];

        if ($method === null || ! enum_exists($class)) {
            return $references;
        }

        // Most views ask a case for one label, so a change to another method of the enum does not reach them.
        return [...$references, ...$isLast ? [[...$this->callReference($class, $method), 'type' => ViewClassUse::EDGE_TYPE]] : ViewClassUse::references($class)];
    }

    /**
     * Imported names, keyed by alias.
     *
     * @return array<string, string>
     */
    private function imports(string $content): array
    {
        $imports = [];

        foreach ([self::USE_PATTERN, self::USE_DIRECTIVE_PATTERN] as $pattern) {
            preg_match_all($pattern, $content, $matches, PREG_SET_ORDER);

            foreach ($matches as $match) {
                $imports = [...$imports, ...$this->clauseImports(trim($match[1]), $match[2] ?? '')];
            }
        }

        return $imports;
    }

    /**
     * The names one import clause brings in, keyed by alias. `$alias` is the second argument of
     * `@use`, which Blade applies only to a clause without braces.
     *
     * @return array<string, string>
     */
    private function clauseImports(string $clause, string $alias): array
    {
        $prefix = '';

        if (preg_match(self::GROUP_PATTERN, $clause, $group) === 1) {
            [, $prefix, $clause] = $group;
            $alias = '';
        }

        $imports = [];

        foreach (explode(',', $clause) as $part) {
            if (preg_match(self::IMPORT_NAME_PATTERN, trim($part), $name) !== 1) {
                continue;
            }

            $fqcn = $prefix . $name[1];
            $key = ($name[2] ?? '') !== '' ? $name[2] : ($alias !== '' ? $alias : substr((string) strrchr('\\' . $fqcn, '\\'), 1));
            $imports[$key] = $fqcn;
        }

        return $imports;
    }

    /**
     * The class a name in the view means. A compiled view has no namespace, so a name that is not
     * imported means the class as written.
     *
     * @param  array<string, string>  $imports
     */
    private function resolve(string $name, array $imports): string
    {
        if (str_starts_with($name, '\\')) {
            return substr($name, 1);
        }

        $segments = explode('\\', $name, 2);
        $imported = $imports[$segments[0]] ?? null;

        if ($imported === null) {
            return $name;
        }

        return isset($segments[1]) ? $imported . '\\' . $segments[1] : $imported;
    }

    /**
     * The class with its declared spelling, or null when it is not an app class that loads.
     *
     * @return class-string|null
     */
    private function appClass(string $fqcn): ?string
    {
        if (! AppNamespace::isInApp($fqcn) || ! LoadableClass::exists($fqcn)) {
            return null;
        }

        try {
            return new ReflectionClass($fqcn)->getName();
        } catch (ReflectionException) {
            return null;
        }
    }

    /**
     * @param  class-string  $class
     * @return array{target: string, type: string}
     */
    private function callReference(string $class, string $method): array
    {
        try {
            $reflection = new ReflectionMethod($class, $method);
        } catch (ReflectionException) {
            return ['target' => $class, 'type' => 'references'];
        }

        return ! $reflection->isInternal() && AppNamespace::isInApp($reflection->getDeclaringClass()->getName())
            ? ['target' => "{$class}::{$method}", 'type' => 'static-call']
            : ['target' => $class, 'type' => 'references'];
    }

    /**
     * The constant on the class that declares it, as {@see ConstantReferenceTracer} links it. A
     * constant that a vendor class declares has no node, so it links nothing.
     *
     * @param  class-string  $class
     * @return array{target: string, type: string}|null
     */
    private function constantReference(string $class, string $constant): ?array
    {
        try {
            $declaring = new ReflectionClassConstant($class, $constant)->getDeclaringClass()->getName();
        } catch (ReflectionException) {
            return null;
        }

        return AppNamespace::isInApp($declaring) ? ['target' => "{$declaring}::{$constant}", 'type' => 'references-constant'] : null;
    }
}
