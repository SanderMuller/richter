<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use Closure;
use SanderMuller\Richter\Support\AppNamespace;

/**
 * Reads an app class's file on the base side or the head side of a diff, once per run, so that
 * {@see PropertyDefaultChange} can evaluate a constant that another class declares.
 *
 * @internal
 */
final class ClassSources
{
    /**
     * @param  Closure(string): ?string  $baseSource  a project file's source on the base side
     * @param  Closure(string): ?string  $headSource  a project file's source on the head side
     * @return Closure(string, bool): ?string  a class's source on the base side (true) or the head side (false)
     */
    public static function reader(Closure $baseSource, Closure $headSource): Closure
    {
        $read = [];

        return static function (string $class, bool $base) use (&$read, $baseSource, $headSource): ?string {
            if (! AppNamespace::isInApp($class)) {
                return null;
            }

            $file = 'app/' . AppNamespace::relativePath($class) . '.php';
            $key = ($base ? 'base:' : 'head:') . $file;

            if (! array_key_exists($key, $read)) {
                $read[$key] = $base ? $baseSource($file) : $headSource($file);
            }

            return $read[$key];
        };
    }
}
