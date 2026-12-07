<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\EInvoice;

use ValeApp\Application\Shop\EInvoice\En16931Invoice;

/** Renders an EN 16931 invoice as UBL 2.1 XML, the carrier format of XRechnung. */
final class UblInvoiceXmlBuilder
{
    private const NS_INVOICE       = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';
    private const NS_CAC           = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';
    private const NS_CBC           = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';
    private const CUSTOMIZATION_ID = 'urn:cen.eu:en16931:2017#compliant#urn:xoev-de:kosit:standard:xrechnung_3.0';

    public function build(En16931Invoice $invoice): string
    {
        $currency = $invoice->currency;
        $xml      = [];

        $xml[] = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml[] = '<Invoice xmlns="' . self::NS_INVOICE . '"'
            . ' xmlns:cac="' . self::NS_CAC . '"'
            . ' xmlns:cbc="' . self::NS_CBC . '">';
        $xml[] = '<cbc:CustomizationID>' . self::CUSTOMIZATION_ID . '</cbc:CustomizationID>';
        $xml[] = '<cbc:ID>' . self::esc($invoice->invoiceNumber) . '</cbc:ID>';
        $xml[] = '<cbc:IssueDate>' . self::esc($invoice->issueDate) . '</cbc:IssueDate>';

        if ($invoice->dueDate !== null && $invoice->dueDate !== '') {
            $xml[] = '<cbc:DueDate>' . self::esc($invoice->dueDate) . '</cbc:DueDate>';
        }

        $xml[] = '<cbc:InvoiceTypeCode>' . self::esc($invoice->invoiceTypeCode) . '</cbc:InvoiceTypeCode>';

        if ($invoice->note !== '') {
            $xml[] = '<cbc:Note>' . self::esc($invoice->note) . '</cbc:Note>';
        }

        $xml[] = '<cbc:DocumentCurrencyCode>' . self::esc($currency) . '</cbc:DocumentCurrencyCode>';
        $xml[] = '<cbc:BuyerReference>' . self::esc($invoice->buyerReference) . '</cbc:BuyerReference>';

        if ($invoice->orderReference !== null && $invoice->orderReference !== '') {
            $xml[] = '<cac:OrderReference><cbc:ID>' . self::esc($invoice->orderReference) . '</cbc:ID></cac:OrderReference>';
        }

        if ($invoice->precedingInvoiceNumber !== null && $invoice->precedingInvoiceNumber !== '') {
            $xml[] = '<cac:BillingReference><cac:InvoiceDocumentReference>'
                . '<cbc:ID>' . self::esc($invoice->precedingInvoiceNumber) . '</cbc:ID>'
                . '</cac:InvoiceDocumentReference></cac:BillingReference>';
        }

        $xml[] = self::party('AccountingSupplierParty', $invoice->seller);
        $xml[] = self::party('AccountingCustomerParty', $invoice->buyer);
        $xml[] = '<cac:PaymentMeans><cbc:PaymentMeansCode>30</cbc:PaymentMeansCode></cac:PaymentMeans>';

        $xml[] = '<cac:TaxTotal>';
        $xml[] = '<cbc:TaxAmount currencyID="' . self::esc($currency) . '">' . self::money($invoice->totals['tax_total']) . '</cbc:TaxAmount>';
        foreach ($invoice->taxSubtotals as $subtotal) {
            $xml[] = '<cac:TaxSubtotal>'
                . '<cbc:TaxableAmount currencyID="' . self::esc($currency) . '">' . self::money($subtotal['taxable_amount']) . '</cbc:TaxableAmount>'
                . '<cbc:TaxAmount currencyID="' . self::esc($currency) . '">' . self::money($subtotal['tax_amount']) . '</cbc:TaxAmount>'
                . self::taxCategory($subtotal['category'], $subtotal['rate'], $invoice->vatExemptionReason)
                . '</cac:TaxSubtotal>';
        }
        $xml[] = '</cac:TaxTotal>';

        $xml[] = '<cac:LegalMonetaryTotal>'
            . '<cbc:LineExtensionAmount currencyID="' . self::esc($currency) . '">' . self::money($invoice->totals['line_total']) . '</cbc:LineExtensionAmount>'
            . '<cbc:TaxExclusiveAmount currencyID="' . self::esc($currency) . '">' . self::money($invoice->totals['tax_exclusive']) . '</cbc:TaxExclusiveAmount>'
            . '<cbc:TaxInclusiveAmount currencyID="' . self::esc($currency) . '">' . self::money($invoice->totals['tax_inclusive']) . '</cbc:TaxInclusiveAmount>'
            . '<cbc:AllowanceTotalAmount currencyID="' . self::esc($currency) . '">' . self::money($invoice->totals['allowance']) . '</cbc:AllowanceTotalAmount>'
            . '<cbc:ChargeTotalAmount currencyID="' . self::esc($currency) . '">' . self::money($invoice->totals['charge']) . '</cbc:ChargeTotalAmount>'
            . '<cbc:PayableAmount currencyID="' . self::esc($currency) . '">' . self::money($invoice->totals['payable']) . '</cbc:PayableAmount>'
            . '</cac:LegalMonetaryTotal>';

        foreach ($invoice->lines as $index => $line) {
            $xml[] = '<cac:InvoiceLine>'
                . '<cbc:ID>' . ($index + 1) . '</cbc:ID>'
                . '<cbc:InvoicedQuantity unitCode="' . self::esc($line['unit_code']) . '">' . self::quantity($line['quantity']) . '</cbc:InvoicedQuantity>'
                . '<cbc:LineExtensionAmount currencyID="' . self::esc($currency) . '">' . self::money($line['net_amount']) . '</cbc:LineExtensionAmount>'
                . '<cac:Item><cbc:Name>' . self::esc($line['name']) . '</cbc:Name>'
                . self::taxCategory($line['vat_category'], $line['vat_rate'], $invoice->vatExemptionReason)
                . '</cac:Item>'
                . '<cac:Price><cbc:PriceAmount currencyID="' . self::esc($currency) . '">' . self::money($line['unit_price'], 4) . '</cbc:PriceAmount></cac:Price>'
                . '</cac:InvoiceLine>';
        }

        $xml[] = '</Invoice>';

        return implode("\n", $xml);
    }

