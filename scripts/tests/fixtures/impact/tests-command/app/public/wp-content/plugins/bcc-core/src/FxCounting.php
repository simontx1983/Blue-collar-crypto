<?php
// Fixture: a trait FxRepo uses; its methods are called through the class.

namespace Fx\Core;

trait FxCounting
{
    public static function tally(): int
    {
        return 1;
    }
}
