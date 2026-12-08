<?php
// Fixture: listens, in another plugin, to a hook bcc-core fires.

namespace Fx\Search;

final class FxSearchListener
{
    public static function boot(): void
    {
        add_action('fx_top_changed', [self::class, 'onTop']);
    }

    public static function onTop(int $n): void
    {
    }
}

add_action('fx_search_ready', [FxSearchListener::class, 'onTop']);
