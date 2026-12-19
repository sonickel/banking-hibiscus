<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Controller\LoanController;
use PHPUnit\Framework\TestCase;

final class LoanNumberTest extends TestCase
{
    public function testEditFormValuesRoundTrip(): void
    {
        // So stehen die Werte beim Bearbeiten im Formular
        self::assertSame(0.95, LoanController::number(number_format(0.95, 3, ',', '.')));
        self::assertSame(120000.0, LoanController::number(number_format(120000, 2, ',', '.')));
        self::assertSame(420.04, LoanController::number(number_format(420.04, 2, ',', '.')));
    }
}
