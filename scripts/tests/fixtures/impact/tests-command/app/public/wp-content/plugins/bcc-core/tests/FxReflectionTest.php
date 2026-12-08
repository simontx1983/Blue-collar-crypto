<?php
// Fixture: reaches a private helper by reflection, by name.

namespace Fx\Core\Tests;

use PHPUnit\Framework\TestCase;

final class FxReflectionTest extends TestCase
{
    public function testClamp(): void
    {
        $m = new \ReflectionMethod(\Fx\Core\FxRepo::class, 'clampLimit');
        self::assertSame(1, $m->invoke(null, 0));
    }
}
