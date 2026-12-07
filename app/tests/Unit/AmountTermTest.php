<?php

namespace App\Tests\Unit;

use App\Hibiscus\AmountTerm;
use PHPUnit\Framework\TestCase;

final class AmountTermTest extends TestCase
{
    public function testParsesAmounts(): void
    {
        $t = AmountTerm::parse('44,90');
        self::assertSame([44.9, 44.9, 0, true], [$t->min, $t->max, $t->sign, $t->alsoText]);

        $t = AmountTerm::parse('-1.234,56€');
        self::assertSame([1234.56, 1234.56, -1, false], [$t->min, $t->max, $t->sign, $t->alsoText]);

        $t = AmountTerm::parse('44');
        self::assertSame([44.0, 44.99, 0, true], [$t->min, $t->max, $t->sign, $t->alsoText]);

        $t = AmountTerm::parse('>100');
        self::assertSame([100.01, null], [$t->min, $t->max]);

        $t = AmountTerm::parse('<=50');
        self::assertSame([0.0, 50.0], [$t->min, $t->max]);

        $t = AmountTerm::parse('200-100');
        self::assertSame([100.0, 200.0, false], [$t->min, $t->max, $t->alsoText]);

        $t = AmountTerm::parse('1.000');
        self::assertSame(1000.0, $t->min);
    }

    public function testIgnoresWords(): void
    {
        foreach (['Amazon', 'DE12', '302-1234567-7654321', '11/2026', '', '-'] as $w) {
            self::assertNull(AmountTerm::parse($w), $w);
        }
    }
}
