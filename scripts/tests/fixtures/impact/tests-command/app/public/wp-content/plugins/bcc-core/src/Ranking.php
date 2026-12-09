<?php
// Fixture: a class whose name is an ordinary word, too plain to search as text.

namespace Fx\Core;

final class Ranking
{
    public static function score(): int
    {
        return 1;
    }
}
