<?php
// Fixture: a route with a contract fixture copied into two repos.

namespace Fx\Trust;

final class FxPanelEndpoint
{
    public function register(): void
    {
        register_rest_route('bcc/v1', '/fx-panel', ['methods' => 'GET', 'callback' => [$this, 'panel'], 'permission_callback' => '__return_true']);
    }

    public function panel(): array
    {
        return [];
    }

    // Uses the change outside the handler: the route is not reached.
    public function warm(): void
    {
        \Fx\Core\FxRepo::topThings(1);
    }
}
