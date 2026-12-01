<?php
// Fixture: a global stand-in (like a WordPress class); tests using it may get the real one.

class WP_Fx_Request
{
    public static function make(): int
    {
        return \Fx\Core\FxAnon::second();
    }
}
