<?php

declare(strict_types=1);

namespace ValeApp\Application\Shop\EInvoice;

use ValeApp\Application\Shop\InvoiceVatBreakdown;

/**
 * EN 16931 semantic model built from a frozen invoice snapshot.
 *
 * Money is handled VAT-inclusive at the source (Vale stores gross prices), so
 * every amount here is derived back to net and the totals keep the shop's
 * invariant: ``tax_exclusive + tax_total === tax_inclusive``. The same holds per
 * VAT rate: lines + charges - allowances is the taxable amount of that rate.
 */
final class En16931Invoice
{
    public const TYPE_INVOICE   = '380';
    public const TYPE_CORRECTED = '384';

    /** @var list<string> */
    private const EU_COUNTRIES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU',
        'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
    ];

    /**
     * @param array<string, string> $seller
     * @param array<string, string> $buyer
     * @param list<array{name:string, description:string, quantity:float, unit_code:string, unit_price:float, net_amount:float, vat_rate:float, vat_category:string, tax_amount:float}> $lines
     * @param list<array{rate:float, category:string, taxable_amount:float, tax_amount:float}> $taxSubtotals
     * @param list<array{is_charge:bool, amount:float, reason:string, rate:float, category:string}> $allowanceCharges
     * @param array{line_total:float, charge:float, allowance:float, tax_exclusive:float, tax_total:float, tax_inclusive:float, prepaid:float, payable:float} $totals
     * @param array{line1:string, line2:string, postcode:string, city:string, country:string}|null $deliverTo
     */
    private function __construct(
        public readonly string $invoiceNumber,
        public readonly string $issueDate,
        public readonly ?string $dueDate,
        public readonly ?string $deliveryDate,
        public readonly string $currency,
        public readonly string $buyerReference,
        public readonly ?string $orderReference,
        public readonly ?string $precedingInvoiceNumber,
        public readonly string $invoiceTypeCode,
        public readonly array $seller,
        public readonly array $buyer,
        public readonly array $lines,
        public readonly array $taxSubtotals,
        public readonly array $allowanceCharges,
        public readonly array $totals,
        public readonly string $vatCategory,
        public readonly ?string $vatExemptionReason,
        public readonly bool $reverseCharge,
        public readonly string $note,
        public readonly ?string $vatExemptionCode,
        public readonly string $paymentMeansCode,
        public readonly ?string $paymentTerms,
        public readonly ?array $deliverTo,
    ) {
    }

    /**
     * @param array<string, mixed> $snapshot The frozen invoice snapshot from the order.
     */
    public static function fromSnapshot(array $snapshot, ?string $precedingInvoiceNumber = null): self
    {
        $currency      = strtoupper((string) ($snapshot['currency'] ?? 'EUR')) ?: 'EUR';
        $billing       = is_array($snapshot['billing'] ?? null) ? $snapshot['billing'] : [];
        $shop          = is_array($snapshot['shop'] ?? null) ? $snapshot['shop'] : [];
        $items         = is_array($snapshot['items'] ?? null) ? array_values($snapshot['items']) : [];
        $regime        = (string) ($snapshot['tax_regime'] ?? 'normal_vat');
        $reverseCharge = (bool) ($snapshot['reverse_charge'] ?? false);
        $zeroReason    = trim((string) ($snapshot['tax_zero_reason'] ?? ''));
        // A reverse-charge document states no VAT anywhere (BR-AE-05/09).
        $fallbackRate = $reverseCharge ? 0.0 : (float) ($snapshot['tax_rate'] ?? 0);
        $taxTotal     = $reverseCharge ? 0.0 : round((float) ($snapshot['tax'] ?? 0), 2);
        $grand        = round((float) ($snapshot['total'] ?? 0), 2);
        $shipping     = round((float) ($snapshot['shipping'] ?? 0), 2);
        $discount     = round(max(0.0, (float) ($snapshot['discount'] ?? 0)), 2);
        $items        = array_values(array_filter($items, 'is_array'));
        if ($reverseCharge) {
            $items = array_map(
                static fn (array $item): array => ['tax_rate' => 0.0, 'tax_amount' => 0.0] + $item,
                $items,
            );
        }

        $category        = self::resolveCategory($regime, $reverseCharge, $zeroReason, $fallbackRate);
        $zeroCategory    = $category === 'S' ? 'Z' : $category;
        $exemptionReason = $category !== 'S'
            ? ($zeroReason !== '' && $category !== 'AE' ? $zeroReason : self::defaultExemptionReason($category))
            : null;

        $lines        = self::buildLines(
            $items,
            InvoiceVatBreakdown::resolveRates($items, $shipping, $taxTotal, $fallbackRate),
            $discount > 0.0,
            $zeroCategory,
        );
        $shippingTax  = $shipping > 0.0
            ? InvoiceVatBreakdown::shippingShare($items, $shipping, $discount, $taxTotal, $fallbackRate)
            : null;
        $usedRates    = array_column($lines, 'vat_rate');
        if ($shippingTax !== null) {
            $usedRates[] = $shippingTax[0];
        }

        $breakdown = self::usableBreakdown($snapshot['vat_breakdown'] ?? null, $usedRates, $taxTotal, $grand)
            ?? InvoiceVatBreakdown::fromAmounts($items, $shipping, $discount, $taxTotal, $fallbackRate);
        $subtotals = self::buildTaxSubtotals($breakdown, $zeroCategory, round($grand - $taxTotal, 2));
        $charges   = self::reconcile(
            $lines,
            $subtotals,
            $shippingTax === null ? null : [$shippingTax[0], round($shipping - $shippingTax[1], 2)],
            $discount > 0.0,
        );

        $lineNet   = round(array_sum(array_column($lines, 'net_amount')), 2);
        $charge    = 0.0;
        $allowance = 0.0;
        foreach ($charges as $entry) {
            if ($entry['is_charge']) {
                $charge = round($charge + $entry['amount'], 2);
            } else {
                $allowance = round($allowance + $entry['amount'], 2);
            }
        }

        $paid   = trim((string) ($snapshot['paid_at'] ?? '')) !== '';
        $seller = self::partyFrom($shop, 'seller');
        $buyer  = self::partyFrom($billing, 'buyer');

        $invoiceNumber = (string) ($snapshot['invoice_number'] ?? '');
        $issuedAt      = (string) ($snapshot['issued_at'] ?? '');
        $issueDate     = $issuedAt !== '' ? substr($issuedAt, 0, 10) : (new \DateTimeImmutable())->format('Y-m-d');
        $orderNumber   = (string) ($snapshot['order_number'] ?? '');

        return new self(
            $invoiceNumber,
            $issueDate,
            null,
            // BT-72: XRechnung asks for a delivery date on every invoice. The
            // order's delivery stamp is authoritative; a not-yet-shipped order
            // falls back to the issue date rather than emitting nothing.
            self::datePart($snapshot['delivery_date'] ?? $snapshot['delivered_at'] ?? null) ?? $issueDate,
            $currency,
            $orderNumber,
            $orderNumber !== '' ? $orderNumber : null,
            $precedingInvoiceNumber,
            $precedingInvoiceNumber === null ? self::TYPE_INVOICE : self::TYPE_CORRECTED,
            $seller,
            $buyer,
            $lines,
            $subtotals,
            $charges,
            [
                'line_total'    => $lineNet,
                'charge'        => $charge,
                'allowance'     => $allowance,
                'tax_exclusive' => round($grand - $taxTotal, 2),
                'tax_total'     => $taxTotal,
                'tax_inclusive' => $grand,
                'prepaid'       => $paid ? $grand : 0.0,
                'payable'       => $paid ? 0.0 : $grand,
            ],
            $category,
            $exemptionReason,
            $reverseCharge,
            $precedingInvoiceNumber === null
                ? ''
                : sprintf('Corrects invoice %s', $precedingInvoiceNumber),
            match ($category) {
                'AE'    => 'VATEX-EU-AE',
                'K'     => 'VATEX-EU-IC',
                'G'     => 'VATEX-EU-G',
                default => null,
            },
            self::paymentMeansCode((string) ($snapshot['payment_method'] ?? ''), $seller['iban']),
            // BR-CO-25: an amount due needs a due date or payment terms.
            !$paid && $grand > 0.0 ? 'Payable immediately without deduction.' : null,
            self::deliverTo($snapshot['shipping_to'] ?? null, $buyer, $category),
        );
    }

    private static function datePart(mixed $value): ?string
    {
        $date = substr(trim((string) $value), 0, 10);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null;
    }

    /** True when both parties are established in the EU and in different countries. */
    public function isCrossBorderEu(): bool
    {
        $seller = strtoupper($this->seller['country'] ?? '');
        $buyer  = strtoupper($this->buyer['country'] ?? '');

        return $seller !== ''
            && $buyer  !== ''
            && $seller !== $buyer
            && in_array($seller, self::EU_COUNTRIES, true)
            && in_array($buyer, self::EU_COUNTRIES, true);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param list<float> $rates
     * @return list<array{name:string, description:string, quantity:float, unit_code:string, unit_price:float, net_amount:float, vat_rate:float, vat_category:string, tax_amount:float}>
     */
    private static function buildLines(array $items, array $rates, bool $discounted, string $zeroCategory): array
    {
        $lines = [];

        foreach ($items as $index => $item) {
            $quantity = (float) ($item['quantity'] ?? $item['qty'] ?? 1);
            if ($quantity <= 0) {
                $quantity = 1.0;
            }

            $gross  = InvoiceVatBreakdown::lineGross($item);
            $rate   = $rates[$index];
            $tax    = InvoiceVatBreakdown::includedTax($gross, $rate);
            $stored = isset($item['tax_amount']) ? round((float) $item['tax_amount'], 2) : null;
            // Stored VAT is reduced by the line's discount share, while the line
            // itself is stated before the document level allowance.
            if ($stored !== null) {
                $tax = $discounted ? max($tax, $stored) : $stored;
            }
            $net = round($gross - $tax, 2);

            $lines[] = [
                'name'         => trim((string) ($item['name'] ?? '')) ?: 'Item',
                'description'  => trim((string) ($item['sku'] ?? '')),
                'quantity'     => $quantity,
                'unit_code'    => 'C62',
                'unit_price'   => round($net / $quantity, 8),
                'net_amount'   => $net,
                'vat_rate'     => $rate,
                'vat_category' => $rate > 0 ? 'S' : $zeroCategory,
                'tax_amount'   => $tax,
            ];
        }

        return $lines;
    }

    /**
     * The frozen breakdown, unless it cannot carry the document: snapshots issued
     * by older versions ignored discounts and untaxed lines.
     *
     * @param list<float> $usedRates
     * @return list<array{rate: float, net: float, tax: float}>|null
     */
    private static function usableBreakdown(mixed $breakdown, array $usedRates, float $taxTotal, float $grand): ?array
    {
        if (!is_array($breakdown) || $breakdown === []) {
            return null;
        }

        $rows  = [];
        $rates = [];
        foreach ($breakdown as $row) {
            if (!is_array($row)) {
                return null;
            }
            $rate    = (float) ($row['rate'] ?? 0);
            $rates[] = self::rateKey($rate);
            $rows[]  = [
                'rate' => $rate,
                'net'  => round((float) ($row['net'] ?? 0), 2),
                'tax'  => round((float) ($row['tax'] ?? 0), 2),
            ];
        }

        $tax   = array_sum(array_column($rows, 'tax'));
        $gross = $tax + array_sum(array_column($rows, 'net'));

        return abs($tax - $taxTotal) < 0.005
            && abs($gross - $grand)  < 0.005
            && array_diff(array_map(self::rateKey(...), $usedRates), $rates) === []
            ? $rows
            : null;
    }

    /**
     * @param list<array{rate: float, net: float, tax: float}> $breakdown
     * @return list<array{rate:float, category:string, taxable_amount:float, tax_amount:float}>
     */
    private static function buildTaxSubtotals(array $breakdown, string $zeroCategory, float $taxExclusive): array
    {
        $rows    = [];
        $largest = 0;
        foreach ($breakdown as $index => $row) {
            $rows[] = [
                'rate'           => $row['rate'],
                'category'       => $row['rate'] > 0 ? 'S' : $zeroCategory,
                'taxable_amount' => $row['net'],
                'tax_amount'     => $row['tax'],
            ];
            if ($row['net'] > $rows[$largest]['taxable_amount']) {
                $largest = $index;
            }
        }

        if ($rows === []) {
            return [['rate' => 0.0, 'category' => $zeroCategory, 'taxable_amount' => $taxExclusive, 'tax_amount' => 0.0]];
        }

        $rows[$largest]['taxable_amount'] = round(
            $rows[$largest]['taxable_amount'] + $taxExclusive - array_sum(array_column($rows, 'taxable_amount')),
            2,
        );

        return $rows;
    }

    /**
     * Derives the document level allowances and charges so that every VAT rate
     * adds up on its own: lines + charges - allowances = taxable amount.
     *
     * @param list<array{name:string, description:string, quantity:float, unit_code:string, unit_price:float, net_amount:float, vat_rate:float, vat_category:string, tax_amount:float}> $lines
     * @param list<array{rate:float, category:string, taxable_amount:float, tax_amount:float}> $subtotals
     * @param array{0: float, 1: float}|null $shipping rate, net amount
     * @return list<array{is_charge:bool, amount:float, reason:string, rate:float, category:string}>
     */
    private static function reconcile(array &$lines, array $subtotals, ?array $shipping, bool $discounted): array
    {
        $entries = [];

        foreach ($subtotals as $subtotal) {
            $key         = self::rateKey($subtotal['rate']);
            $largest     = null;
            $lineNet     = 0.0;
            $shippingNet = $shipping !== null && self::rateKey($shipping[0]) === $key ? $shipping[1] : 0.0;
            foreach ($lines as $index => $line) {
                if (self::rateKey($line['vat_rate']) !== $key) {
                    continue;
                }
                $lineNet += $line['net_amount'];
                if ($largest === null || $line['net_amount'] > $lines[$largest]['net_amount']) {
                    $largest = $index;
                }
            }

            $excess = round($lineNet + $shippingNet - $subtotal['taxable_amount'], 2);
            if (abs($excess) >= 0.005 && abs($excess) <= 0.05 && ($excess < 0.0 || !$discounted)) {
                // Rounding cents are no discount: the largest amount carries them.
                if ($largest !== null) {
                    $net                           = round($lines[$largest]['net_amount'] - $excess, 2);
                    $lines[$largest]['net_amount'] = $net;
                    $lines[$largest]['unit_price'] = round($net / $lines[$largest]['quantity'], 8);
                } else {
                    $shippingNet = round($shippingNet - $excess, 2);
                }
                $excess = 0.0;
            }

            $tax = ['rate' => $subtotal['rate'], 'category' => $subtotal['category']];
            if ($excess >= 0.005) {
                $entries[] = ['is_charge' => false, 'amount' => $excess, 'reason' => 'Discount'] + $tax;
            }
            if ($shippingNet >= 0.005) {
                $entries[] = ['is_charge' => true, 'amount' => $shippingNet, 'reason' => 'Shipping'] + $tax;
            }
            if ($excess <= -0.005) {
                $entries[] = ['is_charge' => true, 'amount' => -$excess, 'reason' => 'Surcharge'] + $tax;
            }
        }

        return $entries;
    }

    private static function rateKey(float $rate): string
    {
        return number_format($rate, 2, '.', '');
    }

    /** UNTDID 4461; BR-61 forbids a credit transfer code without an account. */
    private static function paymentMeansCode(string $method, string $iban): string
    {
        return match (true) {
            in_array($method, ['stripe', 'paypal', 'mollie', 'twocheckout', 'checkoutcom'], true) => '68',
            $iban !== '' && in_array($method, ['', 'banktransfer', 'bank_transfer'], true)        => '30',
            default                                                                               => '1',
        };
    }

    /**
     * BR-DE-10/11 want city and postcode with a delivery address, BR-IC-12 wants
     * the country of every intra-community supply.
     *
     * @param array<string, string> $buyer
     * @return array{line1:string, line2:string, postcode:string, city:string, country:string}|null
     */
    private static function deliverTo(mixed $shippingAddress, array $buyer, string $category): ?array
    {
        $address = self::partyFrom(is_array($shippingAddress) ? $shippingAddress : [], 'buyer');
        if ($address['country'] === '' || $address['city'] === '' || $address['postcode'] === '') {
            if ($category !== 'K') {
                return null;
            }
            $address = $buyer;
        }

        return array_intersect_key($address, array_flip(['line1', 'line2', 'postcode', 'city', 'country']));
    }

    /** @param array<string, mixed> $party */
    private static function partyFrom(array $party, string $role): array
    {
        $name = trim((string) ($party['company_name'] ?? ''));
        if ($name === '' && $role === 'buyer') {
            $name = trim(sprintf(
                '%s %s',
                (string) ($party['first_name'] ?? ''),
                (string) ($party['last_name'] ?? ''),
            ));
        }
        if ($name === '') {
            $name = 'Unknown';
        }

        $vatId = self::vatId((string) ($party['vat_number'] ?? ''));
        $taxId = trim((string) ($party['tax_number'] ?? ''));
        if ($vatId !== '' && preg_match('/^[A-Z]{2}[A-Z0-9]/', $vatId) !== 1) {
            // BR-CO-09: without a country prefix it is a national tax number.
            $taxId = $taxId !== '' ? $taxId : trim((string) $party['vat_number']);
            $vatId = '';
        }

        return [
            'name'     => $name,
            'line1'    => trim((string) ($party['address_1'] ?? $party['address'] ?? '')),
            'line2'    => trim((string) ($party['address_2'] ?? '')),
            'postcode' => trim((string) ($party['postcode'] ?? '')),
            'city'     => trim((string) ($party['city'] ?? '')),
            'country'  => strtoupper(trim((string) ($party['country'] ?? ''))),
            'vat_id'   => $vatId,
            'tax_id'   => $taxId,
            'email'    => trim((string) ($party['email'] ?? '')),
            'phone'    => trim((string) ($party['phone'] ?? '')),
            'iban'     => preg_replace('/\s+/', '', trim((string) ($party['banktransfer_iban'] ?? ''))) ?? '',
        ];
    }

    // BR-CO-09 checks the country prefix; Greece uses EL instead of its ISO code.
    private static function vatId(string $value): string
    {
        $vatId = strtoupper(preg_replace('/[\s.\-]+/', '', $value) ?? '');

        return str_starts_with($vatId, 'GR') ? 'EL' . substr($vatId, 2) : $vatId;
    }

    private static function resolveCategory(string $regime, bool $reverseCharge, string $zeroReason, float $rate): string
    {
        if ($reverseCharge) {
            return 'AE';
        }
        if ($regime === 'normal_vat' && $rate > 0) {
            return 'S';
        }
        if (stripos($zeroReason, 'kleinunternehmer') !== false || str_contains($zeroReason, '§ 19')) {
            // Category O would forbid the seller's VAT ID (BR-O-02); an exemption
            // with a stated reason is what § 19 UStG describes.
            return 'E';
        }
        if (stripos($zeroReason, 'intra') !== false || stripos($zeroReason, 'innergemeinschaft') !== false) {
            return 'K';
        }
        if (stripos($zeroReason, 'export') !== false || stripos($zeroReason, 'ausfuhr') !== false) {
            return 'G';
        }

        return 'E';
    }

    private static function defaultExemptionReason(string $category): string
    {
        return match ($category) {
            'AE'    => 'Reverse charge',
            'K'     => 'Intra-community supply',
            'G'     => 'Export outside the EU',
            default => 'VAT exempt',
        };
    }
}
