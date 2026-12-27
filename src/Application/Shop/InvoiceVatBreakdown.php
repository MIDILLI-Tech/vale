<?php

declare(strict_types=1);

namespace ValeApp\Application\Shop;

use ValeApp\Domain\Shop\Entity\Order;

/**
 * Splits an order's gross totals into net and VAT per rate, including the VAT
 * share embedded in the shipping fee and the order discount, so an invoice can
 * list every rate separately (§14 UStG). The rows always add up: net + tax over
 * all rates is what the customer pays, tax over all rates is the order's VAT.
 */
final class InvoiceVatBreakdown
{
    private const CENT      = 0.005;
    private const TOLERANCE = 0.021;

    /**
     * @return list<array{rate: float, net: float, tax: float}>
     */
    public function build(Order $order, float $fallbackRate): array
    {
        return self::fromAmounts(
            $order->getItems(),
            (float) $order->getShipping(),
            (float) $order->getDiscount(),
            (float) $order->getTax(),
            $fallbackRate,
        );
    }

    /**
     * @param array<int|string, mixed> $items
     * @return list<array{rate: float, net: float, tax: float}>
     */
    public static function fromAmounts(array $items, float $shipping, float $discount, float $tax, float $fallbackRate): array
    {
        $items    = array_values(array_filter($items, 'is_array'));
        $rates    = self::resolveRates($items, $shipping, $tax, $fallbackRate);
        $grosses  = array_map(self::lineGross(...), $items);
        $subtotal = array_sum($grosses);
        $discount = min(max(0.0, $discount), $subtotal + $shipping);

        /** @var array<string, array{rate: float, gross: float, tax: float}> $rows */
        $rows = [];
        foreach ($items as $index => $item) {
            [$gross, $lineTax] = self::taxedShare($item, $grosses[$index], $rates[$index], $discount, $subtotal);
            self::addTo($rows, $rates[$index], $gross, $lineTax);
        }

        if ($shipping > 0.0) {
            [$shippingRate, $shippingTax] = self::shippingShare($items, $shipping, $discount, $tax, $fallbackRate);
            self::addTo($rows, $shippingRate, $shipping, $shippingTax);
        }

        // Rounding leaves a cent or two unassigned, and an untaxed line stores no
        // discount share at all; the document totals are the authoritative figures.
        self::spread($rows, 'tax', round($tax - array_sum(array_column($rows, 'tax')), 2), 0.0, 0.0);

        $untaxedGoods = 0.0;
        $untaxedShare = 0.0;
        foreach ($items as $index => $item) {
            if ($discount > 0.0 && $rates[$index] <= 0.0) {
                $untaxedGoods += $grosses[$index];
                $untaxedShare += self::taxedShare($item, $grosses[$index], 0.0, $discount, $subtotal)[0];
            }
        }
        self::spread(
            $rows,
            'gross',
            round($subtotal + $shipping - $discount - array_sum(array_column($rows, 'gross')), 2),
            -$untaxedShare,
            $untaxedGoods - $untaxedShare,
        );

        return array_values(array_map(
            static fn (array $row): array => [
                'rate' => $row['rate'],
                'net'  => round($row['gross'] - $row['tax'], 2),
                'tax'  => round($row['tax'], 2),
            ],
            $rows,
        ));
    }

    /**
     * Rate and embedded VAT of the shipping fee: whatever part of the order's
     * VAT the lines do not account for.
     *
     * @param array<int|string, mixed> $items
     * @return array{0: float, 1: float} rate, tax
     */
    public static function shippingShare(array $items, float $shipping, float $discount, float $tax, float $fallbackRate): array
    {
        $items    = array_values(array_filter($items, 'is_array'));
        $rates    = self::resolveRates($items, $shipping, $tax, $fallbackRate);
        $grosses  = array_map(self::lineGross(...), $items);
        $subtotal = array_sum($grosses);
        $goodsTax = 0.0;
        foreach ($items as $index => $item) {
            $goodsTax += self::taxedShare($item, $grosses[$index], $rates[$index], $discount, $subtotal)[1];
        }

        $rate     = $tax <= self::CENT ? 0.0 : ($fallbackRate > 0.0 ? $fallbackRate : max([0.0, ...$rates]));
        $expected = self::includedTax($shipping, $rate);
        $rest     = round($tax - $goodsTax, 2);
        if ($expected > self::TOLERANCE && abs($rest) <= self::TOLERANCE) {
            return [0.0, 0.0];
        }

        // The fallback is today's setting; after a rate change the VAT on the
        // order still shows which of its own rates the fee was taxed with.
        if ($rest > self::TOLERANCE && abs($rest - $expected) > self::TOLERANCE) {
            foreach (array_unique($rates) as $candidate) {
                if ($candidate > 0.0 && abs($rest - self::includedTax($shipping, $candidate)) <= self::TOLERANCE) {
                    return [$candidate, min($shipping, $rest)];
                }
            }
        }

        return [$rate, $rest > 0.0 ? min($shipping, $rest) : $expected];
    }

