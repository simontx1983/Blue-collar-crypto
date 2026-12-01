<?php
// Fixture: calls only a method the change deletes; it is certain to fail.

namespace Fx\Core\Tests;

use Fx\Core\FxSorter;
use PHPUnit\Framework\TestCase;

final class FxLegacyTest extends TestCase
{
    public function testLegacy(): void
    {
        self::assertSame(3, FxSorter::legacy());
    }
}
