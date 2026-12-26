<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;
use Illuminate\View\Component;
use ReflectionClass;
use SanderMuller\Richter\Graph\BladeViews;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\LoadableClass;
use SanderMuller\Richter\Support\RunningApplication;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * The class components a Blade view renders. `<x-shelves.label>` builds `View\Components\Shelves\Label`
 * and runs its `shouldRender()`, `data()` and `render()`, but no PHP code names the class, so a change
 * to it reached none of the tests that render the view. {@see BladeViewTracer} links the components that
 * are only a view.
 *
 * The view gets the edges of {@see ViewClassUse}. A tag resolves as in Laravel: a registered alias, a registered
 * prefix (`<x-shelves::label>`), then the class name that the tag gives. Aliases and prefixes come from
 * the Blade compiler when the analysed project is the running app.
 *
 * `<x-dynamic-component :component="$name">` can render each component, so its view links all of them.
 *
 * @internal
 */
final class BladeComponentTracer
{
    private const string VIEWS_DIR = '/resources/views';

    private const string COMMENT_PATTERN = '/\{\{--.*?--\}\}/s';

    private const string TAG_PATTERN = '/<\s*x[-:]([\w\-:.]+)/';

    /** The name of a runtime component when the view states it: `<x-dynamic-component component="alert">`. */
    private const string NAMED_PATTERN = '/<\s*x[-:]dynamic-component\b[^>]*?\scomponent\s*=\s*"([\w\-:.]+)"/';

    private const string RUNTIME_PATTERN = '/<\s*x[-:]dynamic-component\b(?![^>]*?\scomponent\s*=\s*"[\w\-:.]+")/';

    /** @var array<string, string> alias => class */
    private array $aliases = [];

    /** @var array<string, string> prefix => namespace */
    private array $namespaces = [];

    /** @return list<array{source: string, target: string, type: string}> */
    public function trace(string $projectRoot): array
    {
        $viewsRoot = $projectRoot . self::VIEWS_DIR;

        if (! is_dir($viewsRoot)) {
            return [];
        }

        ['aliases' => $this->aliases, 'namespaces' => $this->namespaces] = self::registrations($projectRoot);
        $edges = [];
        $every = null;

        foreach (Finder::create()->files()->in($viewsRoot)->name('*.blade.php') as $file) {
            $view = BladeViews::viewNameFromPath(substr($file->getPathname(), strlen($projectRoot) + 1));

            if ($view === null) {
                continue;
            }

            $content = (string) preg_replace(self::COMMENT_PATTERN, '', (string) file_get_contents($file->getPathname()));
            $components = $this->componentsIn($content);

            if (preg_match(self::RUNTIME_PATTERN, $content) === 1) {
                $components = [...$components, ...$every ??= $this->everyComponent($projectRoot)];
            }

            foreach (array_unique($components) as $component) {
                foreach (ViewClassUse::references($component) as $reference) {
                    $edges[] = ['source' => BladeViews::nodeId($view), ...$reference];
                }
            }
        }

        return AppFiles::dedupeEdges($edges, byType: true);
    }

    /**
     * The aliases and the prefixes of app components that the running app registered. A provider of a
     * package can register them too, so the graph cache keys on them.
     *
     * @return array{aliases: array<string, string>, namespaces: array<string, string>}
     */
    public static function registrations(string $projectRoot): array
    {
        if (! RunningApplication::isProject($projectRoot)) {
            return ['aliases' => [], 'namespaces' => []];
        }

        try {
            return ['aliases' => self::inApp(Blade::getClassComponentAliases()), 'namespaces' => self::inApp(Blade::getClassComponentNamespaces())];
        } catch (Throwable) {
            // Without a Blade compiler only the names in the tags are left.
            return ['aliases' => [], 'namespaces' => []];
        }
    }

    /**
     * @param  array<mixed>  $registered
     * @return array<string, string>
     */
    private static function inApp(array $registered): array
    {
        $inApp = array_filter($registered, static fn (mixed $class, int|string $name): bool => is_string($class) && is_string($name) && AppNamespace::isInApp(trim($class, '\\') . '\\'), ARRAY_FILTER_USE_BOTH);
        ksort($inApp);

        return $inApp;
    }

    /** @return list<class-string> */
    private function componentsIn(string $content): array
    {
        preg_match_all(self::TAG_PATTERN, $content, $tags);
        preg_match_all(self::NAMED_PATTERN, $content, $named);

        $classes = array_map($this->classFor(...), array_unique([...$tags[1], ...$named[1]]));

        return array_values(array_filter($classes, static fn (?string $class): bool => $class !== null));
    }

    /** @return class-string|null the app class behind a tag, or null when there is none, as for a component that is only a view */
    private function classFor(string $tag): ?string
    {
        if (isset($this->aliases[$tag])) {
            return $this->componentClass($this->aliases[$tag]);
        }

        $name = Str::after($tag, '::');
        $namespace = $name === $tag ? AppNamespace::qualify('View\\Components') : $this->namespaces[Str::before($tag, '::')] ?? null;

        if ($namespace === null) {
            return null;
        }

        $class = trim($namespace, '\\') . '\\' . implode('\\', array_map(static fn (string $part): string => ucfirst(Str::camel($part)), explode('.', $name)));

        // `<x-card>` can mean `Card\Card`.
        return $this->componentClass($class) ?? $this->componentClass($class . '\\' . Str::afterLast($class, '\\'));
    }

    /** @return class-string|null */
    private function componentClass(string $class): ?string
    {
        return AppNamespace::isInApp($class) && LoadableClass::exists($class) ? new ReflectionClass($class)->getName() : null;
    }

    /** @return list<class-string> */
    private function everyComponent(string $projectRoot): array
    {
        $classes = [...array_values($this->aliases), ...array_column(AppFiles::phpClasses("{$projectRoot}/app/View/Components", $projectRoot), 'fqcn')];

        return array_values(array_filter(array_map($this->componentClass(...), $classes), static fn (?string $class): bool => $class !== null && is_subclass_of($class, Component::class)));
    }
}
