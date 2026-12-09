<?php
// Fixture: loads a support file whose strongest match comes after a comment.

namespace Fx\Search\Tests;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Stubs/fx-hook-stub.php';

final class FxHookStubTest extends TestCase
{
    public function testStub(): void
    {
        self::assertTrue(function_exists('fx_hook_stub'));
    }
}
