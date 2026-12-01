<?php
// Fixture control: loads a support file whose only match is a comment.

namespace Fx\Core\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/fx-comment-stub.php';

final class FxCommentStubTest extends TestCase
{
    public function testNothing(): void
    {
        self::assertTrue(true);
    }
}