    /** @param array<string, string> $party */
    private static function party(string $element, array $party): string
    {
        $xml   = '<cac:' . $element . '><cac:Party>';
        $xml  .= '<cac:PartyName><cbc:Name>' . self::esc($party['name']) . '</cbc:Name></cac:PartyName>';
        $xml  .= '<cac:PostalAddress>'
            . '<cbc:StreetName>' . self::esc($party['line1']) . '</cbc:StreetName>'
            . '<cbc:AdditionalStreetName>' . self::esc($party['line2']) . '</cbc:AdditionalStreetName>'
            . '<cbc:CityName>' . self::esc($party['city']) . '</cbc:CityName>'
            . '<cbc:PostalZone>' . self::esc($party['postcode']) . '</cbc:PostalZone>'
            . '<cac:Country><cbc:IdentificationCode>' . self::esc($party['country']) . '</cbc:IdentificationCode></cac:Country>'
            . '</cac:PostalAddress>';

        if ($party['vat_id'] !== '') {
            $xml .= '<cac:PartyTaxScheme><cbc:CompanyID>' . self::esc($party['vat_id']) . '</cbc:CompanyID>'
                . '<cac:TaxScheme><cbc:ID>VAT</cbc:ID></cac:TaxScheme></cac:PartyTaxScheme>';
        } elseif ($party['tax_id'] !== '') {
            $xml .= '<cac:PartyTaxScheme><cbc:CompanyID>' . self::esc($party['tax_id']) . '</cbc:CompanyID>'
                . '<cac:TaxScheme><cbc:ID>VAT</cbc:ID></cac:TaxScheme></cac:PartyTaxScheme>';
        }

        $xml .= '<cac:PartyLegalEntity><cbc:RegistrationName>' . self::esc($party['name']) . '</cbc:RegistrationName></cac:PartyLegalEntity>';

        if ($party['email'] !== '' || $party['phone'] !== '') {
            $xml .= '<cac:Contact>'
                . '<cbc:Name>' . self::esc($party['name']) . '</cbc:Name>'
                . '<cbc:Telephone>' . self::esc($party['phone']) . '</cbc:Telephone>'
                . '<cbc:ElectronicMail>' . self::esc($party['email']) . '</cbc:ElectronicMail>'
                . '</cac:Contact>';
        }

        return $xml . '</cac:Party></cac:' . $element . '>';
    }

    private static function taxCategory(string $category, float $rate, ?string $exemptionReason): string
    {
        $xml  = '<cac:ClassifiedTaxCategory><cbc:ID>' . self::esc($category) . '</cbc:ID>';
        if ($category === 'S') {
            $xml .= '<cbc:Percent>' . self::percent($rate) . '</cbc:Percent>';
        }
        if ($category !== 'S' && $exemptionReason !== null && $exemptionReason !== '') {
            $xml .= '<cbc:TaxExemptionReason>' . self::esc($exemptionReason) . '</cbc:TaxExemptionReason>';
        }

        return $xml . '<cac:TaxScheme><cbc:ID>VAT</cbc:ID></cac:TaxScheme></cac:ClassifiedTaxCategory>';
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function money(float $value, int $decimals = 2): string
    {
        return number_format($value, $decimals, '.', '');
    }

    private static function quantity(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.') ?: '0';
    }

    private static function percent(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
