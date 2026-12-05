<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Support\RichterCommands;
use SanderMuller\Richter\Tests\TestCase;

final class RichterCommandsTest extends TestCase
{
    #[Test]
    public function the_list_names_every_command_richter_registers(): void
    {
        $registered = array_values(array_filter(array_keys(Artisan::all()), static fn (string $name): bool => str_starts_with($name, 'richter:')));

        $this->assertEqualsCanonicalizing(RichterCommands::NAMES, $registered);
    }
}
