<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Support;

/** Event names declared on an interface, which a component dispatches by constant. */
interface PanelSignals
{
    public const string CLOSED = 'panel-closed';
}
