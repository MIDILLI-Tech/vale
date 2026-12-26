<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\EInvoice;

use ValeApp\Application\Shop\EInvoice\En16931Invoice;

/** Renders an EN 16931 invoice as UN/CEFACT CII XML — the payload of ZUGFeRD/Factur-X. */
final class CiiInvoiceXmlBuilder
{
    private const NS_RSM       = 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100';
    private const NS_RAM       = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';
    private const NS_UDT       = 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100';
    private const GUIDELINE_ID = 'urn:cen.eu:en16931:2017';

    public function build(En16931Invoice $invoice): string
    {
        $currency = $invoice->currency;
        $xml      = [];

        $xml[] = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml[] = '<rsm:CrossIndustryInvoice xmlns:rsm="' . self::NS_RSM . '"'
            . ' xmlns:ram="' . self::NS_RAM . '"'
            . ' xmlns:udt="' . self::NS_UDT . '">';

        $xml[] = '<rsm:ExchangedDocumentContext>'
            . '<ram:GuidelineSpecifiedDocumentContextParameter><ram:ID>' . self::GUIDELINE_ID . '</ram:ID></ram:GuidelineSpecifiedDocumentContextParameter>'
            . '</rsm:ExchangedDocumentContext>';

        $xml[] = '<rsm:ExchangedDocument>'
            . '<ram:ID>' . self::esc($invoice->invoiceNumber) . '</ram:ID>'
            . '<ram:TypeCode>' . self::esc($invoice->invoiceTypeCode) . '</ram:TypeCode>'
            . '<ram:IssueDateTime><udt:DateTimeString format="102">' . self::date($invoice->issueDate) . '</udt:DateTimeString></ram:IssueDateTime>'
            . ($invoice->note !== '' ? '<ram:IncludedNote>' . self::optional('Content', $invoice->note) . '</ram:IncludedNote>' : '')
            . '</rsm:ExchangedDocument>';

        $xml[] = '<rsm:SupplyChainTradeTransaction>';

        foreach ($invoice->lines as $index => $line) {
            $xml[] = '<ram:IncludedSupplyChainTradeLineItem>'
                . '<ram:AssociatedDocumentLineDocument><ram:LineID>' . ($index + 1) . '</ram:LineID></ram:AssociatedDocumentLineDocument>'
                . '<ram:SpecifiedTradeProduct><ram:Name>' . self::esc($line['name']) . '</ram:Name></ram:SpecifiedTradeProduct>'
                . '<ram:SpecifiedLineTradeAgreement>'
                . '<ram:NetPriceProductTradePrice><ram:ChargeAmount>' . XmlText::unitPrice($line['unit_price']) . '</ram:ChargeAmount></ram:NetPriceProductTradePrice>'
                . '</ram:SpecifiedLineTradeAgreement>'
                . '<ram:SpecifiedLineTradeDelivery><ram:BilledQuantity unitCode="' . self::esc($line['unit_code']) . '">' . self::quantity($line['quantity']) . '</ram:BilledQuantity></ram:SpecifiedLineTradeDelivery>'
                . '<ram:SpecifiedLineTradeSettlement>'
                . self::categoryTax('ApplicableTradeTax', $line['vat_category'], $line['vat_rate'])
                . '<ram:SpecifiedTradeSettlementLineMonetarySummation><ram:LineTotalAmount>' . self::money($line['net_amount']) . '</ram:LineTotalAmount></ram:SpecifiedTradeSettlementLineMonetarySummation>'
                . '</ram:SpecifiedLineTradeSettlement>'
                . '</ram:IncludedSupplyChainTradeLineItem>';
        }

        $xml[] = '<ram:ApplicableHeaderTradeAgreement>'
            . '<ram:BuyerReference>' . self::esc($invoice->buyerReference) . '</ram:BuyerReference>'
            . self::party('SellerTradeParty', $invoice->seller, true)
            . self::party('BuyerTradeParty', $invoice->buyer, false)
            . ($invoice->orderReference !== null && $invoice->orderReference !== ''
                ? '<ram:BuyerOrderReferencedDocument><ram:IssuerAssignedID>' . self::esc($invoice->orderReference) . '</ram:IssuerAssignedID></ram:BuyerOrderReferencedDocument>'
                : '')
            . '</ram:ApplicableHeaderTradeAgreement>';

        $xml[] = '<ram:ApplicableHeaderTradeDelivery>'
            . ($invoice->deliverTo !== null
                ? '<ram:ShipToTradeParty>' . self::address($invoice->deliverTo) . '</ram:ShipToTradeParty>'
                : '')
            . ($invoice->deliveryDate !== null
                ? '<ram:ActualDeliverySupplyChainEvent><ram:OccurrenceDateTime><udt:DateTimeString format="102">'
                    . self::date($invoice->deliveryDate)
                    . '</udt:DateTimeString></ram:OccurrenceDateTime></ram:ActualDeliverySupplyChainEvent>'
                : '')
            . '</ram:ApplicableHeaderTradeDelivery>';

        $xml[] = '<ram:ApplicableHeaderTradeSettlement>'
            . '<ram:InvoiceCurrencyCode>' . self::esc($currency) . '</ram:InvoiceCurrencyCode>'
            . '<ram:SpecifiedTradeSettlementPaymentMeans>'
            . '<ram:TypeCode>' . self::esc($invoice->paymentMeansCode) . '</ram:TypeCode>'
            . ($invoice->paymentMeansCode === '30'
                ? '<ram:PayeePartyCreditorFinancialAccount><ram:IBANID>' . self::esc($invoice->seller['iban']) . '</ram:IBANID></ram:PayeePartyCreditorFinancialAccount>'
                : '')
            . '</ram:SpecifiedTradeSettlementPaymentMeans>';
        foreach ($invoice->taxSubtotals as $subtotal) {
            // BR-Z-10: a zero rated row must not state an exemption reason.
            $exempt = !in_array($subtotal['category'], ['S', 'Z'], true);
            $xml[]  = '<ram:ApplicableTradeTax>'
                . '<ram:CalculatedAmount>' . self::money($subtotal['tax_amount']) . '</ram:CalculatedAmount>'
                . '<ram:TypeCode>VAT</ram:TypeCode>'
                . ($exempt ? self::optional('ExemptionReason', $invoice->vatExemptionReason ?? '') : '')
                . '<ram:BasisAmount>' . self::money($subtotal['taxable_amount']) . '</ram:BasisAmount>'
                . '<ram:CategoryCode>' . self::esc($subtotal['category']) . '</ram:CategoryCode>'
                . ($exempt ? self::optional('ExemptionReasonCode', $invoice->vatExemptionCode ?? '') : '')
                . '<ram:RateApplicablePercent>' . self::percent($subtotal['rate']) . '</ram:RateApplicablePercent>'
                . '</ram:ApplicableTradeTax>';
        }
        foreach ($invoice->allowanceCharges as $entry) {
            $xml[] = '<ram:SpecifiedTradeAllowanceCharge>'
                . '<ram:ChargeIndicator><udt:Indicator>' . ($entry['is_charge'] ? 'true' : 'false') . '</udt:Indicator></ram:ChargeIndicator>'
                . '<ram:ActualAmount>' . self::money($entry['amount']) . '</ram:ActualAmount>'
                . '<ram:Reason>' . self::esc($entry['reason']) . '</ram:Reason>'
                . self::categoryTax('CategoryTradeTax', $entry['category'], $entry['rate'])
                . '</ram:SpecifiedTradeAllowanceCharge>';
        }
        if ($invoice->paymentTerms !== null) {
            $xml[] = '<ram:SpecifiedTradePaymentTerms>' . self::optional('Description', $invoice->paymentTerms) . '</ram:SpecifiedTradePaymentTerms>';
        }
        $xml[] = '<ram:SpecifiedTradeSettlementHeaderMonetarySummation>'
            . '<ram:LineTotalAmount>' . self::money($invoice->totals['line_total']) . '</ram:LineTotalAmount>'
            . '<ram:ChargeTotalAmount>' . self::money($invoice->totals['charge']) . '</ram:ChargeTotalAmount>'
            . '<ram:AllowanceTotalAmount>' . self::money($invoice->totals['allowance']) . '</ram:AllowanceTotalAmount>'
            . '<ram:TaxBasisTotalAmount>' . self::money($invoice->totals['tax_exclusive']) . '</ram:TaxBasisTotalAmount>'
            . '<ram:TaxTotalAmount currencyID="' . self::esc($currency) . '">' . self::money($invoice->totals['tax_total']) . '</ram:TaxTotalAmount>'
            . '<ram:GrandTotalAmount>' . self::money($invoice->totals['tax_inclusive']) . '</ram:GrandTotalAmount>'
            . ($invoice->totals['prepaid'] > 0
                ? '<ram:TotalPrepaidAmount>' . self::money($invoice->totals['prepaid']) . '</ram:TotalPrepaidAmount>'
                : '')
            . '<ram:DuePayableAmount>' . self::money($invoice->totals['payable']) . '</ram:DuePayableAmount>'
            . '</ram:SpecifiedTradeSettlementHeaderMonetarySummation>'
            . ($invoice->precedingInvoiceNumber !== null && $invoice->precedingInvoiceNumber !== ''
                ? '<ram:InvoiceReferencedDocument><ram:IssuerAssignedID>' . self::esc($invoice->precedingInvoiceNumber) . '</ram:IssuerAssignedID></ram:InvoiceReferencedDocument>'
                : '')
            . '</ram:ApplicableHeaderTradeSettlement>';

        $xml[] = '</rsm:SupplyChainTradeTransaction>';
        $xml[] = '</rsm:CrossIndustryInvoice>';

        return implode("\n", $xml);
    }

