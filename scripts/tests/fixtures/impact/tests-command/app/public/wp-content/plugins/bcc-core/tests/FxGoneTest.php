<?php
// Fixture: uses a class whose file the change deletes (src/FxGone.php is not in the tree).

namespace Fx\Core\Tests;

use Fx\Core\FxGone;
use PHPUnit\Framework\TestCase;

final class FxGoneTest extends TestCase
{
    public function testMake(): void
    {
        self::assertSame(1, FxGone::make());
    }
}
