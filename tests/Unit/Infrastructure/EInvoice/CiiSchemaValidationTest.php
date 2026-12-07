<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Infrastructure\EInvoice;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Shop\EInvoice\En16931Invoice;
use ValeApp\Infrastructure\EInvoice\CiiInvoiceXmlBuilder;

/**
 * The generated CII payload must satisfy the EN 16931 ZUGFeRD/Factur-X schema,
 * otherwise the buyer's accounting system rejects the file outright.
 */
final class CiiSchemaValidationTest extends TestCase
{
    private const SCHEMA = 'vendor/horstoeko/zugferd/src/schema/FACTUR-X_EN16931.xsd';

    /** @return array<string, mixed> */
    private static function snapshot(array $overrides = []): array
    {
        return array_replace([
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
        ], $overrides);
    }

    private function assertSchemaValid(string $xml): void
    {
        $schemaPath = dirname(__DIR__, 4) . '/' . self::SCHEMA;
        if (!is_file($schemaPath)) {
            self::markTestSkipped('ZUGFeRD schema not installed.');
        }

        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xml));

        $previous = libxml_use_internal_errors(true);
        $valid    = $document->schemaValidate($schemaPath);
        $errors   = array_map(
            static fn (\LibXMLError $error): string => trim($error->message) . ' (line ' . $error->line . ')',
            libxml_get_errors(),
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        self::assertTrue($valid, 'CII payload failed the EN 16931 schema: ' . implode(' | ', $errors));
    }

    public function testATaxedInvoiceValidatesAgainstTheEn16931Schema(): void
    {
        $xml = (new CiiInvoiceXmlBuilder())->build(En16931Invoice::fromSnapshot(self::snapshot()));

        $this->assertSchemaValid($xml);
    }

    public function testACorrectionValidatesAgainstTheEn16931Schema(): void
    {
        $xml = (new CiiInvoiceXmlBuilder())->build(
            En16931Invoice::fromSnapshot(self::snapshot(), 'INV-ORD-2026-0999'),
        );

        $this->assertSchemaValid($xml);
    }

    public function testADiscountedInvoiceValidatesAgainstTheEn16931Schema(): void
    {
        $xml = (new CiiInvoiceXmlBuilder())->build(En16931Invoice::fromSnapshot(self::snapshot([
            'discount' => 10.00,
            'total'    => 174.99,
        ])));

        $this->assertSchemaValid($xml);
    }
}
