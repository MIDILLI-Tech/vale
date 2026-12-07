<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Infrastructure\EInvoice;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Shop\EInvoice\En16931Invoice;
use ValeApp\Infrastructure\EInvoice\CiiInvoiceXmlBuilder;

final class CiiInvoiceXmlBuilderTest extends TestCase
{
    private static function invoice(?string $preceding = null): En16931Invoice
    {
        return En16931Invoice::fromSnapshot([
            'invoice_number'  => 'INV-ORD-2026-1001',
            'issued_at'       => '2026-12-07 10:00:00',
            'order_number'    => 'ORD-2026-1001',
            'currency'        => 'EUR',
            'shop'            => [
                'company_name' => 'Vale Demo GmbH',
                'address_1'    => 'Hauptstr. 1',
                'city'         => 'Berlin',
                'postcode'     => '10115',
                'country'      => 'DE',
                'email'        => 'shop@example.com',
                'vat_number'   => 'DE123456789',
                'tax_number'   => '12/345/67890',
            ],
            'vat_breakdown' => [['rate' => 19.0, 'net' => 150.45, 'tax' => 29.54]],
            'billing'       => [
                'company_name' => 'Acme GmbH',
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
        ], $preceding);
    }

    public function testTheDocumentIsWellFormedCiiXml(): void
    {
        $xml      = (new CiiInvoiceXmlBuilder())->build(self::invoice());
        $document = simplexml_load_string($xml);

        self::assertNotFalse($document, 'CII output must be well-formed XML.');
        self::assertSame('CrossIndustryInvoice', $document->getName());
    }

    public function testHeaderUsesTheCenGuidelineAndNumericDates(): void
    {
        $xml = (new CiiInvoiceXmlBuilder())->build(self::invoice());

        self::assertStringContainsString('<ram:ID>urn:cen.eu:en16931:2017</ram:ID>', $xml);
        self::assertStringContainsString('<ram:ID>INV-ORD-2026-1001</ram:ID>', $xml);
        self::assertStringContainsString('<ram:TypeCode>380</ram:TypeCode>', $xml);
        self::assertStringContainsString('<udt:DateTimeString format="102">20261207</udt:DateTimeString>', $xml);
        self::assertStringContainsString('<ram:InvoiceCurrencyCode>EUR</ram:InvoiceCurrencyCode>', $xml);
    }

    public function testMonetarySummationMatchesTheModel(): void
    {
        $xml = (new CiiInvoiceXmlBuilder())->build(self::invoice());

        self::assertStringContainsString('<ram:LineTotalAmount>150.45</ram:LineTotalAmount>', $xml);
        self::assertStringContainsString('<ram:ChargeTotalAmount>5.00</ram:ChargeTotalAmount>', $xml);
        self::assertStringContainsString('<ram:TaxBasisTotalAmount>155.45</ram:TaxBasisTotalAmount>', $xml);
        self::assertStringContainsString('<ram:TaxTotalAmount currencyID="EUR">29.54</ram:TaxTotalAmount>', $xml);
        self::assertStringContainsString('<ram:GrandTotalAmount>184.99</ram:GrandTotalAmount>', $xml);
        self::assertStringContainsString('<ram:DuePayableAmount>184.99</ram:DuePayableAmount>', $xml);
    }

    public function testPartiesAndBuyerReferenceArePresent(): void
    {
        $xml = (new CiiInvoiceXmlBuilder())->build(self::invoice());

        self::assertStringContainsString('<ram:BuyerReference>ORD-2026-1001</ram:BuyerReference>', $xml);
        self::assertStringContainsString('<ram:SellerTradeParty><ram:Name>Vale Demo GmbH</ram:Name>', $xml);
        self::assertStringContainsString('<ram:ID schemeID="VA">DE123456789</ram:ID>', $xml);
        self::assertStringContainsString('<ram:BuyerTradeParty><ram:Name>Acme GmbH</ram:Name>', $xml);
        self::assertStringContainsString('<ram:ID schemeID="VA">DE987654321</ram:ID>', $xml);
    }

    public function testLineCarriesQuantityCategoryAndNetAmount(): void
    {
        $xml = (new CiiInvoiceXmlBuilder())->build(self::invoice());

        self::assertStringContainsString('<ram:BilledQuantity unitCode="C62">1</ram:BilledQuantity>', $xml);
        self::assertStringContainsString('<ram:CategoryCode>S</ram:CategoryCode>', $xml);
        self::assertStringContainsString('<ram:RateApplicablePercent>19.00</ram:RateApplicablePercent>', $xml);
        self::assertStringContainsString('<ram:LineTotalAmount>150.45</ram:LineTotalAmount>', $xml);
    }

    public function testACorrectionUsesTypeCode384(): void
    {
        $xml = (new CiiInvoiceXmlBuilder())->build(self::invoice('INV-ORD-2026-0999'));

        self::assertStringContainsString('<ram:TypeCode>384</ram:TypeCode>', $xml);
    }
}
