<?php
// Fixture: one of two stubs that declare the same test double; this one calls the change.

namespace Fx\Core\Tests\Support;

final class FxDouble
{
    public static function v(): int
    {
        return \Fx\Core\FxAnon::second();
    }
}
