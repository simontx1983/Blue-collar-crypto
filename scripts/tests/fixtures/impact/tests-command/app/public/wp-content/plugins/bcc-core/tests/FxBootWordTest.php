<?php
// Fixture control: runs after the bootstrap, like every test; says so only in prose.

namespace Fx\Core\Tests;

use PHPUnit\Framework\TestCase;

final class FxBootWordTest extends TestCase
{
    public function testNothing(): void
    {
        self::assertTrue(true);
    }
}
