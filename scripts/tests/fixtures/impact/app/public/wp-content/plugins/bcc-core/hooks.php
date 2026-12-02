<?php
// Fixture for scripts/tests/impact-map.test.sh (bcc-core). Not real code.

namespace Fx\Core;

final class FxHooks
{
    public const CHANGED = 'fx_const_changed';

    public static function emit(int $id): void
    {
        do_action(self::CHANGED, $id); // named by a same-file class constant
    }
}
