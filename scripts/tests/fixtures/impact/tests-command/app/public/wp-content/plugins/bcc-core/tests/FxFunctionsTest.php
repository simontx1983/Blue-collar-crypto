<?php
// Fixture: tests a function that calls the change.

namespace Fx\Core\Tests;

use PHPUnit\Framework\TestCase;
use function Fx\Core\fx_top_count;

final class FxFunctionsTest extends TestCase
{
    public function testCount(): void
    {
        self::assertSame(2, fx_top_count());
    }
}
