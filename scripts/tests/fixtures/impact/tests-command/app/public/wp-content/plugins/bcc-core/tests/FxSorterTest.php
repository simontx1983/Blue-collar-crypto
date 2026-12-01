<?php
// Fixture: tests the public entry point only.

namespace Fx\Core\Tests;

use Fx\Core\FxSorter;
use PHPUnit\Framework\TestCase;

final class FxSorterTest extends TestCase
{
    public function testSorted(): void
    {
        self::assertSame([1, 2], FxSorter::sorted([2, 1]));
    }
}
