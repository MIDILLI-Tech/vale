<?php

declare(strict_types=1);

namespace ValeApp\Application\Shop;

final class VariationPrice
{
    /** @param array<string, mixed> $variationRow */
    public static function isOnSale(array $variationRow): bool
    {
        if (empty($variationRow['sale_price']) || (float) $variationRow['sale_price'] <= 0.0) {
            return false;
        }

        $now = new \DateTimeImmutable();

        return (empty($variationRow['sale_price_start'])
                || $now >= new \DateTimeImmutable((string) $variationRow['sale_price_start']))
            && (empty($variationRow['sale_price_end'])
                || $now < new \DateTimeImmutable((string) $variationRow['sale_price_end']));
    }

    /**
     * Resolves the effective price of a raw vl_product_variations row,
     * honouring the sale-price window (same rules as checkout).
     *
     * @param array<string, mixed> $variationRow
     */
    public static function resolve(array $variationRow): float
    {
        return (float) (self::isOnSale($variationRow) ? $variationRow['sale_price'] : ($variationRow['price'] ?? 0.0));
    }
}
