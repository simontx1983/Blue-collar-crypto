<?php
// Fixture: a test support file, not a test. It calls the changed class.

function fx_fake_top(): array
{
    return \Fx\Core\FxRepo::topThings(2);
}
