<?php declare(strict_types=1);

use SanderMuller\PhpstanPreset\Preset;

return Preset::package()
    // See the file's docblock: Larastan's own bootstrap leaves LARAVEL_VERSION undefined on CI, and
    // its stub-file extension then aborts the run.
    ->withBootstrapFiles(['phpstan-bootstrap.php'])
    // Verbatim analysis input for Laravel Brain and the tracers — deliberately app-shaped
    // (framework-convention properties, blade files), not held to package strictness.
    ->withExcludePaths([
        'tests/Fixtures',
    ])
    ->build();
