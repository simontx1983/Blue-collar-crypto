<?php
// Fixture: an anonymous class inside a method; the methods after it stay methods.

namespace Fx\Core;

final class FxAnon
{
    public static function first(): object
    {
        return new class {
            public function inner(): int
            {
                return 1;
            }
        };
    }

    public static function second(): int
    {
        return 2;
    }
}
