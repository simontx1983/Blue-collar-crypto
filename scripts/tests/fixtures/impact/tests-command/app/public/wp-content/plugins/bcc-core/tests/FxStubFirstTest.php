<?php
// Fixture: a stub class first, then the test class: the filter names the test.

namespace Fx\Core\Tests;

use Fx\Core\FxSorter;
use PHPUnit\Framework\TestCase;

final class Permissions
{
}

final class FxStubFirstTest extends TestCase
{
    public function testSorted(): void
    {
        self::assertSame([1], FxSorter::sorted([1]));
    }
}
