<?php
// Fixture control: uses a global class a stub also declares; does not load the stub.

namespace Fx\Core\Tests;

use PHPUnit\Framework\TestCase;

final class FxRequestTest extends TestCase
{
    public function testRequest(): void
    {
        self::assertTrue(class_exists(\WP_Fx_Request::class));
    }
}
