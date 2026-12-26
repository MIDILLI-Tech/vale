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
    // XRechnung 3.0 moved its specification identifier from the 2.x
    // `xoev-de:kosit:standard` namespace to `xeinkauf.de:kosit`; the official
    // validator picks its rule set from this exact string.
    private const CUSTOMIZATION_ID = 'urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0';
    // Business process (BT-23), required by PEPPOL-EN16931-R001.
    private const PROFILE_ID = 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0';

    public function build(En16931Invoice $invoice): string
    {
        $currency = $invoice->currency;
        $xml      = [];

        $xml[] = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml[] = '<Invoice xmlns="' . self::NS_INVOICE . '"'
            . ' xmlns:cac="' . self::NS_CAC . '"'
            . ' xmlns:cbc="' . self::NS_CBC . '">';
        $xml[] = '<cbc:CustomizationID>' . self::CUSTOMIZATION_ID . '</cbc:CustomizationID>';
        $xml[] = '<cbc:ProfileID>' . self::PROFILE_ID . '</cbc:ProfileID>';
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

        $xml[] = self::party('AccountingSupplierParty', $invoice->seller, true);
        $xml[] = self::party('AccountingCustomerParty', $invoice->buyer, false);

        $delivery = self::optional('ActualDeliveryDate', $invoice->deliveryDate ?? '')
            . ($invoice->deliverTo !== null
                ? '<cac:DeliveryLocation>' . self::address('Address', $invoice->deliverTo) . '</cac:DeliveryLocation>'
                : '');
        if ($delivery !== '') {
            $xml[] = '<cac:Delivery>' . $delivery . '</cac:Delivery>';
        }
        // BR-DE-1: payment instructions are mandatory; BR-61 ties the account
        // identifier to the credit transfer code.
        $xml[] = '<cac:PaymentMeans>'
            . '<cbc:PaymentMeansCode>' . self::esc($invoice->paymentMeansCode) . '</cbc:PaymentMeansCode>'
            . ($invoice->paymentMeansCode === '30'
                ? '<cac:PayeeFinancialAccount><cbc:ID>' . self::esc($invoice->seller['iban']) . '</cbc:ID></cac:PayeeFinancialAccount>'
                : '')
            . '</cac:PaymentMeans>';
        if ($invoice->paymentTerms !== null) {
            $xml[] = '<cac:PaymentTerms><cbc:Note>' . self::esc($invoice->paymentTerms) . '</cbc:Note></cac:PaymentTerms>';
        }

        // BR-CO-11/12: the document level totals must equal the sum of the
        // individual allowances and charges, so each amount gets its entry.
        foreach ($invoice->allowanceCharges as $entry) {
            $xml[] = self::allowanceCharge($entry, $currency);
        }

        $xml[] = '<cac:TaxTotal>';
        $xml[] = '<cbc:TaxAmount currencyID="' . self::esc($currency) . '">' . self::money($invoice->totals['tax_total']) . '</cbc:TaxAmount>';
        foreach ($invoice->taxSubtotals as $subtotal) {
            $xml[] = '<cac:TaxSubtotal>'
                . '<cbc:TaxableAmount currencyID="' . self::esc($currency) . '">' . self::money($subtotal['taxable_amount']) . '</cbc:TaxableAmount>'
                . '<cbc:TaxAmount currencyID="' . self::esc($currency) . '">' . self::money($subtotal['tax_amount']) . '</cbc:TaxAmount>'
                . self::taxCategory(
                    'TaxCategory',
                    $subtotal['category'],
                    $subtotal['rate'],
                    // BR-Z-10: a zero rated row must not state an exemption reason.
                    in_array($subtotal['category'], ['S', 'Z'], true)
                        ? ''
                        : self::optional('TaxExemptionReasonCode', $invoice->vatExemptionCode ?? '')
                            . self::optional('TaxExemptionReason', $invoice->vatExemptionReason ?? ''),
                )
                . '</cac:TaxSubtotal>';
        }
        $xml[] = '</cac:TaxTotal>';

        $xml[] = '<cac:LegalMonetaryTotal>'
            . '<cbc:LineExtensionAmount currencyID="' . self::esc($currency) . '">' . self::money($invoice->totals['line_total']) . '</cbc:LineExtensionAmount>'
            . '<cbc:TaxExclusiveAmount currencyID="' . self::esc($currency) . '">' . self::money($invoice->totals['tax_exclusive']) . '</cbc:TaxExclusiveAmount>'
            . '<cbc:TaxInclusiveAmount currencyID="' . self::esc($currency) . '">' . self::money($invoice->totals['tax_inclusive']) . '</cbc:TaxInclusiveAmount>'
            // BR-CO-11/12 compare these totals with the sum of the individual
            // allowances and charges, so an absent block must stay absent.
            . ($invoice->totals['allowance'] > 0
                ? '<cbc:AllowanceTotalAmount currencyID="' . self::esc($currency) . '">' . self::money($invoice->totals['allowance']) . '</cbc:AllowanceTotalAmount>'
                : '')
            . ($invoice->totals['charge'] > 0
                ? '<cbc:ChargeTotalAmount currencyID="' . self::esc($currency) . '">' . self::money($invoice->totals['charge']) . '</cbc:ChargeTotalAmount>'
                : '')
            . ($invoice->totals['prepaid'] > 0
                ? '<cbc:PrepaidAmount currencyID="' . self::esc($currency) . '">' . self::money($invoice->totals['prepaid']) . '</cbc:PrepaidAmount>'
                : '')
            . '<cbc:PayableAmount currencyID="' . self::esc($currency) . '">' . self::money($invoice->totals['payable']) . '</cbc:PayableAmount>'
            . '</cac:LegalMonetaryTotal>';

        foreach ($invoice->lines as $index => $line) {
            $xml[] = '<cac:InvoiceLine>'
                . '<cbc:ID>' . ($index + 1) . '</cbc:ID>'
                . '<cbc:InvoicedQuantity unitCode="' . self::esc($line['unit_code']) . '">' . self::quantity($line['quantity']) . '</cbc:InvoicedQuantity>'
                . '<cbc:LineExtensionAmount currencyID="' . self::esc($currency) . '">' . self::money($line['net_amount']) . '</cbc:LineExtensionAmount>'
                . '<cac:Item><cbc:Name>' . self::esc($line['name']) . '</cbc:Name>'
                . self::taxCategory('ClassifiedTaxCategory', $line['vat_category'], $line['vat_rate'])
                . '</cac:Item>'
                . '<cac:Price><cbc:PriceAmount currencyID="' . self::esc($currency) . '">' . XmlText::unitPrice($line['unit_price']) . '</cbc:PriceAmount></cac:Price>'
                . '</cac:InvoiceLine>';
        }

        $xml[] = '</Invoice>';

        return implode("\n", $xml);
    }

    /** @param array<string, string> $party */
    private static function party(string $element, array $party, bool $isSeller): string
    {
        $xml = '<cac:' . $element . '><cac:Party>';

        // BT-34 / BT-49: XRechnung delivers the electronic address through the
        // party endpoint, and PEPPOL-EN16931-R010/R020 reject a document without it.
        if ($party['email'] !== '') {
            $xml .= '<cbc:EndpointID schemeID="EM">' . self::esc($party['email']) . '</cbc:EndpointID>';
        }

        // BR-CO-26: a seller without a VAT ID needs another identifier (BT-29).
        if ($isSeller && $party['vat_id'] === '' && $party['tax_id'] !== '') {
            $xml .= '<cac:PartyIdentification><cbc:ID>' . self::esc($party['tax_id']) . '</cbc:ID></cac:PartyIdentification>';
        }

        $xml .= '<cac:PartyName><cbc:Name>' . self::esc($party['name']) . '</cbc:Name></cac:PartyName>';
        $xml .= self::address('PostalAddress', $party);

        if ($party['vat_id'] !== '') {
            $xml .= '<cac:PartyTaxScheme><cbc:CompanyID>' . self::esc($party['vat_id']) . '</cbc:CompanyID>'
                . '<cac:TaxScheme><cbc:ID>VAT</cbc:ID></cac:TaxScheme></cac:PartyTaxScheme>';
        } elseif ($isSeller && $party['tax_id'] !== '') {
            // BT-32 is told apart from the VAT ID by its scheme; the VAT scheme
            // would demand a country prefix (BR-CO-09).
            $xml .= '<cac:PartyTaxScheme><cbc:CompanyID>' . self::esc($party['tax_id']) . '</cbc:CompanyID>'
                . '<cac:TaxScheme><cbc:ID>FC</cbc:ID></cac:TaxScheme></cac:PartyTaxScheme>';
        }

        $xml .= '<cac:PartyLegalEntity><cbc:RegistrationName>' . self::esc($party['name']) . '</cbc:RegistrationName></cac:PartyLegalEntity>';

        if ($party['email'] !== '' || $party['phone'] !== '') {
            $xml .= '<cac:Contact>'
                . self::optional('Name', $party['name'])
                . self::optional('Telephone', $party['phone'])
                . self::optional('ElectronicMail', $party['email'])
                . '</cac:Contact>';
        }

        return $xml . '</cac:Party></cac:' . $element . '>';
    }

    // UBL names the tax category differently in its two places: `TaxCategory`
    // inside TaxSubtotal and `ClassifiedTaxCategory` inside Item.
    private static function taxCategory(string $element, string $category, float $rate, string $exemption = ''): string
    {
        return '<cac:' . $element . '><cbc:ID>' . self::esc($category) . '</cbc:ID>'
            . '<cbc:Percent>' . self::percent($category === 'S' ? $rate : 0.0) . '</cbc:Percent>'
            . $exemption
            . '<cac:TaxScheme><cbc:ID>VAT</cbc:ID></cac:TaxScheme></cac:' . $element . '>';
    }

    /** @param array{is_charge:bool, amount:float, reason:string, rate:float, category:string} $entry */
    private static function allowanceCharge(array $entry, string $currency): string
    {
        return '<cac:AllowanceCharge>'
            . '<cbc:ChargeIndicator>' . ($entry['is_charge'] ? 'true' : 'false') . '</cbc:ChargeIndicator>'
            . '<cbc:AllowanceChargeReason>' . self::esc($entry['reason']) . '</cbc:AllowanceChargeReason>'
            . '<cbc:Amount currencyID="' . self::esc($currency) . '">' . self::money($entry['amount']) . '</cbc:Amount>'
            . self::taxCategory('TaxCategory', $entry['category'], $entry['rate'])
            . '</cac:AllowanceCharge>';
    }

    /** @param array<string, string> $address */
    private static function address(string $element, array $address): string
    {
        return '<cac:' . $element . '>'
            . self::optional('StreetName', $address['line1'])
            . self::optional('AdditionalStreetName', $address['line2'])
            . self::optional('CityName', $address['city'])
            . self::optional('PostalZone', $address['postcode'])
            . '<cac:Country><cbc:IdentificationCode>' . self::esc($address['country']) . '</cbc:IdentificationCode></cac:Country>'
            . '</cac:' . $element . '>';
    }

    // PEPPOL-EN16931-R008 rejects a document that carries empty elements.
    private static function optional(string $element, string $value): string
    {
        return $value === '' ? '' : '<cbc:' . $element . '>' . self::esc($value) . '</cbc:' . $element . '>';
    }

    private static function esc(string $value): string
    {
        return XmlText::escape($value);
    }

    private static function money(float $value): string
    {
        return number_format($value, 2, '.', '');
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
