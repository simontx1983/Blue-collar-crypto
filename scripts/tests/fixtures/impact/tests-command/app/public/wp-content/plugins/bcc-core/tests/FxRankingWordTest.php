<?php
// Fixture control: says the word without using the class; never a candidate.

namespace Fx\Core\Tests;

use PHPUnit\Framework\TestCase;

final class FxRankingWordTest extends TestCase
{
    public function testWord(): void
    {
        self::assertSame('Ranking', ucfirst('ranking'));
    }
}
