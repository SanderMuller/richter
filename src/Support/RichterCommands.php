<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

/**
 * The names of the commands richter registers. Analysis reads them without depending on the
 * service provider.
 *
 * @internal
 */
final class RichterCommands
{
    public const array NAMES = [
        'richter:locate',
        'richter:impact',
        'richter:trace',
        'richter:detect-changes',
        'richter:affected-tests',
        'richter:task-slice',
        'richter:benchmark',
        'richter:benchmark:add',
        'richter:warm',
        'richter:internal-tracer-branch',
    ];
}
