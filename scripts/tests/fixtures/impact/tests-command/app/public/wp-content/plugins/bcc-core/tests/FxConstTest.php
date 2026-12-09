<?php
// Fixture: reads a class constant.

namespace Fx\Core\Tests;

use PHPUnit\Framework\TestCase;

final class FxConstTest extends TestCase
{
    public function testMax(): void
    {
        self::assertSame(10, \Fx\Core\FxRepo::TOP_MAX);
    }
}
