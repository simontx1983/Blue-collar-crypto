<?php
// Fixture for scripts/tests/impact-map.test.sh (bcc-core). Not real code.
// The only hook call in this file is the _ref_array form.

function fx_emit_ref(int $id): void
{
    do_action_ref_array('fx_ref_event', [$id]);
}
