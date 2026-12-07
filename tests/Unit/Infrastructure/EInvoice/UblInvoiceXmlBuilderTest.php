<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Infrastructure\EInvoice;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Shop\EInvoice\En16931Invoice;
use ValeApp\Infrastructure\EInvoice\UblInvoiceXmlBuilder;

final class UblInvoiceXmlBuilderTest extends TestCase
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

    public function testTheDocumentIsWellFormedXml(): void
    {
        $xml      = (new UblInvoiceXmlBuilder())->build(self::invoice());
        $document = simplexml_load_string($xml);

        self::assertNotFalse($document, 'UBL output must be well-formed XML.');
        self::assertSame('Invoice', $document->getName());
    }

    public function testCarriesTheXRechnungCustomisationAndMandatoryReferences(): void
    {
        $xml = (new UblInvoiceXmlBuilder())->build(self::invoice());

        self::assertStringContainsString(
            '<cbc:CustomizationID>urn:cen.eu:en16931:2017#compliant#urn:xoev-de:kosit:standard:xrechnung_3.0</cbc:CustomizationID>',
            $xml,
        );
        self::assertStringContainsString('<cbc:ID>INV-ORD-2026-1001</cbc:ID>', $xml);
        self::assertStringContainsString('<cbc:BuyerReference>ORD-2026-1001</cbc:BuyerReference>', $xml);
        self::assertStringContainsString('<cbc:InvoiceTypeCode>380</cbc:InvoiceTypeCode>', $xml);
        self::assertStringContainsString('<cbc:DocumentCurrencyCode>EUR</cbc:DocumentCurrencyCode>', $xml);
        self::assertStringContainsString('<cbc:IssueDate>2026-12-07</cbc:IssueDate>', $xml);
    }

    public function testCarriesBothPartiesAndTheirTaxIdentifiers(): void
    {
        $xml = (new UblInvoiceXmlBuilder())->build(self::invoice());

        self::assertStringContainsString('<cac:AccountingSupplierParty>', $xml);
        self::assertStringContainsString('<cbc:Name>Vale Demo GmbH</cbc:Name>', $xml);
        self::assertStringContainsString('<cbc:CompanyID>DE123456789</cbc:CompanyID>', $xml);
        self::assertStringContainsString('<cac:AccountingCustomerParty>', $xml);
        self::assertStringContainsString('<cbc:Name>Acme GmbH</cbc:Name>', $xml);
        self::assertStringContainsString('<cbc:CompanyID>DE987654321</cbc:CompanyID>', $xml);
    }

    public function testReportsTheSameTotalsAsTheModel(): void
    {
        $xml = (new UblInvoiceXmlBuilder())->build(self::invoice());

        self::assertStringContainsString('<cbc:TaxAmount currencyID="EUR">29.54</cbc:TaxAmount>', $xml);
        self::assertStringContainsString('<cbc:TaxExclusiveAmount currencyID="EUR">155.45</cbc:TaxExclusiveAmount>', $xml);
        self::assertStringContainsString('<cbc:TaxInclusiveAmount currencyID="EUR">184.99</cbc:TaxInclusiveAmount>', $xml);
        self::assertStringContainsString('<cbc:PayableAmount currencyID="EUR">184.99</cbc:PayableAmount>', $xml);
        self::assertStringContainsString('<cbc:LineExtensionAmount currencyID="EUR">150.45</cbc:LineExtensionAmount>', $xml);
        self::assertStringContainsString('<cbc:ChargeTotalAmount currencyID="EUR">5.00</cbc:ChargeTotalAmount>', $xml);
    }

    public function testEveryLineCarriesTheVatCategoryAndRate(): void
    {
        $xml = (new UblInvoiceXmlBuilder())->build(self::invoice());

        self::assertStringContainsString('<cac:InvoiceLine>', $xml);
        self::assertStringContainsString('<cbc:InvoicedQuantity unitCode="C62">1</cbc:InvoicedQuantity>', $xml);
        self::assertStringContainsString('<cac:ClassifiedTaxCategory><cbc:ID>S</cbc:ID><cbc:Percent>19.00</cbc:Percent>', $xml);
    }

    public function testACorrectionIsTypedAndReferencesThePreviousInvoice(): void
    {
        $xml = (new UblInvoiceXmlBuilder())->build(self::invoice('INV-ORD-2026-0999'));

        self::assertStringContainsString('<cbc:InvoiceTypeCode>384</cbc:InvoiceTypeCode>', $xml);
        self::assertStringContainsString('<cac:BillingReference><cac:InvoiceDocumentReference><cbc:ID>INV-ORD-2026-0999</cbc:ID>', $xml);
    }

    public function testSpecialCharactersAreEscaped(): void
    {
        $invoice = En16931Invoice::fromSnapshot([
            'invoice_number' => 'INV-<&>"1',
            'issued_at'      => '2026-12-07 10:00:00',
            'order_number'   => 'ORD-&1',
            'currency'       => 'EUR',
            'shop'           => ['company_name' => 'Müller & Söhne <GmbH>', 'country' => 'DE'],
            'billing'        => ['company_name' => 'Bäckerei "Süd"', 'country' => 'DE'],
            'items'          => [['name' => 'Brot & Brötchen', 'quantity' => 1, 'price' => 10.00, 'tax_rate' => 7.0]],
            'subtotal'       => 10.00,
            'shipping'       => 0.0,
            'tax'            => 0.65,
            'discount'       => 0.0,
            'total'          => 10.00,
        ]);

        $xml = (new UblInvoiceXmlBuilder())->build($invoice);

        self::assertNotFalse(simplexml_load_string($xml));
        self::assertStringContainsString('Müller &amp; Söhne &lt;GmbH&gt;', $xml);
        self::assertStringContainsString('Brot &amp; Brötchen', $xml);
    }
}