    /** @param array<string, string> $party */
    private static function party(string $element, array $party, bool $isSeller): string
    {
        $xml = '<ram:' . $element . '>';
        // BR-CO-26: a seller without a VAT ID needs another identifier (BT-29).
        if ($isSeller && $party['vat_id'] === '') {
            $xml .= self::optional('ID', $party['tax_id']);
        }
        $xml .= '<ram:Name>' . self::esc($party['name']) . '</ram:Name>';

        if ($isSeller && ($party['email'] !== '' || $party['phone'] !== '')) {
            $xml .= '<ram:DefinedTradeContact><ram:PersonName>' . self::esc($party['name']) . '</ram:PersonName>'
                . ($party['phone'] !== ''
                    ? '<ram:TelephoneUniversalCommunication><ram:CompleteNumber>' . self::esc($party['phone']) . '</ram:CompleteNumber></ram:TelephoneUniversalCommunication>'
                    : '')
                . ($party['email'] !== ''
                    ? '<ram:EmailURIUniversalCommunication><ram:URIID>' . self::esc($party['email']) . '</ram:URIID></ram:EmailURIUniversalCommunication>'
                    : '')
                . '</ram:DefinedTradeContact>';
        }

        $xml .= self::address($party);

        // CII sequences the party children: URIUniversalCommunication comes
        // before SpecifiedTaxRegistration, and the XSD rejects any other order.
        if ($party['email'] !== '') {
            $xml .= '<ram:URIUniversalCommunication><ram:URIID schemeID="EM">' . self::esc($party['email']) . '</ram:URIID></ram:URIUniversalCommunication>';
        }

        if ($party['vat_id'] !== '') {
            $xml .= '<ram:SpecifiedTaxRegistration><ram:ID schemeID="VA">' . self::esc($party['vat_id']) . '</ram:ID></ram:SpecifiedTaxRegistration>';
        } elseif ($isSeller && $party['tax_id'] !== '') {
            $xml .= '<ram:SpecifiedTaxRegistration><ram:ID schemeID="FC">' . self::esc($party['tax_id']) . '</ram:ID></ram:SpecifiedTaxRegistration>';
        }

        return $xml . '</ram:' . $element . '>';
    }

    /** @param array<string, string> $address */
    private static function address(array $address): string
    {
        return '<ram:PostalTradeAddress>'
            . self::optional('PostcodeCode', $address['postcode'])
            . self::optional('LineOne', $address['line1'])
            . self::optional('LineTwo', $address['line2'])
            . self::optional('CityName', $address['city'])
            . self::optional('CountryID', $address['country'])
            . '</ram:PostalTradeAddress>';
    }

    private static function categoryTax(string $element, string $category, float $rate): string
    {
        return '<ram:' . $element . '><ram:TypeCode>VAT</ram:TypeCode>'
            . '<ram:CategoryCode>' . self::esc($category) . '</ram:CategoryCode>'
            . '<ram:RateApplicablePercent>' . self::percent($rate) . '</ram:RateApplicablePercent>'
            . '</ram:' . $element . '>';
    }

    private static function optional(string $element, string $value): string
    {
        return $value === '' ? '' : '<ram:' . $element . '>' . self::esc($value) . '</ram:' . $element . '>';
    }

    private static function esc(string $value): string
    {
        return XmlText::escape($value);
    }

    private static function date(string $isoDate): string
    {
        return str_replace('-', '', substr($isoDate, 0, 10));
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
