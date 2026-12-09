<?php
// Fixture: a caller one class away from FxRepo.

namespace Fx\Core;

final class FxService
{
    public static function build(): array
    {
        return FxRepo::topThings(2);
    }
}
