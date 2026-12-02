<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use PhpParser\Modifiers;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUseAdaptation\Alias;
use PhpParser\Node\Stmt\TraitUseAdaptation\Precedence;
use SanderMuller\Richter\Support\AppFiles;

/**
 * The methods a trait use gives a class-like, for {@see ClassHierarchyTracer}: each name with the
 * member node whose body runs. A trait's own method wins over the traits it uses, an `insteadof`
 * drops the method from the traits it lists, and an `as` alias gives a method under a second name or
 * another visibility. A private method is dispatched only once an alias makes it public or protected.
 *
 * @phpstan-type TraitUsage array{uses: list<string>, excluded: array<string, array<string, true>>, aliases: list<array{trait: string|null, method: string, alias: string, visible: bool|null}>}
 *
 * @internal
 */
final class TraitMethods
{
    /** @var array<string, array{fqcn: string, usage: TraitUsage, methods: array<string, bool>, abstract: list<string>}> each trait, keyed by its lower-cased FQCN; a method maps to whether it is dispatched */
    private array $traits = [];

    /**
     * Records the trait's instance methods with a body, except the constructor, each with whether it
     * is dispatched (not private). An abstract method gives no body, so the method that runs is still
     * the inherited one; a static one is hidden, not overridden.
     */
    public function collect(Trait_ $trait): void
    {
        $fqcn = $trait->namespacedName?->toString();

        if ($fqcn === null) {
            return;
        }

        $methods = [];
        $abstract = [];

        foreach ($trait->getMethods() as $method) {
            if ($method->isStatic() || $method->name->toLowerString() === '__construct') {
                continue;
            }

            if ($method->isAbstract()) {
                $abstract[] = $method->name->toString();
            } else {
                $methods[$method->name->toString()] = ! $method->isPrivate();
            }
        }

        $this->traits[strtolower($fqcn)] = ['fqcn' => $fqcn, 'usage' => self::usageOf($trait), 'methods' => $methods, 'abstract' => $abstract];
    }

    /**
     * Every method a trait use gives, private ones too, keyed by lower-cased name: the body that runs
     * when the using class calls it on itself.
     *
     * @param  TraitUsage  $usage
     * @return array<string, string>
     */
    public function bodiesGivenBy(array $usage): array
    {
        return array_map(static fn (array $entry): string => $entry['body'], $this->usedMethods($usage, []));
    }

