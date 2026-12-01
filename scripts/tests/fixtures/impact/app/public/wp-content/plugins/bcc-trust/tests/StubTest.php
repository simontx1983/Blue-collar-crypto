<?php
// Fixture: test code is never scanned. If it were, this route and hook
// would show up in the impact map tests.

register_rest_route('bcc/v1', '/from-tests', ['methods' => 'GET', 'callback' => 'nope']);
do_action('fx_from_tests');
add_action('fx_core_event', 'fx_from_tests_listener');
