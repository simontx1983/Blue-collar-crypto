<?php
// Fixture for the impact map `tests` command. Not real code.

namespace Fx\Core;

final class FxRepo
{
    public static function topThings(int $n): array
    {
        do_action('fx_top_changed', $n);
        do_action('fx_' . $n . '_dynamic');
        return array_fill(0, static::clampLimit($n), []);
    }

    public function count(): int
    {
        return 0;
    }

    private static function clampLimit(int $n): int
    {
        return max(1, min($n, self::TOP_MAX));
    }

    public function summary(): int
    {
        return $this->count();
    }

    public const TOP_MAX = 10;

    public function total(): int
    {
        $n = 0;

        return $n;
    }

    use FxCounting;
}
