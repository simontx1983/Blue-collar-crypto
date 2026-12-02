<?php
// Fixture for scripts/tests/impact-map.test.sh (bcc-search). Not real code.

add_action('fx_core_event', static function (int $id): void {
    // reacts to bcc-core
});

// Listened, never fired literally: only bcc-core's dynamic site may fire it.
add_filter('fx_item_changed', 'fx_search_bump');

// A route no frontend function calls, and no contract entry documents.
register_rest_route('bcc/v1', '/fx-search', ['methods' => 'GET', 'callback' => 'fx_search', 'permission_callback' => '__return_true']);

// No third argument: the guard, and so this map, read it as every method.
register_rest_route('bcc/v1', '/wild');

// Listens to a hook bcc-core fires through do_action_ref_array().
add_action('fx_ref_event', 'fx_on_ref');

// Listens to a hook named by a fully qualified class constant.
add_action(\Fx\Core\FxHooks::CHANGED, 'fx_on_const');
