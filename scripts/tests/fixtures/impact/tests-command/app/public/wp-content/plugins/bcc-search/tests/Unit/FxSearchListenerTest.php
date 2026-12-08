<?php
// Fixture: tests the cross-plugin listener.

namespace Fx\Search\Tests;

use Fx\Search\FxSearchListener;
use PHPUnit\Framework\TestCase;

final class FxSearchListenerTest extends TestCase
{
    public function testOnTop(): void
    {
        FxSearchListener::onTop(1);
        self::assertTrue(true);
    }
}
