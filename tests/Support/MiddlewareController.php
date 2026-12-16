<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Support;

use Illuminate\Routing\Controllers\HasMiddleware;

/** A base controller that gives its children the interface Laravel asks for middleware through. */
abstract class MiddlewareController implements HasMiddleware
{
    public static function middleware(): array
    {
        return ['auth'];
    }

    public function restore(): void {}
}
