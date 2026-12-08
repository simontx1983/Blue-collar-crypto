<?php
// Fixture: functions and top-level code that call the change.

namespace Fx\Core;

function fx_top_count(): int
{
    return FxAnon::second();
}

function fx_report(): string
{
    return (string) fx_top_count();
}

$fxBootCount = FxAnon::second();