    /**
     * Checkout stores a rate only on taxed lines, so a line without one is
     * untaxed unless the whole order predates the per-line columns.
     *
     * @param list<array<string, mixed>> $items
     * @return list<float>
     */
    public static function resolveRates(array $items, float $shipping, float $tax, float $fallbackRate): array
    {
        $stored = array_map(
            static fn (array $item): ?float => isset($item['tax_rate']) ? (float) $item['tax_rate'] : null,
            $items,
        );

        $onlyShippingTaxed = $shipping > 0.0
            && abs($tax - self::includedTax($shipping, $fallbackRate)) <= self::TOLERANCE;

        $missing = $tax <= self::CENT || $onlyShippingTaxed || max([0.0, ...$stored]) > 0.0
            ? 0.0
            : max(0.0, $fallbackRate);

        return array_map(static fn (?float $rate): float => $rate ?? $missing, $stored);
    }

    /** @param array<string, mixed> $item */
    public static function lineGross(array $item): float
    {
        $quantity = (float) ($item['qty'] ?? $item['quantity'] ?? 1);
        $quantity = $quantity > 0 ? $quantity : 1.0;
        $computed = round((float) ($item['price'] ?? 0) * $quantity, 2);
        $stored   = $item['subtotal'] ?? null;

        // The stored line total wins as long as only the rounding of the unit
        // price (half a cent per piece) separates the two.
        return is_numeric($stored) && abs((float) $stored - $computed) <= 0.005 * $quantity + 0.0051
            ? round((float) $stored, 2)
            : $computed;
    }

    public static function includedTax(float $gross, float $rate): float
    {
        return $rate > 0.0 ? round($gross - $gross / (1 + $rate / 100), 2) : 0.0;
    }

    /**
     * The part of a line that is still taxed after the discount. The stored VAT
     * already reflects the line's own discount share, so it wins over a
     * proportional split.
     *
     * @param array<string, mixed> $item
     * @return array{0: float, 1: float} gross, tax
     */
    private static function taxedShare(array $item, float $gross, float $rate, float $discount, float $subtotal): array
    {
        $storedTax = isset($item['tax_amount']) ? round((float) $item['tax_amount'], 2) : null;

        if ($discount <= 0.0 || $subtotal <= 0.0) {
            return [$gross, $storedTax ?? self::includedTax($gross, $rate)];
        }
        if ($storedTax !== null && $rate > 0.0) {
            return [min($gross, round($storedTax * (100 + $rate) / $rate, 2)), $storedTax];
        }

        $share = round($gross - $discount * ($gross / $subtotal), 2);

        return [$share, self::includedTax($share, $rate)];
    }

    /** @param array<string, array{rate: float, gross: float, tax: float}> $rows */
    private static function addTo(array &$rows, float $rate, float $gross, float $tax): void
    {
        $key = self::key($rate);
        $rows[$key] ??= ['rate' => $rate, 'gross' => 0.0, 'tax' => 0.0];
        $rows[$key]['gross'] += $gross;
        $rows[$key]['tax']   += $tax;
    }

    /**
     * Books a remainder on the untaxed row within the given bounds, then on the
     * largest row that can carry it (VAT only fits a taxed row).
     *
     * @param array<string, array{rate: float, gross: float, tax: float}> $rows
     */
    private static function spread(array &$rows, string $field, float $remainder, float $min, float $max): void
    {
        $zero = self::key(0.0);
        if (isset($rows[$zero])) {
            $booked = min($max, max($min, $remainder));
            $rows[$zero][$field] += $booked;
            $remainder           = round($remainder - $booked, 2);
        }
        if (abs($remainder) < self::CENT) {
            return;
        }

        $target = null;
        foreach ($rows as $key => $row) {
            $eligible = $field === 'gross' || $row['rate'] > 0.0;
            if ($eligible && ($target === null || $row['gross'] > $rows[$target]['gross'])) {
                $target = $key;
            }
        }
        if ($target !== null) {
            $rows[$target][$field] += $remainder;
        }
    }

    private static function key(float $rate): string
    {
        return number_format($rate, 2, '.', '');
    }
}
