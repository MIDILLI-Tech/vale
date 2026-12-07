<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Application\Shop\EInvoice;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Shop\EInvoice\En16931Invoice;

final class En16931InvoiceTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function snapshot(array $overrides = []): array
    {
        return array_replace([
            'invoice_number'  => 'INV-ORD-2026-1001',
            'issued_at'       => '2026-12-07 10:00:00',
            'order_number'    => 'ORD-2026-1001',
            'delivery_date'   => '2026-12-05',
            'currency'        => 'EUR',
            'shop'            => [
                'company_name' => 'Vale Demo GmbH',
                'address_1'    => 'Hauptstr. 1',
                'address_2'    => '',
                'city'         => 'Berlin',
                'postcode'     => '10115',
                'country'      => 'DE',
                'phone'        => '+49 30 1234',
                'email'        => 'shop@example.com',
                'vat_number'   => 'DE123456789',
                'tax_number'   => '12/345/67890',
            ],
            'vat_breakdown'   => [['rate' => 19.0, 'net' => 150.45, 'tax' => 29.54]],
            'billing'         => [
                'company_name' => 'Acme GmbH',
                'first_name'   => 'Jane',
                'last_name'    => 'Doe',
                'vat_number'   => 'DE987654321',
                'address_1'    => 'Main St 123',
                'city'         => 'Berlin',
                'postcode'     => '10115',
                'country'      => 'DE',
                'email'        => 'jane@example.com',
            ],
            'reverse_charge'  => false,
            'tax_regime'      => 'normal_vat',
            'tax_rate'        => 19.0,
            'tax_zero_reason' => '',
            'items'           => [[
                'name'       => 'Demo Product',
                'sku'        => 'SKU-1',
                'quantity'   => 1,
                'price'      => 179.99,
                'tax_rate'   => 19.0,
                'tax_amount' => 29.54,
            ]],
            'subtotal' => 179.99,
            'shipping' => 5.00,
            'tax'      => 29.54,
            'discount' => 0.0,
            'total'    => 184.99,
        ], $overrides);
    }

    public function testMapsTheDocumentHeaderAndParties(): void
    {
        $invoice = En16931Invoice::fromSnapshot(self::snapshot());

        self::assertSame('INV-ORD-2026-1001', $invoice->invoiceNumber);
        self::assertSame('2026-12-07', $invoice->issueDate);
        self::assertSame('EUR', $invoice->currency);
        self::assertSame('ORD-2026-1001', $invoice->buyerReference);
        self::assertSame(En16931Invoice::TYPE_INVOICE, $invoice->invoiceTypeCode);
        self::assertNull($invoice->precedingInvoiceNumber);

        self::assertSame('Vale Demo GmbH', $invoice->seller['name']);
        self::assertSame('DE123456789', $invoice->seller['vat_id']);
        self::assertSame('DE', $invoice->seller['country']);

        self::assertSame('Acme GmbH', $invoice->buyer['name']);
        self::assertSame('DE987654321', $invoice->buyer['vat_id']);
    }

    public function testLineAmountsBreakDownTheGrossPriceIntoNetAndVat(): void
    {
        $invoice = En16931Invoice::fromSnapshot(self::snapshot());
        $line    = $invoice->lines[0];

        self::assertSame('Demo Product', $line['name']);
        self::assertSame('S', $line['vat_category']);
        self::assertSame(19.0, $line['vat_rate']);
        self::assertEqualsWithDelta(150.45, $line['net_amount'], 0.001);
        self::assertEqualsWithDelta(29.54, $line['tax_amount'], 0.001);
        self::assertEqualsWithDelta(150.45, $line['unit_price'], 0.001);
    }

    public function testTotalsKeepTheShopInvariant(): void
    {
        $totals = En16931Invoice::fromSnapshot(self::snapshot())->totals;

        self::assertEqualsWithDelta(150.45, $totals['line_total'], 0.001);
        self::assertEqualsWithDelta(5.00, $totals['charge'], 0.001);
        self::assertEqualsWithDelta(0.00, $totals['allowance'], 0.001);
        self::assertEqualsWithDelta(155.45, $totals['tax_exclusive'], 0.001);
        self::assertEqualsWithDelta(29.54, $totals['tax_total'], 0.001);
        self::assertEqualsWithDelta(184.99, $totals['tax_inclusive'], 0.001);
        self::assertEqualsWithDelta(184.99, $totals['payable'], 0.001);

        // tax_exclusive + tax_total must land exactly on the order total.
        self::assertEqualsWithDelta(
            $totals['tax_inclusive'],
            round($totals['tax_exclusive'] + $totals['tax_total'], 2),
            0.001,
        );
        // lines + charges - allowances must land on the tax-exclusive base.
        self::assertEqualsWithDelta(
            $totals['tax_exclusive'],
            round($totals['line_total'] + $totals['charge'] - $totals['allowance'], 2),
            0.001,
        );
    }

    public function testADiscountBecomesADocumentAllowance(): void
    {
        $totals = En16931Invoice::fromSnapshot(self::snapshot([
            'discount' => 10.00,
            'total'    => 174.99,
        ]))->totals;

        self::assertEqualsWithDelta(10.00, $totals['allowance'], 0.001);
        self::assertEqualsWithDelta(174.99, $totals['tax_inclusive'], 0.001);
        self::assertEqualsWithDelta(145.45, $totals['tax_exclusive'], 0.001);
    }

    public function testReverseChargeUsesTheAeCategory(): void
    {
        $invoice = En16931Invoice::fromSnapshot(self::snapshot(['reverse_charge' => true]));

        self::assertSame('AE', $invoice->vatCategory);
        self::assertTrue($invoice->reverseCharge);
        self::assertSame('Reverse charge', $invoice->vatExemptionReason);
    }

    public function testZeroRatedSupplyFallsBackToExemptWithAReason(): void
    {
        $invoice = En16931Invoice::fromSnapshot(self::snapshot([
            'tax_regime'      => 'no_tax',
            'tax_rate'        => 0.0,
            'tax'             => 0.0,
            'total'           => 184.99,
            'vat_breakdown'   => [['rate' => 0.0, 'net' => 179.99, 'tax' => 0.0]],
            'items'           => [[
                'name'       => 'Demo Product',
                'quantity'   => 1,
                'price'      => 179.99,
                'tax_rate'   => 0.0,
                'tax_amount' => 0.0,
            ]],
            'tax_zero_reason' => 'Intra-community supply',
        ]));

        self::assertSame('K', $invoice->vatCategory);
        self::assertSame('Intra-community supply', $invoice->vatExemptionReason);
        self::assertSame('K', $invoice->lines[0]['vat_category']);
    }

    public function testACorrectionIsMarkedAndReferencesTheOriginal(): void
    {
        $invoice = En16931Invoice::fromSnapshot(self::snapshot(), 'INV-ORD-2026-1001');

        self::assertSame(En16931Invoice::TYPE_CORRECTED, $invoice->invoiceTypeCode);
        self::assertSame('INV-ORD-2026-1001', $invoice->precedingInvoiceNumber);
        self::assertSame('Corrects invoice INV-ORD-2026-1001', $invoice->note);
    }

    public function testCrossBorderEuIsDetectedFromBothParties(): void
    {
        self::assertFalse(En16931Invoice::fromSnapshot(self::snapshot())->isCrossBorderEu());
        self::assertTrue(En16931Invoice::fromSnapshot(self::snapshot([
            'billing' => ['company_name' => 'Paris SARL', 'country' => 'FR', 'city' => 'Paris'],
        ]))->isCrossBorderEu());
    }
}
