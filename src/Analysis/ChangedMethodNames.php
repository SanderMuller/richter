<?php declare(strict_types=1);

namespace SanderMuller\Richter\Analysis;

use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Support\AppNamespace;
use SanderMuller\Richter\Support\ClassLineage;
use SanderMuller\Richter\Support\LoadableClass;
use SanderMuller\Richter\Tracers\RouteUrlHelpers;
use Throwable;

/**
 * The changed methods that `affected-tests` matches to a test by the name the test calls.
 *
 * A test can hold an instance of a changed class without naming the class. A factory builds a
 * subclass (`SubPost::factory()->create()`), a relation loads the model, a helper returns it. A test
 * that then calls `$post->changedMethod()` runs the change, and it imports nothing the import axis
 * looks for.
 *
 * The match is by name alone, as for a route URL helper ({@see RouteUrlHelpers}), so a name is kept
 * only when it can mean one method:
 *
 * - every class with a member node of that name in the graph is the changed class, or a class that
 *   extends or implements it, that it extends or implements, that uses it as a trait, or that it uses
 *   as a trait;
 * - no class, interface or trait outside the app that those classes build on declares the name. The
 *   method then overrides a framework method, such as `save()` or `toArray()`, which tests call on
 *   every model;
 * - each of those classes loads, because neither question has an answer otherwise.
 *
 * A method the diff added is not matched. A test that exists before the diff cannot call it, and a
 * test the diff changed is selected anyway. A removed method is matched: a test that still calls it
 * breaks.
 *
 * @internal
 */
final class ChangedMethodNames
{
    /**
     * Without the graph no name can be shown to mean one method, so there is none.
     *
     * @param  list<ChangedFileSymbols>  $changed
     * @return array<string, string> method name => the changed member node, sorted by name
     */
    public static function distinct(array $changed, ?CodeGraph $graph): array
    {
        return $graph instanceof CodeGraph ? self::distinctAmong(self::candidates($changed), $graph) : [];
    }

    /**
     * The names of the list that can mean one method.
     *
     * @param  array<string, list<string>>  $candidates  method name => the classes it is meant for
     * @return array<string, string> method name => its member node, sorted by name
     */
    public static function distinctAmong(array $candidates, CodeGraph $graph): array
    {
        if ($candidates === []) {
            return [];
        }

        $declarers = self::declarers(array_keys($candidates), $graph);
        $names = [];

        foreach ($candidates as $name => $classes) {
            $anchor = self::anchor($name, $classes, $declarers[$name] ?? []);

            if ($anchor !== null) {
                $names[$name] = "{$anchor}::{$name}";
            }
        }

        ksort($names);

        return $names;
    }

    /**
     * The runnable test files that call one of the names, each recorded with the method it calls.
     *
     * @param  array<string, string>  $names  {@see distinct()}
     * @return list<string>
     */
    public static function testsCalling(array $names, TestReferenceIndex $tests, SelectionProvenance $provenance): array
    {
        $selected = [];

        foreach ($names as $name => $member) {
            $calling = TestReferenceIndex::runnableOnly($tests->testsCalling($name));
            $provenance->callingMethod($calling, $member);
            $selected = [...$selected, ...$calling];
        }

        return $selected;
    }

    /**
     * The changed and removed methods, by name, with the changed classes that hold them.
     *
     * @param  list<ChangedFileSymbols>  $changed
     * @return array<string, list<string>>
     */
    private static function candidates(array $changed): array
    {
        $candidates = [];

        foreach ($changed as $file) {
            if ($file->fqcn === '' || $file->cosmeticOnly) {
                continue;
            }

            foreach ($file->members as $member) {
                if ($member->kind === MemberChange::KIND_METHOD && ! $member->isAdditive()) {
                    $candidates[$member->name][$file->fqcn] = true;
                }
            }
        }

        return array_map(static function (array $classes): array {
            $classes = array_map(strval(...), array_keys($classes));
            sort($classes);

            return $classes;
        }, $candidates);
    }

    /**
     * Every class with a member node of one of the names. A node of an entry point (`command::sync`)
     * names no class, and a class id always has a namespace, so a member part without a backslash in
     * front of it is skipped.
     *
     * @param  list<string>  $names
     * @return array<string, list<string>>
     */
    private static function declarers(array $names, CodeGraph $graph): array
    {
        $wanted = array_flip($names);
        $declarers = [];

        foreach ($graph->nodes() as $node) {
            $at = strrpos($node, '::');

            if ($at === false) {
                continue;
            }

            $member = substr($node, $at + 2);
            $class = substr($node, 0, $at);

            if (isset($wanted[$member]) && str_contains($class, '\\') && ! str_contains($class, '::')) {
                $declarers[$member][ltrim($class, '\\')] = true;
            }
        }

        return array_map(static fn (array $classes): array => array_map(strval(...), array_keys($classes)), $declarers);
    }

    /**
     * The changed class the name can be read as. Null when an unrelated class or an outside type has
     * the name, or when a class does not load.
     *
     * @param  list<string>  $changedClasses
     * @param  list<string>  $declarers
     */
    private static function anchor(string $name, array $changedClasses, array $declarers): ?string
    {
        $all = array_values(array_unique([...$changedClasses, ...$declarers]));

        try {
            if (! array_all($all, self::loads(...))) {
                return null;
            }

            if (array_any($all, static fn (string $class): bool => self::builtOnOutsideType($class, $name))) {
                return null;
            }

            foreach ($changedClasses as $anchor) {
                if (array_all($all, static fn (string $class): bool => self::related($class, $anchor))) {
                    return $anchor;
                }
            }
        } catch (Throwable) {
            // An autoloader that throws leaves the family unknown, so the name is not used.
        }

        return null;
    }

    /** {@see LoadableClass::exists()}, and a trait too: the changed file can be one. */
    private static function loads(string $class): bool
    {
        return LoadableClass::exists($class) || trait_exists($class);
    }

    /** Whether one class extends the other, implements it, or uses it as a trait, directly or further up. */
    private static function related(string $class, string $anchor): bool
    {
        return $class === $anchor
            || is_a($class, $anchor, allow_string: true)
            || is_a($anchor, $class, allow_string: true)
            || in_array($anchor, ClassLineage::of($class), strict: true)
            || in_array($class, ClassLineage::of($anchor), strict: true);
    }

    /** Whether a parent, an interface or a trait from outside the app declares the name. */
    private static function builtOnOutsideType(string $class, string $name): bool
    {
        return array_any(
            ClassLineage::of($class),
            static fn (string $type): bool => ! AppNamespace::isInApp($type) && method_exists($type, $name),
        );
    }
}
