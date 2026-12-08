<?php
// Fixture: loads a support file whose two matches have different tiers.

namespace Fx\Trust\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Stubs/fx-mixed-stubs.php';

final class FxMixedStubTest extends TestCase
{
    public function testMixed(): void
    {
        self::assertTrue(function_exists('fx_mixed'));
    }
}
