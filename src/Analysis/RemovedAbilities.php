<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Illuminate\Support\Str;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Support\ComposerAutoloadPaths;
use SanderMuller\Richter\Tracers\PolicyChecks;

/**
 * A policy that lost an ability while code still asks for it: such a check can be denied now. The graph
 * shows the code after the change, so the check no longer leads to this policy ({@see PolicyChecks}), and
 * the tests that run it cannot be found.
 *
 * @internal
 */
final class RemovedAbilities
{
    /**
     * A check with the name, `$this->authorize($post)` without one, a `can` middleware, and a constant or an enum
     * case that holds the name. Wide on purpose: a needless full suite is safer than a missed test.
     */
    private const string CHECK = '/\b(?:can(?:not|any|t)?|authorize\w*|allows|denies|check|any|none|inspect|raw|using)\s*\([^;{}]*?[\'"](?:%1$s)[\'"]|->authorize\w*\(\s*\$[^\'"()]*\)|->(?:%1$s)\(|\bcan:(?:%1$s)\b|\b(?:case|const)\s[^;]*=\s*[\'"](?:%1$s)[\'"]/i';

    /**
     * @param  list<ChangedFileSymbols>  $changed
     * @return list<string>
     */
    public static function reasons(array $changed, CodeGraph $graph): array
    {
        $removed = [];

        foreach ($changed as $file) {
            foreach (self::isPolicy($file->fqcn, $graph) ? $file->members : [] as $member) {
                if ($member->kind === MemberChange::KIND_METHOD && $member->change === MemberChange::CHANGE_REMOVED) {
                    $removed["{$file->file} ({$member->name})"] = sprintf(self::CHECK, implode('|', array_unique([preg_quote($member->name, '/'), Str::kebab($member->name)])));
                }
            }
        }

        $mentions = $removed === [] ? [] : SourceMentions::in(base_path(), $removed, ComposerAutoloadPaths::in(base_path()));
        $asked = array_filter($mentions, static fn (array $files): bool => array_any($files, static fn (string $file): bool => ! str_starts_with($file, 'tests/')));

        return $asked === [] ? [] : ['a policy lost an ability that code still asks for, so the tests of that code cannot be found: ' . implode(', ', array_keys($asked))];
    }

    private static function isPolicy(string $class, CodeGraph $graph): bool
    {
        return PolicyChecks::isPolicy($class) || array_any(
            $graph->callerEdgesOf([$class], 1),
            static fn (array $edge): bool => $edge['via'] === 'model-to-policy' || ($edge['via'] === 'uses-trait' && PolicyChecks::isPolicy($edge['source'])),
        );
    }
}
