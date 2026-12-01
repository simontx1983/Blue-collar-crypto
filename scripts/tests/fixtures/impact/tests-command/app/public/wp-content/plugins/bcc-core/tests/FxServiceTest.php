<?php
// Fixture: tests the caller one class away.

namespace Fx\Core\Tests;

use Fx\Core\FxService;
use PHPUnit\Framework\TestCase;

final class FxServiceTest extends TestCase
{
    public function testBuild(): void
    {
        self::assertSame([], FxService::build());
    }
}
