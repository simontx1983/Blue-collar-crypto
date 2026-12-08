<?php
// Fixture: an in-class call through a callable.

namespace Fx\Core;

final class FxSorter
{
    public static function sorted(array $rows): array
    {
        usort($rows, [self::class, 'compareRows']);
        return $rows;
    }

    private static function compareRows(int $a, int $b): int
    {
        return $a <=> $b;
    }
}
