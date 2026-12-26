<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Application\Shop\EInvoice;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ValeApp\Application\Shop\EInvoice\En16931Invoice;

/** The EN 16931 calculation rules, checked on orders as the checkout stores them. */
final class En16931ArithmeticTest extends TestCase
{
    /**
     * @param list<array<string, mixed>> $items price, quantity, tax_rate (null when untaxed)
     * @return array<string, mixed>
     */
    private static function snapshot(array $items, float $shipping = 0.0, float $discount = 0.0, array $overrides = []): array
    {
        $included = static fn (float $gross, ?float $rate): float => $rate === null
            ? 0.0
            : round($gross - $gross / (1 + $rate / 100), 2);

        $subtotal = array_sum(array_map(static fn (array $i): float => round($i['price'] * $i['quantity'], 2), $items));
        $tax      = $included($shipping, 19.0);
        foreach ($items as &$item) {
            $gross              = round($item['price'] * $item['quantity'], 2);
            $lineTax            = $included($gross - $discount * $gross / $subtotal, $item['tax_rate']);
            $item['name']       = 'Item';
            $item['tax_amount'] = $item['tax_rate'] === null ? null : $lineTax;
            $tax += $lineTax;
        }
        unset($item);

        return array_replace([
            'invoice_number' => 'INV-1',
            'issued_at'      => '2026-12-07 10:00:00',
            'order_number'   => 'ORD-1',
            'currency'       => 'EUR',
            'shop'           => ['company_name' => 'Shop', 'country' => 'DE', 'vat_number' => 'DE123456789'],
            'billing'        => ['company_name' => 'Buyer', 'country' => 'DE'],
            'tax_regime'     => 'normal_vat',
            'tax_rate'       => 19.0,
            'items'          => $items,
            'subtotal'       => $subtotal,
            'shipping'       => $shipping,
            'discount'       => $discount,
            'tax'            => round($tax, 2),
            'total'          => round($subtotal + $shipping - $discount, 2),
        ], $overrides);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function orders(): iterable
    {
        $standard = ['price' => 119.0, 'quantity' => 1, 'tax_rate' => 19.0];
        $reduced  = ['price' => 9.99, 'quantity' => 3, 'tax_rate' => 7.0];
        $untaxed  = ['price' => 20.0, 'quantity' => 2, 'tax_rate' => null];

        yield 'single rate' => [self::snapshot([$standard])];
        yield 'shipping' => [self::snapshot([$standard], 5.95)];
        yield 'discount' => [self::snapshot([$standard], 5.95, 17.85)];
        yield 'two rates with discount' => [self::snapshot([$standard, $reduced], 4.90, 13.37)];
        yield 'taxed and untaxed lines' => [self::snapshot([$standard, $untaxed], 4.90)];
        yield 'taxed and untaxed lines with discount' => [self::snapshot([$standard, $reduced, $untaxed], 4.90, 25.0)];
        yield 'only shipping is taxed' => [self::snapshot([$untaxed], 4.90)];
        yield 'many pieces' => [self::snapshot([['price' => 0.37, 'quantity' => 977, 'tax_rate' => 19.0]])];
        yield 'fully discounted' => [self::snapshot([$standard], 0.0, 119.0)];
        yield 'snapshot with a breakdown that ignores the discount' => [self::snapshot([$standard], 5.95, 17.85, [
            'vat_breakdown' => [['rate' => 19.0, 'net' => 105.0, 'tax' => 17.10]],
        ])];
    }

    /** @param array<string, mixed> $snapshot */
    #[DataProvider('orders')]
    public function testEveryCalculationRuleHolds(array $snapshot): void
    {
        $invoice = En16931Invoice::fromSnapshot($snapshot);
        $totals  = $invoice->totals;

        self::assertEqualsWithDelta($totals['line_total'], array_sum(array_column($invoice->lines, 'net_amount')), 0.001, 'BR-CO-10');
        self::assertEqualsWithDelta(
            $totals['tax_exclusive'],
            $totals['line_total'] - $totals['allowance'] + $totals['charge'],
            0.001,
            'BR-CO-13',
        );
        self::assertEqualsWithDelta($totals['tax_total'], array_sum(array_column($invoice->taxSubtotals, 'tax_amount')), 0.001, 'BR-CO-14');
        self::assertEqualsWithDelta($totals['tax_inclusive'], $totals['tax_exclusive'] + $totals['tax_total'], 0.001, 'BR-CO-15');

        foreach ($invoice->taxSubtotals as $subtotal) {
            $sum = 0.0;
            foreach ($invoice->lines as $line) {
                $sum += $line['vat_rate'] === $subtotal['rate'] ? $line['net_amount'] : 0.0;
            }
            foreach ($invoice->allowanceCharges as $entry) {
                if ($entry['rate'] === $subtotal['rate']) {
                    $sum += $entry['is_charge'] ? $entry['amount'] : -$entry['amount'];
                }
            }
            self::assertEqualsWithDelta($subtotal['taxable_amount'], $sum, 0.001, 'BR-S-08');
            self::assertEqualsWithDelta($subtotal['tax_amount'], $subtotal['taxable_amount'] * $subtotal['rate'] / 100, 0.05, 'BR-CO-17');
        }

        foreach ($invoice->lines as $line) {
            self::assertEqualsWithDelta($line['net_amount'], $line['quantity'] * $line['unit_price'], 0.005);
        }
    }

    public function testUntaxedLinesDoNotInheritTheShopRate(): void
    {
        $invoice = En16931Invoice::fromSnapshot(self::snapshot([
            ['price' => 119.0, 'quantity' => 1, 'tax_rate' => 19.0],
            ['price' => 40.0, 'quantity' => 1, 'tax_rate' => null],
        ]));

        self::assertSame(['S', 'Z'], array_column($invoice->lines, 'vat_category'));
        self::assertSame(40.0, $invoice->lines[1]['net_amount']);
        self::assertSame([], $invoice->allowanceCharges);
    }

    public function testAReverseChargeInvoiceStatesNoVatAnywhere(): void
    {
        $invoice = En16931Invoice::fromSnapshot(self::snapshot(
            [['price' => 100.0, 'quantity' => 1, 'tax_rate' => null]],
            5.0,
            0.0,
            ['reverse_charge' => true, 'tax' => 0.0],
        ));

        self::assertSame(['AE'], array_column($invoice->lines, 'vat_category'));
        self::assertSame([['rate' => 0.0, 'category' => 'AE', 'taxable_amount' => 105.0, 'tax_amount' => 0.0]], $invoice->taxSubtotals);
        self::assertSame('VATEX-EU-AE', $invoice->vatExemptionCode);
    }

    public function testASmallBusinessKeepsItsVatIdentifierByUsingTheExemptCategory(): void
    {
        $invoice = En16931Invoice::fromSnapshot(self::snapshot(
            [['price' => 100.0, 'quantity' => 1, 'tax_rate' => null]],
            0.0,
            0.0,
            ['tax_regime' => 'no_tax', 'tax_rate' => 0.0, 'tax' => 0.0, 'tax_zero_reason' => 'Kleinunternehmer gemäß § 19 UStG'],
        ));

        self::assertSame('E', $invoice->vatCategory);
        self::assertSame('Kleinunternehmer gemäß § 19 UStG', $invoice->vatExemptionReason);
    }

    public function testAPaidOrderHasNothingLeftToPay(): void
    {
        $snapshot = self::snapshot([['price' => 119.0, 'quantity' => 1, 'tax_rate' => 19.0]]);
        $open     = En16931Invoice::fromSnapshot($snapshot);
        $paid     = En16931Invoice::fromSnapshot($snapshot + ['paid_at' => '2026-12-06 09:00:00', 'payment_method' => 'stripe']);

        self::assertSame(119.0, $open->totals['payable']);
        self::assertNotNull($open->paymentTerms);
        self::assertSame(0.0, $paid->totals['payable']);
        self::assertSame(119.0, $paid->totals['prepaid']);
        self::assertSame('68', $paid->paymentMeansCode);
    }

    public function testVatIdentifiersAreNormalised(): void
    {
        $invoice = En16931Invoice::fromSnapshot(self::snapshot(
            [['price' => 119.0, 'quantity' => 1, 'tax_rate' => 19.0]],
            0.0,
            0.0,
            ['billing' => ['company_name' => 'Buyer', 'country' => 'GR', 'vat_number' => 'gr 123 456 789']],
        ));

        self::assertSame('EL123456789', $invoice->buyer['vat_id']);
    }

    public function testShippingKeepsTheRateItWasTaxedWithAfterARateChange(): void
    {
        $invoice = En16931Invoice::fromSnapshot(self::snapshot(
            [['price' => 119.0, 'quantity' => 1, 'tax_rate' => 19.0]],
            5.95,
            0.0,
            ['tax_rate' => 16.0],
        ));

        self::assertSame([19.0], array_column($invoice->taxSubtotals, 'rate'));
        self::assertSame(105.0, $invoice->taxSubtotals[0]['taxable_amount']);
    }

    public function testANationalTaxNumberIsNotStatedAsVatIdentifier(): void
    {
        $buyer = static fn (array $billing): array => En16931Invoice::fromSnapshot(self::snapshot(
            [['price' => 119.0, 'quantity' => 1, 'tax_rate' => 19.0]],
            0.0,
            0.0,
            ['billing' => $billing],
        ))->buyer;

        self::assertSame('', $buyer(['country' => 'TR', 'vat_number' => '1234567890'])['vat_id']);
        self::assertSame('FR12345678901', $buyer(['country' => 'FR', 'vat_number' => 'FR 12345678901'])['vat_id']);
    }
}
