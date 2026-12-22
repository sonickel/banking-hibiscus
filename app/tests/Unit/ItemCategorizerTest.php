<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Receipt\ItemCategorizer;
use PHPUnit\Framework\TestCase;

final class ItemCategorizerTest extends TestCase
{
    public function testSingleItems(): void
    {
        self::assertSame(602, ItemCategorizer::forName("Levi's Herren 559™ Relaxed Straight Jeans"));
        self::assertSame(603, ItemCategorizer::forName('Anker USB-C Ladegerät 65W'));
        self::assertSame(606, ItemCategorizer::forName('Bosch Akku-Bohrschrauber 18V'));
        self::assertSame(502, ItemCategorizer::forName('Oral-B Aufsteckbürsten 8 Stück'));
        self::assertNull(ItemCategorizer::forName('Geschenkgutschein'));
    }

    public function testValueDecides(): void
    {
        $items = [
            ['name' => 'Bosch Akku-Bohrschrauber 18V', 'qty' => 1, 'price' => 99.90],
            ['name' => 'USB-C Kabel', 'qty' => 1, 'price' => 8.65],
        ];
        self::assertSame(606, ItemCategorizer::categorize($items));
        // ohne klaren Schwerpunkt keine Kategorie
        self::assertNull(ItemCategorizer::categorize([['name' => 'Jeans', 'qty' => 1, 'price' => 40.0], ['name' => 'Kopfhörer', 'qty' => 1, 'price' => 30.0], ['name' => 'Gutschein', 'qty' => 1, 'price' => 30.0]]));
        // nur der Betreff, ohne Preis
        self::assertSame(602, ItemCategorizer::categorize([['name' => "Levi's Herren 559™ Relaxed", 'qty' => 1, 'price' => null]]));
    }
}
