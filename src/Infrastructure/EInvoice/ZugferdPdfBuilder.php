<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\EInvoice;

use horstoeko\zugferd\ZugferdDocumentPdfMerger;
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
        $pdfBuilder = new ZugferdDocumentPdfMerger((new CiiInvoiceXmlBuilder())->build($invoice), $pdfData);
        $pdfBuilder->generateDocument();

        return $pdfBuilder->downloadString();
    }
}
