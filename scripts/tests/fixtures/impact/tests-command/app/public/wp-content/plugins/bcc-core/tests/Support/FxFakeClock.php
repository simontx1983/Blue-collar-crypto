<?php
// Fixture: a support class tests use by name, autoloaded, never required.

namespace Fx\Core\Tests\Support;

final class FxFakeClock
{
    public static function now(): int
    {
        return \Fx\Core\FxAnon::second();
    }
}
