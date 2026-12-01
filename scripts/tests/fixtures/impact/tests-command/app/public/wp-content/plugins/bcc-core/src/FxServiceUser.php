<?php
// Fixture: a caller two classes away: not followed, listed as unresolved.

namespace Fx\Core;

final class FxServiceUser
{
    public static function run(): array
    {
        return FxService::build();
    }
}
