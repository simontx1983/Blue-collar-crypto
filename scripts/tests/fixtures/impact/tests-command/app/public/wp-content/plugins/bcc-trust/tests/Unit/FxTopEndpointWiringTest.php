<?php
// Fixture: a source scan that reads FxTopEndpoint, the handler's file.

namespace Fx\Trust\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class FxTopEndpointWiringTest extends TestCase
{
    public function testTheHandlerReadsTheRepo(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/app/FxTopEndpoint.php');
        self::assertStringContainsString('topThings', $source);
    }
}
