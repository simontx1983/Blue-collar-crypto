<?php
// Fixture: calls a reached caller (worth-running) and names the changed method (run-now).

function fx_mixed(): array
{
    \Fx\Trust\FxTopEndpoint::top();
    return ['topThings'];
}
