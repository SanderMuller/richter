<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Support;

/** Event names another class dispatches through these constants. */
final class PanelEvents
{
    public const string SAVED = 'panel-saved';

    public const int RETRIES = 3;
}
