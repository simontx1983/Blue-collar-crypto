<?php
// Fixture: loads this repo's copy of the shared contract fixture.

namespace Fx\Trust\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class FxPanelContractTest extends TestCase
{
    public function testMatchesTheFixture(): void
    {
        $fixture = json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/fx-panel.contract.json'), true);
        self::assertSame('GET /bcc/v1/fx-panel', $fixture['contract']);
    }
}
