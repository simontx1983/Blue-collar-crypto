<?php
// Fixture: a route handler in bcc-trust that calls bcc-core statically and
// through an instance.

namespace Fx\Trust;

use Fx\Core\FxRepo;

final class FxTopEndpoint
{
    public function register(): void
    {
        register_rest_route('bcc/v1', '/fx-top', ['methods' => 'GET', 'callback' => [$this, 'top'], 'permission_callback' => '__return_true']);
    }

    public function top(): array
    {
        $repo = new FxRepo();
        $repo->count();
        return FxRepo::topThings(5);
    }
}
