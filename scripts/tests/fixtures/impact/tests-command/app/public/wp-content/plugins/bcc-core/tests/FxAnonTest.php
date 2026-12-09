<?php
// Fixture: tests the method after the anonymous class.

namespace Fx\Core\Tests;

use Fx\Core\FxAnon;
use PHPUnit\Framework\TestCase;

final class FxAnonTest extends TestCase
{
    public function testSecond(): void
    {
        self::assertSame(2, FxAnon::second());
    }
}
