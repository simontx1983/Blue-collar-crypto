<?php
// Fixture for scripts/tests/impact-map.test.sh (bcc-trust). Not real code.

use Fx\Core\FxHooks;

final class FxMore
{
    public function register(): void
    {
        // One EDITABLE config: POST, PUT and PATCH share a handler.
        register_rest_route('bcc/v1', '/prefs', ['methods' => WP_REST_Server::EDITABLE, 'callback' => [$this, 'prefs'], 'permission_callback' => 'is_user_logged_in']);
        register_rest_route('bcc/v1', '/ping-raw', ['methods' => 'POST', 'callback' => [$this, 'ping'], 'permission_callback' => '__return_true']);
        // The spanning route registers first, so WordPress serves /files/a/b with it.
        register_rest_route('bcc/v1', '/files/(?P<path>.+)', ['methods' => 'GET', 'callback' => [$this, 'file'], 'permission_callback' => '__return_true']);
        register_rest_route('bcc/v1', '/files/a/b', ['methods' => 'GET', 'callback' => [$this, 'fileAb'], 'permission_callback' => '__return_true']);
        register_rest_route('bcc/v1', '/many/(?P<a>\w+)/(?P<b>\w+)/(?P<c>\w+)/(?P<d>\w+)/(?P<e>\w+)/(?P<f>\w+)', ['methods' => 'GET', 'callback' => [$this, 'many'], 'permission_callback' => '__return_true']);
    }
}

// Listens to a hook named by an imported class constant.
add_filter(FxHooks::CHANGED, 'fx_trust_on_const');
