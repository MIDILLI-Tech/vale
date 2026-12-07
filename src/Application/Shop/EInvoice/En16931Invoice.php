<?php

declare(strict_types=1);

namespace ValeApp\Application\Shop\EInvoice;

/**
 * EN 16931 semantic model built from a frozen invoice snapshot.
 *
 * Money is handled VAT-inclusive at the source (Vale stores gross prices), so
 * every amount here is derived back to net and the totals keep the shop's
 * invariant: ``tax_exclusive + tax_total === tax_inclusive``.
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
     * @param array{line_total:float, charge:float, allowance:float, tax_exclusive:float, tax_total:float, tax_inclusive:float, payable:float} $totals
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
        public readonly array $totals,
        public readonly string $vatCategory,
        public readonly ?string $vatExemptionReason,
        public readonly bool $reverseCharge,
        public readonly string $note,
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
        $fallbackRate  = (float) ($snapshot['tax_rate'] ?? 0);
        $regime        = (string) ($snapshot['tax_regime'] ?? 'normal_vat');
        $reverseCharge = (bool) ($snapshot['reverse_charge'] ?? false);
        $zeroReason    = trim((string) ($snapshot['tax_zero_reason'] ?? ''));

        $category        = self::resolveCategory($regime, $reverseCharge, $zeroReason, $fallbackRate);
        $exemptionReason = in_array($category, ['E', 'K', 'O', 'AE'], true)
            ? ($zeroReason !== '' ? $zeroReason : self::defaultExemptionReason($category))
            : null;

        $lines    = self::buildLines($items, $fallbackRate, $category);
        $subtotal = self::buildTaxSubtotals($snapshot['vat_breakdown'] ?? null, $lines, $category);

        $taxTotal = round((float) ($snapshot['tax'] ?? 0), 2);
        $grand    = round((float) ($snapshot['total'] ?? 0), 2);
        $lineNet  = round(array_sum(array_column($lines, 'net_amount')), 2);

        $goodsTax = round(array_sum(array_column($lines, 'tax_amount')), 2);
        $shipping = round((float) ($snapshot['shipping'] ?? 0), 2);
        $charge   = round(max(0.0, $shipping - max(0.0, round($taxTotal - $goodsTax, 2))), 2);

        // Keep the document-level identity exact: lines + charges - allowances
        // equals the tax-exclusive total, which itself is total minus VAT.
        $taxExclusive = round($grand - $taxTotal, 2);
        $allowance    = round($lineNet + $charge - $taxExclusive, 2);
        if ($allowance < 0) {
            $charge    = round($charge - $allowance, 2);
            $allowance = 0.0;
        }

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
            self::partyFrom($shop, 'seller'),
            self::partyFrom($billing, 'buyer'),
            $lines,
            $subtotal,
            [
                'line_total'    => $lineNet,
                'charge'        => $charge,
                'allowance'     => $allowance,
                'tax_exclusive' => $taxExclusive,
                'tax_total'     => $taxTotal,
                'tax_inclusive' => $grand,
                'payable'       => $grand,
            ],
            $category,
            $exemptionReason,
            $reverseCharge,
            $precedingInvoiceNumber === null
                ? ''
                : sprintf('Corrects invoice %s', $precedingInvoiceNumber),
        );
    }

    /**
     * The category that carries most of the taxable amount, used for the VAT
     * breakdown of document level allowances and charges.
     *
     * @return array{category: string, rate: float}
     */
    public function dominantTaxCategory(): array
    {
        $dominant = ['category' => $this->vatCategory, 'rate' => 0.0];
        $largest  = -1.0;

        foreach ($this->taxSubtotals as $subtotal) {
            if ($subtotal['taxable_amount'] > $largest) {
                $largest  = $subtotal['taxable_amount'];
                $dominant = ['category' => $subtotal['category'], 'rate' => $subtotal['rate']];
            }
        }

        return $dominant;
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
     * @param array<int|string, mixed> $items
     * @return list<array{name:string, description:string, quantity:float, unit_code:string, unit_price:float, net_amount:float, vat_rate:float, vat_category:string, tax_amount:float}>
     */
    private static function buildLines(array $items, float $fallbackRate, string $zeroCategory): array
    {
        $lines = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $quantity = (float) ($item['quantity'] ?? $item['qty'] ?? 1);
            if ($quantity <= 0) {
                $quantity = 1.0;
            }

            $gross = round((float) ($item['price'] ?? 0) * $quantity, 2);
            $rate  = isset($item['tax_rate']) && $item['tax_rate'] !== null
                ? (float) $item['tax_rate']
                : $fallbackRate;
            $tax   = isset($item['tax_amount']) && $item['tax_amount'] !== null
                ? round((float) $item['tax_amount'], 2)
                : ($rate > 0 ? round($gross - $gross / (1 + $rate / 100), 2) : 0.0);
            $net   = round($gross - $tax, 2);

            $lines[] = [
                'name'         => trim((string) ($item['name'] ?? '')) ?: 'Item',
                'description'  => trim((string) ($item['sku'] ?? '')),
                'quantity'     => $quantity,
                'unit_code'    => 'C62',
                'unit_price'   => $quantity > 0 ? round($net / $quantity, 4) : $net,
                'net_amount'   => $net,
                'vat_rate'     => $rate,
                'vat_category' => $rate > 0 ? 'S' : $zeroCategory,
                'tax_amount'   => $tax,
            ];
        }

        return $lines;
    }

    /**
     * @param mixed $breakdown
     * @param list<array{name:string, description:string, quantity:float, unit_code:string, unit_price:float, net_amount:float, vat_rate:float, vat_category:string, tax_amount:float}> $lines
     * @return list<array{rate:float, category:string, taxable_amount:float, tax_amount:float}>
     */
    private static function buildTaxSubtotals(mixed $breakdown, array $lines, string $zeroCategory): array
    {
        $rows = [];

        if (is_array($breakdown)) {
            foreach ($breakdown as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rate         = (float) ($row['rate'] ?? 0);
                $rows[]       = [
                    'rate'           => $rate,
                    'category'       => $rate > 0 ? 'S' : $zeroCategory,
                    'taxable_amount' => round((float) ($row['net'] ?? 0), 2),
                    'tax_amount'     => round((float) ($row['tax'] ?? 0), 2),
                ];
            }
        }

        if ($rows === []) {
            $grouped = [];
            foreach ($lines as $line) {
                $key = number_format($line['vat_rate'], 2, '.', '');
                $grouped[$key] ??= [
                    'rate'           => $line['vat_rate'],
                    'category'       => $line['vat_category'],
                    'taxable_amount' => 0.0,
                    'tax_amount'     => 0.0,
                ];
                $grouped[$key]['taxable_amount'] += $line['net_amount'];
                $grouped[$key]['tax_amount']     += $line['tax_amount'];
            }
            foreach ($grouped as $row) {
                $rows[] = [
                    'rate'           => (float) $row['rate'],
                    'category'       => (string) $row['category'],
                    'taxable_amount' => round((float) $row['taxable_amount'], 2),
                    'tax_amount'     => round((float) $row['tax_amount'], 2),
                ];
            }
        }

        return $rows;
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
            $name = trim((string) ($party['company_name'] ?? '')) ?: 'Unknown';
        }

        return [
            'name'     => $name,
            'line1'    => trim((string) ($party['address_1'] ?? $party['address'] ?? '')),
            'line2'    => trim((string) ($party['address_2'] ?? '')),
            'postcode' => trim((string) ($party['postcode'] ?? '')),
            'city'     => trim((string) ($party['city'] ?? '')),
            'country'  => strtoupper(trim((string) ($party['country'] ?? ''))),
            'vat_id'   => trim((string) ($party['vat_number'] ?? '')),
            'tax_id'   => trim((string) ($party['tax_number'] ?? '')),
            'email'    => trim((string) ($party['email'] ?? '')),
            'phone'    => trim((string) ($party['phone'] ?? '')),
            'iban'     => preg_replace('/\s+/', '', trim((string) ($party['banktransfer_iban'] ?? ''))) ?? '',
        ];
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
            return 'O';
        }
        if (stripos($zeroReason, 'intra') !== false || stripos($zeroReason, 'innergemeinschaft') !== false) {
            return 'K';
        }

        return 'E';
    }

    private static function defaultExemptionReason(string $category): string
    {
        return match ($category) {
            'AE'    => 'Reverse charge',
            'K'     => 'Intra-community supply',
            'O'     => 'Not subject to VAT (§ 19 UStG)',
            default => 'VAT exempt',
        };
    }
}
