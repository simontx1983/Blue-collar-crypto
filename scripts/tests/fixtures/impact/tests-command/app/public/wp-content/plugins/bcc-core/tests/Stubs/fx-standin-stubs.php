<?php
// Fixture: a stand-in for a real plugin class; tests using the real class don't load this.

namespace Fx\Core;

final class FxAnon
{
    public static function second(): int
    {
        return \Fx\Core\FxAnon::second();
    }
}
