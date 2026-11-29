<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Support;

use Laravel\Mcp\Server;

/** An app's own base server, so a server extending it names no `laravel/mcp` class itself. */
abstract class AppBaseServer extends Server {}
