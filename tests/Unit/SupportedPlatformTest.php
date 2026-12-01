<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use SanderMuller\Richter\Support\SupportedPlatform;
use SanderMuller\Richter\Tests\TestCase;

final class SupportedPlatformTest extends TestCase
{
    #[Test]
    public function windows_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('richter does not support Windows');

        SupportedPlatform::check('\\');
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function a_forward_slash_platform_is_accepted(): void
    {
        SupportedPlatform::check('/');
    }
}
