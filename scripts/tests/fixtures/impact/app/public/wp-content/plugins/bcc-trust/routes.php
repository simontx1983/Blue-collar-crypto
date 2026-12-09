<?php
// Fixture for scripts/tests/impact-map.test.sh (bcc-trust). Not real code.
// One registration per line: the tests edit single lines to simulate drift.

final class FxEndpoint
{
    private const NS = 'bcc/v1';

    public function register(): void
    {
        // Namespace and slug pattern from class constants (same file, cross-file).
        register_rest_route(self::NS, '/fx/(?P<slug>' . FxSlugs::SLUG_PATTERN . ')', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [$this, 'show'],
            'permission_callback' => [self::class, 'canRead'],
            'args'                => ['slug' => ['sanitize_callback' => 'sanitize_key']],
        ]);
    }
}

final class FxThings
{
    public function register(): void
    {
        register_rest_route('bcc/v1', '/things/search', ['methods' => 'GET', 'callback' => [$this, 'search'], 'permission_callback' => '__return_true']);
        register_rest_route('bcc/v1', '/things/(?P<id>[a-z0-9-]+)', ['methods' => 'GET', 'callback' => [$this, 'thing'], 'permission_callback' => '__return_true']);
        register_rest_route('bcc/v1', '/widgets/popular', ['methods' => 'GET', 'callback' => [$this, 'popular'], 'permission_callback' => '__return_true']);
        register_rest_route('bcc/v1', '/widgets/(?P<id>\d+)', ['methods' => 'GET', 'callback' => [$this, 'widget'], 'permission_callback' => '__return_true']);
        register_rest_route('bcc/v1', '/gadgets/items', ['methods' => 'GET', 'callback' => [$this, 'items'], 'permission_callback' => '__return_true']);
        register_rest_route('bcc-trust/v1', '/endorse', ['methods' => 'POST', 'callback' => [$this, 'endorse'], 'permission_callback' => 'is_user_logged_in']);
    }
}

add_action('rest_api_init', [new FxThings(), 'register']); // external: WordPress fires it