    /**
     * Whether richter scanned every trait the use pulls in, directly or through another trait, so
     * {@see bodiesGivenBy()} gives the whole answer.
     *
     * @param  TraitUsage  $usage
     * @param  array<string, true>  $seen
     */
    public function knowsAll(array $usage, array $seen = []): bool
    {
        foreach ($usage['uses'] as $name) {
            $key = strtolower($name);
            $trait = $this->traits[$key] ?? null;

            if ($trait === null) {
                return false;
            }

            if (! isset($seen[$key]) && ! $this->knowsAll($trait['usage'], [...$seen, $key => true])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The abstract declarations in the traits a trait use pulls in, keyed by lower-cased name. A call a
     * trait makes to its own abstract method lands on that declaration, and the class that uses the
     * trait gives the body.
     *
     * @param  TraitUsage  $usage
     * @param  array<string, true>  $seen
     * @return array<string, list<string>>
     */
    public function abstractsBy(array $usage, array $seen = []): array
    {
        $abstracts = [];

        foreach ($usage['uses'] as $name) {
            $key = strtolower($name);
            $trait = $this->traits[$key] ?? null;

            if ($trait === null || isset($seen[$key])) {
                continue;
            }

            foreach ($trait['abstract'] as $method) {
                $abstracts[strtolower($method)][] = "{$trait['fqcn']}::{$method}";
            }

            foreach ($this->abstractsBy($trait['usage'], [...$seen, $key => true]) as $method => $nodes) {
                $abstracts[$method] = [...$abstracts[$method] ?? [], ...$nodes];
            }
        }

        return $abstracts;
    }

    /**
     * The dispatched methods a trait use gives, keyed by lower-cased name, each with the name the
     * using class has it under and the member node whose body runs.
     *
     * @param  TraitUsage  $usage
     * @return array<string, array{name: string, body: string}>
     */
    public function givenBy(array $usage): array
    {
        $given = [];

        foreach ($this->usedMethods($usage, []) as $key => $entry) {
            if ($entry['visible']) {
                $given[$key] = ['name' => $entry['name'], 'body' => $entry['body']];
            }
        }

        return $given;
    }

    /**
     * The methods a trait use gives, after its `insteadof` exclusions and with its `as` aliases.
     *
     * @param  TraitUsage  $usage
     * @param  array<string, true>  $seen  traits on the way, so a cycle ends
     * @return array<string, array{name: string, body: string, visible: bool}>
     */
    private function usedMethods(array $usage, array $seen): array
    {
        $methods = [];
        $given = [];

        foreach ($usage['uses'] as $trait) {
            $given[$trait] = $this->methodsOf(strtolower($trait), $seen);

            foreach ($given[$trait] as $key => $entry) {
                if (! isset($usage['excluded'][strtolower($trait)][$key])) {
                    $methods += [$key => $entry];
                }
            }
        }

        foreach ($usage['aliases'] as $alias) {
            foreach ($given as $trait => $traitMethods) {
                if ($alias['trait'] !== null && strcasecmp($alias['trait'], $trait) !== 0) {
                    continue;
                }

                $entry = $traitMethods[strtolower($alias['method'])] ?? null;

                if ($entry !== null) {
                    // An alias that only changes the visibility replaces the entry it names.
                    $methods[strtolower($alias['alias'])] = ['name' => $alias['alias'], 'body' => $entry['body'], 'visible' => $alias['visible'] ?? $entry['visible']];

                    continue 2;
                }
            }
        }

        return $methods;
    }

    /**
     * The methods a trait gives: its own, then those of the traits it uses. A trait richter did not
     * scan gives none.
     *
     * @param  array<string, true>  $seen
     * @return array<string, array{name: string, body: string, visible: bool}>
     */
    private function methodsOf(string $key, array $seen): array
    {
        $trait = $this->traits[$key] ?? null;

        if ($trait === null || isset($seen[$key])) {
            return [];
        }

        $own = [];

        foreach ($trait['methods'] as $method => $visible) {
            $own[strtolower($method)] = ['name' => $method, 'body' => "{$trait['fqcn']}::{$method}", 'visible' => $visible];
        }

        return $own + $this->usedMethods($trait['usage'], [...$seen, $key => true]);
    }

    /**
     * The traits each class-like uses and the methods each class-like declares, read from the
     * `uses-trait` and `declares` edges: the inheritance map carries classes only, so the traits come
     * from the edge set.
     *
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @return array{uses: array<string, list<string>>, declared: array<string, array<string, true>>}
     */
    public static function declarationsIn(array $edges): array
    {
        $uses = [];
        $declared = [];

        foreach ($edges as $edge) {
            if ($edge['type'] === 'uses-trait') {
                $uses[$edge['source']][] = $edge['target'];
            } elseif ($edge['type'] === 'declares' && str_starts_with($edge['target'], $edge['source'] . '::')) {
                $declared[$edge['source']][substr($edge['target'], strlen($edge['source']) + 2)] = true;
            }
        }

        return ['uses' => $uses, 'declared' => $declared];
    }

    /**
     * The trait member node whose body runs when the class calls the method: from the map's `given`
     * when the tracer branch recorded it, else from the trait declarations in the edge set.
     *
     * @param  array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>}>  $inheritance
     * @param  array{uses: array<string, list<string>>, declared: array<string, array<string, true>>}  $traits
     */
    public static function bodyFor(array $inheritance, array $traits, string $fqcn, string $method): ?string
    {
        $given = $inheritance[$fqcn]['given'] ?? null;

        if ($given !== null) {
            return $given[strtolower($method)] ?? null;
        }

        $trait = self::declaring($traits, $fqcn, $method);

        return $trait === null ? null : "{$trait}::{$method}";
    }

    /**
     * The trait, among those the class uses directly or through another trait, that declares the
     * method. Breadth first, so a trait the class names wins over one a trait pulls in.
     *
     * @param  array{uses: array<string, list<string>>, declared: array<string, array<string, true>>}  $traits
     */
    private static function declaring(array $traits, string $fqcn, string $method): ?string
    {
        $pending = $traits['uses'][$fqcn] ?? [];
        $seen = [];

        while ($pending !== []) {
            $trait = array_shift($pending);

            if (isset($seen[$trait])) {
                continue;
            }

            $seen[$trait] = true;

            if (isset($traits['declared'][$trait][$method])) {
                return $trait;
            }

            array_push($pending, ...$traits['uses'][$trait] ?? []);
        }

        return null;
    }

    /**
     * The traits a class-like uses, the methods an `insteadof` takes from each, and its aliases.
     *
     * @return TraitUsage
     */
    public static function usageOf(ClassLike $node): array
    {
        $usage = ['uses' => [], 'excluded' => [], 'aliases' => []];

        foreach ($node->getTraitUses() as $use) {
            foreach ($use->traits as $name) {
                $usage['uses'][] = AppFiles::resolveName($name);
            }

            foreach ($use->adaptations as $adaptation) {
                if ($adaptation instanceof Precedence) {
                    foreach ($adaptation->insteadof as $loser) {
                        $usage['excluded'][strtolower(AppFiles::resolveName($loser))][$adaptation->method->toLowerString()] = true;
                    }
                } elseif ($adaptation instanceof Alias) {
                    $usage['aliases'][] = [
                        'trait' => $adaptation->trait instanceof Name ? AppFiles::resolveName($adaptation->trait) : null,
                        'method' => $adaptation->method->toString(),
                        'alias' => ($adaptation->newName instanceof Identifier ? $adaptation->newName : $adaptation->method)->toString(),
                        'visible' => $adaptation->newModifier === null ? null : ($adaptation->newModifier & Modifiers::PRIVATE) === 0,
                    ];
                }
            }
        }

        return $usage;
    }
}
