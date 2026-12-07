<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Infrastructure\EInvoice;

use horstoeko\zugferd\ZugferdDocumentPdfReader;
use PHPUnit\Framework\TestCase;
use ValeApp\Application\Shop\EInvoice\En16931Invoice;
use ValeApp\Infrastructure\EInvoice\ZugferdPdfBuilder;

/**
 * The ZUGFeRD file has to be one document for two readers: a PDF/A-3 a human
 * can open and the CII XML the buyer's system parses.
 */
final class ZugferdPdfBuilderTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function snapshot(): array
    {
        return [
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
        ];
    }

    private function sourcePdf(): string
    {
        if (!class_exists(\Dompdf\Dompdf::class)) {
            self::markTestSkipped('Dompdf is not installed.');
        }

        $dompdf = new \Dompdf\Dompdf();
        $dompdf->loadHtml('<h1>Invoice</h1><p>Demo Product</p>');
        $dompdf->setPaper('A4');
        $dompdf->render();

        return $dompdf->output();
    }

    public function testProducesAPdfA3WithTheCiiXmlAttached(): void
    {
        $hybrid = (new ZugferdPdfBuilder())->build(
            En16931Invoice::fromSnapshot(self::snapshot()),
            $this->sourcePdf(),
        );

        self::assertStringStartsWith('%PDF-', $hybrid);
        self::assertStringContainsString('pdfaid:part>3', $hybrid);
        self::assertStringContainsString('pdfaid:conformance>B', $hybrid);
        self::assertStringContainsString('factur-x.xml', $hybrid);
        self::assertStringContainsString('AFRelationship', $hybrid);
    }

    public function testTheEmbeddedXmlCarriesTheInvoiceData(): void
    {
        $hybrid = (new ZugferdPdfBuilder())->build(
            En16931Invoice::fromSnapshot(self::snapshot()),
            $this->sourcePdf(),
        );

        $xml = ZugferdDocumentPdfReader::getXmlFromContent($hybrid);

        self::assertNotFalse(simplexml_load_string($xml));
        self::assertStringContainsString('INV-ORD-2026-1001', $xml);
        self::assertStringContainsString('184.99', $xml);
        self::assertStringContainsString('urn:cen.eu:en16931:2017', $xml);
    }

    public function testTheEmbeddedXmlOfACorrectionUsesTypeCode384(): void
    {
        $hybrid = (new ZugferdPdfBuilder())->build(
            En16931Invoice::fromSnapshot(self::snapshot(), 'INV-ORD-2026-0999'),
            $this->sourcePdf(),
        );

        $xml = ZugferdDocumentPdfReader::getXmlFromContent($hybrid);

        self::assertStringContainsString('<ram:TypeCode>384</ram:TypeCode>', $xml);
    }
}
