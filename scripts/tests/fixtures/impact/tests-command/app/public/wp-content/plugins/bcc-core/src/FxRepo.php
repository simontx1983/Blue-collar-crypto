<?php
// Fixture for the impact map `tests` command. Not real code.

namespace Fx\Core;

final class FxRepo
{
    public static function topThings(int $n): array
    {
        do_action('fx_top_changed', $n);
        do_action('fx_' . $n . '_dynamic');
        return [];
    }

    public function count(): int
    {
        return 0;
    }
}
