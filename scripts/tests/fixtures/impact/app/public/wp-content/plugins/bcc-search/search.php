<?php
// Fixture for scripts/tests/impact-map.test.sh (bcc-search). Not real code.

add_action('fx_core_event', static function (int $id): void {
    // reacts to bcc-core
});

// Listened, never fired literally: only bcc-core's dynamic site may fire it.
add_filter('fx_item_changed', 'fx_search_bump');

// A route no frontend function calls, and no contract entry documents.
register_rest_route('bcc/v1', '/fx-search', ['methods' => 'GET', 'callback' => 'fx_search', 'permission_callback' => '__return_true']);
