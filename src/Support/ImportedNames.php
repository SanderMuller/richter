<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\Use_;

/**
 * The classes a file imports with a plain `use`, for a name written in a docblock: name resolution
 * reads only code. A group import (`use App\Models\{Post, Comment}`) is not read.
 *
 * @internal
 */
final class ImportedNames
{
    /**
     * @param  list<Use_>  $uses
     * @return array<string, string> lowercased alias => FQCN
     */
    public static function aliases(array $uses): array
    {
        $aliases = [];

        foreach ($uses as $use) {
            // `use function` and `use const` import no class, so a docblock name they happen to match
            // is not theirs to resolve.
            if ($use->type !== Use_::TYPE_NORMAL) {
                continue;
            }

            foreach ($use->uses as $item) {
                if ($item->type !== Use_::TYPE_UNKNOWN && $item->type !== Use_::TYPE_NORMAL) {
                    continue;
                }

                $alias = $item->alias instanceof Identifier ? $item->alias->toString() : $item->name->getLast();
                $aliases[strtolower($alias)] = $item->name->toString();
            }
        }

        return $aliases;
    }
}
