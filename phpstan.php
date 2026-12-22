<?php declare(strict_types=1);

use SanderMuller\PhpstanPreset\Preset;

return Preset::package()
    // Verbatim analysis input for Laravel Brain and the tracers — deliberately app-shaped
    // (framework-convention properties, blade files), not held to package strictness.
    ->withExcludePaths([
        'tests/Fixtures',
    ])
    ->build();
