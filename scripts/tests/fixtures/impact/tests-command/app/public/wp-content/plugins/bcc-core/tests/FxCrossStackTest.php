<?php
// Fixture control: names a frontend module as text; a PHP test is not
// searched for frontend names.

namespace Fx\Core\Tests;

use PHPUnit\Framework\TestCase;

final class FxCrossStackTest extends TestCase
{
    public function testName(): void
    {
        self::assertSame('TopList', 'TopList');
    }
}
