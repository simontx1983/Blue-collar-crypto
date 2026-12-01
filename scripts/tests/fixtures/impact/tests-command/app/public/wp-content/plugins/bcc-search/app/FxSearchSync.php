<?php
// Reaches fx_synced through an approximate instance call (read first).
namespace Fx\Search;

use Fx\Core\FxRepo;

final class FxSearchSync
{
    public function sync(FxRepo $repo): void
    {
        $repo->count();
        do_action('fx_synced');
    }
}
