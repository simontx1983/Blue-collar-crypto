<?php
// Reaches fx_synced firmly (read later): the hook is then not approximate.
namespace Fx\Trust;

use Fx\Core\FxRepo;

final class FxSyncLater
{
    public static function later(): void
    {
        FxRepo::topThings(1);
        do_action('fx_synced');
    }
}
