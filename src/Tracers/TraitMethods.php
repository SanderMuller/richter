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
    /** @var array<string, array{fqcn: string, usage: TraitUsage, methods: array<string, bool>}> each trait, keyed by its lower-cased FQCN; a method maps to whether it is dispatched */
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

        foreach ($trait->getMethods() as $method) {
            if (! $method->isAbstract() && ! $method->isStatic() && $method->name->toLowerString() !== '__construct') {
                $methods[$method->name->toString()] = ! $method->isPrivate();
            }
        }

        $this->traits[strtolower($fqcn)] = ['fqcn' => $fqcn, 'usage' => self::usageOf($trait), 'methods' => $methods];
    }

    /**
     * The dispatched methods a trait use gives, each with the member node whose body runs.
     *
     * @param  TraitUsage  $usage
     * @return array<string, string>
     */
    public function givenBy(array $usage): array
    {
        $given = [];

        foreach ($this->usedMethods($usage, []) as $method => $entry) {
            if ($entry['visible']) {
                $given[$method] = $entry['body'];
            }
        }

        return $given;
    }

    /**
     * The methods a trait use gives, after its `insteadof` exclusions and with its `as` aliases.
     *
     * @param  TraitUsage  $usage
     * @param  array<string, true>  $seen  traits on the way, so a cycle ends
     * @return array<string, array{body: string, visible: bool}>
     */
    private function usedMethods(array $usage, array $seen): array
    {
        $methods = [];
        $given = [];

        foreach ($usage['uses'] as $trait) {
            $given[$trait] = $this->methodsOf(strtolower($trait), $seen);

            foreach ($given[$trait] as $method => $entry) {
                if (! isset($usage['excluded'][strtolower($trait)][strtolower($method)])) {
                    $methods += [$method => $entry];
                }
            }
        }

        foreach ($usage['aliases'] as $alias) {
            foreach ($given as $trait => $traitMethods) {
                if ($alias['trait'] !== null && strcasecmp($alias['trait'], $trait) !== 0) {
                    continue;
                }

                foreach ($traitMethods as $method => $entry) {
                    if (strcasecmp($method, $alias['method']) === 0) {
                        // An alias that only changes the visibility replaces the entry it names.
                        $methods[$alias['alias']] = ['body' => $entry['body'], 'visible' => $alias['visible'] ?? $entry['visible']];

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
     * @return array<string, array{body: string, visible: bool}>
     */
    private function methodsOf(string $key, array $seen): array
    {
        $trait = $this->traits[$key] ?? null;

        if ($trait === null || isset($seen[$key])) {
            return [];
        }

        $own = [];

        foreach ($trait['methods'] as $method => $visible) {
            $own[$method] = ['body' => "{$trait['fqcn']}::{$method}", 'visible' => $visible];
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
