<?php
// Fixture control: unrelated, must never be suggested.

namespace Fx\Core\Tests;

use PHPUnit\Framework\TestCase;

final class FxNoiseTest extends TestCase
{
    public function testNothing(): void
    {
        self::assertTrue(true);
    }
}
