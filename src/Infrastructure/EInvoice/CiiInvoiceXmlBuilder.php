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
            . '</rsm:ExchangedDocument>';

        $xml[] = '<rsm:SupplyChainTradeTransaction>';

        foreach ($invoice->lines as $index => $line) {
            $xml[] = '<ram:IncludedSupplyChainTradeLineItem>'
                . '<ram:AssociatedDocumentLineDocument><ram:LineID>' . ($index + 1) . '</ram:LineID></ram:AssociatedDocumentLineDocument>'
                . '<ram:SpecifiedTradeProduct><ram:Name>' . self::esc($line['name']) . '</ram:Name></ram:SpecifiedTradeProduct>'
                . '<ram:SpecifiedLineTradeAgreement>'
                . '<ram:NetPriceProductTradePrice><ram:ChargeAmount>' . self::money($line['unit_price'], 4) . '</ram:ChargeAmount></ram:NetPriceProductTradePrice>'
                . '</ram:SpecifiedLineTradeAgreement>'
                . '<ram:SpecifiedLineTradeDelivery><ram:BilledQuantity unitCode="' . self::esc($line['unit_code']) . '">' . self::quantity($line['quantity']) . '</ram:BilledQuantity></ram:SpecifiedLineTradeDelivery>'
                . '<ram:SpecifiedLineTradeSettlement>'
                . self::lineTax($line['vat_category'], $line['vat_rate'], $invoice->vatExemptionReason)
                . '<ram:SpecifiedTradeSettlementLineMonetarySummation><ram:LineTotalAmount>' . self::money($line['net_amount']) . '</ram:LineTotalAmount></ram:SpecifiedTradeSettlementLineMonetarySummation>'
                . '</ram:SpecifiedLineTradeSettlement>'
                . '</ram:IncludedSupplyChainTradeLineItem>';
        }

        $xml[] = '<ram:ApplicableHeaderTradeAgreement>'
            . '<ram:BuyerReference>' . self::esc($invoice->buyerReference) . '</ram:BuyerReference>'
            . self::party('SellerTradeParty', $invoice->seller)
            . self::party('BuyerTradeParty', $invoice->buyer)
            . ($invoice->orderReference !== null && $invoice->orderReference !== ''
                ? '<ram:BuyerOrderReferencedDocument><ram:IssuerAssignedID>' . self::esc($invoice->orderReference) . '</ram:IssuerAssignedID></ram:BuyerOrderReferencedDocument>'
                : '')
            . '</ram:ApplicableHeaderTradeAgreement>';

        $xml[] = '<ram:ApplicableHeaderTradeDelivery/>';

        $xml[] = '<ram:ApplicableHeaderTradeSettlement>'
            . '<ram:InvoiceCurrencyCode>' . self::esc($currency) . '</ram:InvoiceCurrencyCode>';
        foreach ($invoice->taxSubtotals as $subtotal) {
            $xml[] = '<ram:ApplicableTradeTax>'
                . '<ram:CalculatedAmount>' . self::money($subtotal['tax_amount']) . '</ram:CalculatedAmount>'
                . '<ram:TypeCode>VAT</ram:TypeCode>'
                . ($subtotal['category'] !== 'S' && $invoice->vatExemptionReason !== null
                    ? '<ram:ExemptionReason>' . self::esc($invoice->vatExemptionReason) . '</ram:ExemptionReason>'
                    : '')
                . '<ram:BasisAmount>' . self::money($subtotal['taxable_amount']) . '</ram:BasisAmount>'
                . '<ram:CategoryCode>' . self::esc($subtotal['category']) . '</ram:CategoryCode>'
                . '<ram:RateApplicablePercent>' . self::percent($subtotal['rate']) . '</ram:RateApplicablePercent>'
                . '</ram:ApplicableTradeTax>';
        }
        $xml[] = '<ram:SpecifiedTradeSettlementHeaderMonetarySummation>'
            . '<ram:LineTotalAmount>' . self::money($invoice->totals['line_total']) . '</ram:LineTotalAmount>'
            . '<ram:ChargeTotalAmount>' . self::money($invoice->totals['charge']) . '</ram:ChargeTotalAmount>'
            . '<ram:AllowanceTotalAmount>' . self::money($invoice->totals['allowance']) . '</ram:AllowanceTotalAmount>'
            . '<ram:TaxBasisTotalAmount>' . self::money($invoice->totals['tax_exclusive']) . '</ram:TaxBasisTotalAmount>'
            . '<ram:TaxTotalAmount currencyID="' . self::esc($currency) . '">' . self::money($invoice->totals['tax_total']) . '</ram:TaxTotalAmount>'
            . '<ram:GrandTotalAmount>' . self::money($invoice->totals['tax_inclusive']) . '</ram:GrandTotalAmount>'
            . '<ram:DuePayableAmount>' . self::money($invoice->totals['payable']) . '</ram:DuePayableAmount>'
            . '</ram:SpecifiedTradeSettlementHeaderMonetarySummation>'
            . '</ram:ApplicableHeaderTradeSettlement>';

        $xml[] = '</rsm:SupplyChainTradeTransaction>';
        $xml[] = '</rsm:CrossIndustryInvoice>';

        return implode("\n", $xml);
    }

    /** @param array<string, string> $party */
    private static function party(string $element, array $party): string
    {
        $xml  = '<ram:' . $element . '>'
            . '<ram:Name>' . self::esc($party['name']) . '</ram:Name>'
            . '<ram:PostalTradeAddress>'
            . '<ram:PostcodeCode>' . self::esc($party['postcode']) . '</ram:PostcodeCode>'
            . '<ram:LineOne>' . self::esc($party['line1']) . '</ram:LineOne>'
            . '<ram:LineTwo>' . self::esc($party['line2']) . '</ram:LineTwo>'
            . '<ram:CityName>' . self::esc($party['city']) . '</ram:CityName>'
            . '<ram:CountryID>' . self::esc($party['country']) . '</ram:CountryID>'
            . '</ram:PostalTradeAddress>';

        // CII sequences the party children: URIUniversalCommunication comes
        // before SpecifiedTaxRegistration, and the XSD rejects any other order.
        if ($party['email'] !== '') {
            $xml .= '<ram:URIUniversalCommunication><ram:URIID schemeID="EM">' . self::esc($party['email']) . '</ram:URIID></ram:URIUniversalCommunication>';
        }

        if ($party['vat_id'] !== '') {
            $xml .= '<ram:SpecifiedTaxRegistration><ram:ID schemeID="VA">' . self::esc($party['vat_id']) . '</ram:ID></ram:SpecifiedTaxRegistration>';
        } elseif ($party['tax_id'] !== '') {
            $xml .= '<ram:SpecifiedTaxRegistration><ram:ID schemeID="FC">' . self::esc($party['tax_id']) . '</ram:ID></ram:SpecifiedTaxRegistration>';
        }

        return $xml . '</ram:' . $element . '>';
    }

    private static function lineTax(string $category, float $rate, ?string $exemptionReason): string
    {
        $xml = '<ram:ApplicableTradeTax><ram:TypeCode>VAT</ram:TypeCode>';
        if ($category !== 'S' && $exemptionReason !== null && $exemptionReason !== '') {
            $xml .= '<ram:ExemptionReason>' . self::esc($exemptionReason) . '</ram:ExemptionReason>';
        }

        return $xml
            . '<ram:CategoryCode>' . self::esc($category) . '</ram:CategoryCode>'
            . '<ram:RateApplicablePercent>' . self::percent($rate) . '</ram:RateApplicablePercent>'
            . '</ram:ApplicableTradeTax>';
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function date(string $isoDate): string
    {
        return str_replace('-', '', substr($isoDate, 0, 10));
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
