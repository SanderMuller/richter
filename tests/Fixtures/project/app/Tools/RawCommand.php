<?php declare(strict_types=1);

namespace App\Tools;

use Symfony\Component\Console\Command\Command;

/** A console command that extends Symfony's base class directly, outside `Console/Commands`. */
final class RawCommand extends Command {}
