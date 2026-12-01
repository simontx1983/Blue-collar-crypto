<?php
// Fixture: uses a support class by name.

namespace Fx\Core\Tests;

use Fx\Core\Tests\Support\FxFakeClock;
use PHPUnit\Framework\TestCase;

final class FxClockTest extends TestCase
{
    public function testNow(): void
    {
        self::assertSame(2, FxFakeClock::now());
    }
}
