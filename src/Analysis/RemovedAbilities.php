<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use Illuminate\Support\Str;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Support\ComposerAutoloadPaths;
use SanderMuller\Richter\Support\ParentClasses;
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
     * A check with the name, `$this->authorize($post)` without one, `policy($post)->view()`, a call in the policy itself,
     * a `can` middleware, and a constant or an enum case that has or holds the name. Wide on purpose: a needless full suite is safer than a missed test.
     */
    private const string CHECK = '/\b(?:can(?:not|any|t)?|authorize\w*|allows|denies|check|any|none|inspect|raw|using)\s*\([^;{}]*?[\'"](?:%1$s)[\'"]|->authorize\w*\(\s*\$[^\'"()]*\)|(?:policy|getPolicyFor)\([\s\S]*?->(?:%1$s)\(|(?:\$this->|\b(?:parent|self|static)::)%2$s\(|\bcan:(?:%1$s)\b|\b(?:case|const)\s[^;=]*+=[^;]*[\'"](?:%1$s)[\'"]|\bcase\s+(?:%1$s)\s*;/i';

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
                    // Laravel runs these for each ability of the policy.
                    $names = in_array($member->name, ['before', '__construct'], strict: true) ? '[\w-]+' : implode('|', array_unique([$member->name, Str::kebab($member->name)]));
                    $removed["{$file->file} ({$member->name})"] = sprintf(self::CHECK, $names, $member->name);
                }
            }
        }

        $mentions = $removed === [] ? [] : SourceMentions::in(base_path(), $removed, ComposerAutoloadPaths::in(base_path()));
        $asked = array_filter($mentions, static fn (array $files): bool => array_any($files, static fn (string $file): bool => ! str_starts_with($file, 'tests/')));

        return $asked === [] ? [] : ['a policy lost an ability that code still asks for, so the tests of that code cannot be found: ' . implode(', ', array_keys($asked))];
    }

    /** Whether the class is a policy, or a parent or a trait of one. */
    private static function isPolicy(string $class, CodeGraph $graph): bool
    {
        $users = [];
        $pending = [$class];

        while ($pending !== []) {
            $users = [...$users, ...$pending];
            $edges = $graph->callerEdgesOf($pending, 1);

            if (array_any($pending, PolicyChecks::isPolicy(...)) || in_array('model-to-policy', array_column($edges, 'via'), strict: true)) {
                return true;
            }

            $traitUsers = array_column(array_filter($edges, static fn (array $edge): bool => $edge['via'] === 'uses-trait'), 'source');
            $pending = array_values(array_diff([...$traitUsers, ...ParentClasses::descendantsOf($pending, $graph->parentClasses())], $users));
        }

        return false;
    }
}
