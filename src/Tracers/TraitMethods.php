<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tracers;

use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\TraitUseAdaptation\Alias;
use PhpParser\Node\Stmt\TraitUseAdaptation\Precedence;
use SanderMuller\Richter\Support\AppFiles;

/**
 * The methods a trait use gives a class-like, for {@see ClassHierarchyTracer}: each name with the
 * member node whose body runs. A trait's own method wins over the traits it uses, an `insteadof`
 * takes a method from the traits it names, and an `as` alias gives a method under a second name.
 *
 * @phpstan-type TraitUsage array{uses: list<string>, excluded: array<string, array<string, true>>, aliases: list<array{trait: string|null, method: string, alias: string}>}
 *
 * @internal
 */
final class TraitMethods
{
    /** @var array<string, array{fqcn: string, usage: TraitUsage, methods: list<string>}> each trait, keyed by its lower-cased FQCN */
    private array $traits = [];

    /**
     * @param  TraitUsage  $usage  the trait uses inside the trait
     * @param  list<string>  $methods  the overridable methods with a body that the trait declares
     */
    public function add(string $fqcn, array $usage, array $methods): void
    {
        $this->traits[strtolower($fqcn)] = ['fqcn' => $fqcn, 'usage' => $usage, 'methods' => $methods];
    }

    /**
     * @param  TraitUsage  $usage
     * @return array<string, string>
     */
    public function givenBy(array $usage): array
    {
        return $this->usedMethods($usage, []);
    }

    /**
     * The methods a trait use gives, after its `insteadof` exclusions and with its `as` aliases.
     *
     * @param  TraitUsage  $usage
     * @param  array<string, true>  $seen  traits on the way, so a cycle ends
     * @return array<string, string>
     */
    private function usedMethods(array $usage, array $seen): array
    {
        $methods = [];
        $given = [];

        foreach ($usage['uses'] as $trait) {
            $given[$trait] = $this->methodsOf(strtolower($trait), $seen);

            foreach ($given[$trait] as $method => $body) {
                if (! isset($usage['excluded'][strtolower($trait)][strtolower($method)])) {
                    $methods += [$method => $body];
                }
            }
        }

        foreach ($usage['aliases'] as $alias) {
            foreach ($given as $trait => $traitMethods) {
                if ($alias['trait'] !== null && strcasecmp($alias['trait'], $trait) !== 0) {
                    continue;
                }

                foreach ($traitMethods as $method => $body) {
                    if (strcasecmp($method, $alias['method']) === 0) {
                        $methods += [$alias['alias'] => $body];

                        continue 3;
                    }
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
     * @return array<string, string>
     */
    private function methodsOf(string $key, array $seen): array
    {
        $trait = $this->traits[$key] ?? null;

        if ($trait === null || isset($seen[$key])) {
            return [];
        }

        $own = [];

        foreach ($trait['methods'] as $method) {
            $own[$method] = "{$trait['fqcn']}::{$method}";
        }

        return $own + $this->usedMethods($trait['usage'], [...$seen, $key => true]);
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
                } elseif ($adaptation instanceof Alias && $adaptation->newName instanceof Identifier) {
                    $usage['aliases'][] = [
                        'trait' => $adaptation->trait instanceof Name ? AppFiles::resolveName($adaptation->trait) : null,
                        'method' => $adaptation->method->toString(),
                        'alias' => $adaptation->newName->toString(),
                    ];
                }
            }
        }

        return $usage;
    }
}
