<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Infrastructure\EInvoice;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ValeApp\Application\Shop\EInvoice\En16931Invoice;
use ValeApp\Infrastructure\EInvoice\CiiInvoiceXmlBuilder;
use ValeApp\Infrastructure\EInvoice\UblInvoiceXmlBuilder;

final class EInvoiceDocumentRulesTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function snapshot(array $overrides = []): array
    {
        return array_replace([
            'invoice_number' => 'INV-1',
            'issued_at'      => '2026-12-07 10:00:00',
            'order_number'   => 'ORD-1',
            'delivery_date'  => '2026-12-05',
            'currency'       => 'EUR',
            'shop'           => [
                'company_name' => 'Shop', 'address_1' => 'Street 1', 'city' => 'Berlin', 'postcode' => '10115',
                'country'      => 'DE', 'phone' => '+49 30 1', 'email' => 'shop@example.com', 'vat_number' => 'DE123456789',
            ],
            'billing' => [
                'company_name' => 'Buyer', 'address_1' => 'Rue 1', 'city' => 'Paris', 'postcode' => '75001',
                'country'      => 'FR', 'email' => 'buyer@example.com', 'vat_number' => 'FR12345678901',
            ],
            'tax_regime' => 'normal_vat',
            'tax_rate'   => 19.0,
            'items'      => [['name' => 'Goods', 'quantity' => 1, 'price' => 119.0, 'tax_rate' => 19.0, 'tax_amount' => 16.15]],
            'subtotal'   => 119.0,
            'shipping'   => 5.95,
            'discount'   => 17.85,
            'tax'        => 17.10,
            'total'      => 107.10,
        ], $overrides);
    }

    /** @return array<string, mixed> */
    private static function untaxed(array $overrides): array
    {
        return self::snapshot($overrides + [
            'items'    => [['name' => 'Goods', 'quantity' => 1, 'price' => 100.0, 'tax_rate' => null, 'tax_amount' => null]],
            'subtotal' => 100.0,
            'shipping' => 5.0,
            'discount' => 0.0,
            'tax'      => 0.0,
            'total'    => 105.0,
        ]);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function snapshots(): iterable
    {
        yield 'discounted' => [self::snapshot()];
        yield 'reverse charge' => [self::untaxed(['reverse_charge' => true])];
        yield 'intra-community' => [self::untaxed([
            'tax_regime' => 'no_tax', 'tax_rate' => 0.0, 'tax_zero_reason' => 'Intra-community supply',
        ])];
        yield 'paid online' => [self::snapshot(['paid_at' => '2026-12-06 09:00:00', 'payment_method' => 'stripe'])];
        yield 'seller without VAT ID' => [self::snapshot([
            'shop' => ['company_name' => 'Shop', 'country' => 'DE', 'tax_number' => '12/345/67890'],
        ])];
    }

    /** @param array<string, mixed> $snapshot */
    #[DataProvider('snapshots')]
    public function testTheCiiDocumentIsSchemaValid(array $snapshot): void
    {
        $schema = dirname(__DIR__, 4) . '/vendor/horstoeko/zugferd/src/schema/FACTUR-X_EN16931.xsd';
        if (!is_file($schema)) {
            self::markTestSkipped('ZUGFeRD schema not installed.');
        }

        foreach ([null, 'INV-0'] as $preceding) {
            $document = new \DOMDocument();
            $document->loadXML((new CiiInvoiceXmlBuilder())->build(En16931Invoice::fromSnapshot($snapshot, $preceding)));

            $previous = libxml_use_internal_errors(true);
            $valid    = $document->schemaValidate($schema);
            $errors   = array_map(static fn (\LibXMLError $e): string => trim($e->message), libxml_get_errors());
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            self::assertTrue($valid, implode(' | ', $errors));
        }
    }

    public function testDocumentAllowancesAndChargesAreItemisedInBothSyntaxes(): void
    {
        $invoice = En16931Invoice::fromSnapshot(self::snapshot());
        $cii     = (new CiiInvoiceXmlBuilder())->build($invoice);
        $ubl     = (new UblInvoiceXmlBuilder())->build($invoice);

        self::assertStringContainsString('<ram:ActualAmount>15.00</ram:ActualAmount><ram:Reason>Discount</ram:Reason>', $cii);
        self::assertStringContainsString('<ram:ActualAmount>5.00</ram:ActualAmount><ram:Reason>Shipping</ram:Reason>', $cii);
        self::assertSame(2, substr_count($ubl, '<cac:AllowanceCharge>'));
        self::assertStringContainsString('<cbc:AllowanceTotalAmount currencyID="EUR">15.00</cbc:AllowanceTotalAmount>', $ubl);
    }

    public function testExemptCategoriesStateAZeroRateAndTheReasonOnlyInTheBreakdown(): void
    {
        $ubl = (new UblInvoiceXmlBuilder())->build(En16931Invoice::fromSnapshot(self::untaxed(['reverse_charge' => true])));

        self::assertStringContainsString(
            '<cac:TaxCategory><cbc:ID>AE</cbc:ID><cbc:Percent>0.00</cbc:Percent>'
            . '<cbc:TaxExemptionReasonCode>VATEX-EU-AE</cbc:TaxExemptionReasonCode><cbc:TaxExemptionReason>Reverse charge</cbc:TaxExemptionReason>',
            $ubl,
        );
        self::assertStringContainsString(
            '<cac:ClassifiedTaxCategory><cbc:ID>AE</cbc:ID><cbc:Percent>0.00</cbc:Percent><cac:TaxScheme>',
            $ubl,
        );
        self::assertSame(1, substr_count($ubl, '<cbc:TaxExemptionReason>'));
    }

    public function testAnIntraCommunitySupplyNamesTheDeliveryCountry(): void
    {
        $invoice = En16931Invoice::fromSnapshot(self::untaxed([
            'tax_regime' => 'no_tax', 'tax_rate' => 0.0, 'tax_zero_reason' => 'Intra-community supply',
        ]));

        self::assertStringContainsString(
            '<cac:DeliveryLocation><cac:Address><cbc:StreetName>Rue 1</cbc:StreetName><cbc:CityName>Paris</cbc:CityName>',
            (new UblInvoiceXmlBuilder())->build($invoice),
        );
        self::assertStringContainsString('<ram:ShipToTradeParty>', (new CiiInvoiceXmlBuilder())->build($invoice));
    }

    public function testATaxNumberIsNotPresentedAsAVatIdentifier(): void
    {
        $ubl = (new UblInvoiceXmlBuilder())->build(En16931Invoice::fromSnapshot(self::snapshot([
            'shop' => ['company_name' => 'Shop', 'country' => 'DE', 'tax_number' => '12/345/67890'],
        ])));

        self::assertStringContainsString('<cbc:CompanyID>12/345/67890</cbc:CompanyID><cac:TaxScheme><cbc:ID>FC</cbc:ID>', $ubl);
        self::assertStringContainsString('<cac:PartyIdentification><cbc:ID>12/345/67890</cbc:ID>', $ubl);
    }

    public function testPaymentInstructionsArePresentWithoutABankAccount(): void
    {
        $ubl = (new UblInvoiceXmlBuilder())->build(En16931Invoice::fromSnapshot(self::snapshot()));

        self::assertStringContainsString('<cac:PaymentMeans><cbc:PaymentMeansCode>1</cbc:PaymentMeansCode></cac:PaymentMeans>', $ubl);
        self::assertStringContainsString('<cac:PaymentTerms><cbc:Note>', $ubl);
    }

    public function testCharactersXmlCannotCarryAreDropped(): void
    {
        $invoice = En16931Invoice::fromSnapshot(self::snapshot([
            'items' => [['name' => "Bad\x0B name \xC3\x28", 'quantity' => 1, 'price' => 119.0, 'tax_rate' => 19.0, 'tax_amount' => 16.15]],
        ]));

        foreach ([new UblInvoiceXmlBuilder(), new CiiInvoiceXmlBuilder()] as $builder) {
            $xml = $builder->build($invoice);
            self::assertNotFalse(simplexml_load_string($xml));
            self::assertStringContainsString('Bad name', $xml);
        }
    }
}
