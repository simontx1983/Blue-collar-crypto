<?php
// Fixture control: loads fx-double-b, not fx-double-a, though both declare FxDouble.

namespace Fx\Core\Tests;

use Fx\Core\Tests\Support\FxDouble;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/fx-double-b.php';

final class FxDoubleTest extends TestCase
{
    public function testDouble(): void
    {
        self::assertSame(0, FxDouble::v());
    }
}
