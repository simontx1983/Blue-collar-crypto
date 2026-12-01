<?php
// Fixture: reaches the change only through the support file it loads.

namespace Fx\Core\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/fx-stubs.php';

final class FxStubbedTest extends TestCase
{
    public function testFake(): void
    {
        self::assertSame([], fx_fake_top());
    }
}
