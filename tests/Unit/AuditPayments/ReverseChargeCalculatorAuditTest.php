<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditPayments;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Shop\ReverseChargeCalculator;

final class ReverseChargeCalculatorAuditTest extends TestCase
{
    public function testMultiQuantityLineExtractsVatFromTheLineTotalNotTheRoundedUnit(): void
    {
        $result = (new ReverseChargeCalculator())->net(
            [['price' => 0.10, 'qty' => 10]],
            0.0,
            0.0,
            ['total' => 0.16, 'shipping' => 0.0, 'lines' => [0 => ['rate' => 19.0, 'amount' => 0.16]]],
        );

        self::assertSame(0.84, $result['subtotal']);
        self::assertSame(0.84, $result['total']);
        self::assertSame(0.16, $result['vat_exempted']);
        self::assertSame(0.84, $result['items'][0]['subtotal']);
    }

    public function testThreeUnitsAtTenEurosKeepTwoCentNetTotal(): void
    {
        $result = (new ReverseChargeCalculator())->net(
            [['price' => 10.00, 'qty' => 3]],
            0.0,
            0.0,
            ['total' => 4.79, 'shipping' => 0.0, 'lines' => [0 => ['rate' => 19.0, 'amount' => 4.79]]],
        );

        self::assertSame(25.21, $result['subtotal']);
        self::assertSame(25.21, $result['total']);
    }
}
