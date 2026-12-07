<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\EInvoice;

use horstoeko\zugferd\ZugferdDocumentBuilder;
use horstoeko\zugferd\ZugferdDocumentPdfBuilder;
use horstoeko\zugferd\ZugferdProfiles;
use ValeApp\Application\Shop\EInvoice\En16931Invoice;

/**
 * Wraps the rendered invoice PDF into a ZUGFeRD/Factur-X PDF/A-3 with the CII
 * XML attached, so one file is both readable for humans and machine-readable
 * for the buyer's accounting system.
 */
final class ZugferdPdfBuilder
{
    public function build(En16931Invoice $invoice, string $pdfData): string
    {
        $document = ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_EN16931);

        $document->setDocumentInformation(
            $invoice->invoiceNumber,
            $invoice->invoiceTypeCode,
            new \DateTimeImmutable($invoice->issueDate),
            $invoice->currency,
        );
        $document->setDocumentBuyerReference($invoice->buyerReference);

        $document->setDocumentSeller($invoice->seller['name']);
        $document->setDocumentSellerAddress(
            self::nullable($invoice->seller['line1']),
            self::nullable($invoice->seller['line2']),
            null,
            self::nullable($invoice->seller['postcode']),
            self::nullable($invoice->seller['city']),
            self::nullable($invoice->seller['country']),
        );
        if ($invoice->seller['vat_id'] !== '') {
            $document->addDocumentSellerVATRegistrationNumber($invoice->seller['vat_id']);
        } elseif ($invoice->seller['tax_id'] !== '') {
            $document->addDocumentSellerTaxNumber($invoice->seller['tax_id']);
        }

        $document->setDocumentBuyer($invoice->buyer['name']);
        $document->setDocumentBuyerAddress(
            self::nullable($invoice->buyer['line1']),
            self::nullable($invoice->buyer['line2']),
            null,
            self::nullable($invoice->buyer['postcode']),
            self::nullable($invoice->buyer['city']),
            self::nullable($invoice->buyer['country']),
        );
        if ($invoice->buyer['vat_id'] !== '') {
            $document->addDocumentBuyerVATRegistrationNumber($invoice->buyer['vat_id']);
        } elseif ($invoice->buyer['tax_id'] !== '') {
            $document->addDocumentBuyerTaxNumber($invoice->buyer['tax_id']);
        }

        if ($invoice->precedingInvoiceNumber !== null && $invoice->precedingInvoiceNumber !== '') {
            $document->addDocumentInvoiceReferencedDocument($invoice->precedingInvoiceNumber);
        }

        foreach ($invoice->lines as $index => $line) {
            $document->addNewPosition((string) ($index + 1));
            $document->setDocumentPositionProductDetails($line['name']);
            $document->setDocumentPositionNetPrice($line['unit_price']);
            $document->setDocumentPositionQuantity($line['quantity'], $line['unit_code']);
            $document->addDocumentPositionTax(
                $line['vat_category'],
                'VAT',
                $line['vat_rate'],
                $line['tax_amount'],
                $line['vat_category'] === 'S' ? null : $invoice->vatExemptionReason,
            );
            $document->setDocumentPositionLineSummation($line['net_amount']);
        }

        foreach ($invoice->taxSubtotals as $subtotal) {
            $document->addDocumentTax(
                $subtotal['category'],
                'VAT',
                $subtotal['taxable_amount'],
                $subtotal['tax_amount'],
                $subtotal['rate'],
                $subtotal['category'] === 'S' ? null : $invoice->vatExemptionReason,
            );
        }

        $document->setDocumentSummation(
            $invoice->totals['tax_inclusive'],
            $invoice->totals['payable'],
            $invoice->totals['line_total'],
            $invoice->totals['charge'],
            $invoice->totals['allowance'],
            $invoice->totals['tax_exclusive'],
            $invoice->totals['tax_total'],
        );

        $pdfBuilder = new ZugferdDocumentPdfBuilder($document, $pdfData);
        $pdfBuilder->generateDocument();

        return $pdfBuilder->downloadString();
    }

    private static function nullable(string $value): ?string
    {
        return $value !== '' ? $value : null;
    }
}
