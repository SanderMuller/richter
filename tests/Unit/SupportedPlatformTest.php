<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Support\SupportedPlatform;
use SanderMuller\Richter\Tests\TestCase;

final class SupportedPlatformTest extends TestCase
{
    #[Test]
    public function windows_withdraws_the_selection(): void
    {
        $reasons = SupportedPlatform::reasons('\\');

        $this->assertCount(1, $reasons);
        $this->assertStringContainsString('richter does not support Windows', $reasons[0]);
    }

    #[Test]
    public function a_forward_slash_platform_adds_no_reason(): void
    {
        $this->assertSame([], SupportedPlatform::reasons('/'));
    }
}
