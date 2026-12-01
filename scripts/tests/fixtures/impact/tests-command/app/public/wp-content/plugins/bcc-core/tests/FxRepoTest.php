<?php
// Fixture: references the changed class directly.

namespace Fx\Core\Tests;

use Fx\Core\FxRepo;
use PHPUnit\Framework\TestCase;

final class FxRepoTest extends TestCase
{
    public function testTop(): void
    {
        self::assertSame([], FxRepo::topThings(3));
        self::assertSame(0, (new FxRepo())->count());
        self::assertSame(0, (new FxRepo())->total());
        self::assertSame(1, FxRepo::tally());
    }
}
