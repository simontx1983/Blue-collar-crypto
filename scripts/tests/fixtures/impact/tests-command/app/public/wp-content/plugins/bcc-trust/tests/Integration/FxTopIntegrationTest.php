<?php
// Fixture: an integration test that calls bcc-core.

namespace Fx\Trust\Tests\Integration;

use Fx\Core\FxRepo;
use PHPUnit\Framework\TestCase;

final class FxTopIntegrationTest extends TestCase
{
    public function testTop(): void
    {
        self::assertSame([], FxRepo::topThings(1));
    }
}
