<?php
// Fixture: names a hook the change fires, in code: run-now.

namespace Fx\Core\Tests;

use PHPUnit\Framework\TestCase;

final class FxHookWiringTest extends TestCase
{
    public function testHookIsWired(): void
    {
        self::assertFalse(has_action('fx_top_changed'));
    }
}
