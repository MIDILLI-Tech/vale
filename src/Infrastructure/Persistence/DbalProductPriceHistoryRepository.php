<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use ValeApp\Domain\Shop\Repository\ProductPriceHistoryRepositoryInterface;

final class DbalProductPriceHistoryRepository implements ProductPriceHistoryRepositoryInterface
{
    public function __construct(
        private readonly Connection $db,
    ) {
    }

    public function record(int $productId, float $price, ?\DateTimeImmutable $at = null): void
    {
        $this->db->insert(VL_DB_PREFIX . 'product_price_history', [
            'product_id'  => $productId,
            'price'       => $price,
            'recorded_at' => ($at ?? new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ], [
            'product_id' => ParameterType::INTEGER,
        ]);
    }

    public function lowestBetween(int $productId, ?int $variationId, \DateTimeImmutable $from, \DateTimeImmutable $to): ?float
    {
        $table  = VL_DB_PREFIX . 'product_price_history';
        $scope  = ' WHERE product_id = ? AND variation_id IS NULL';
        $params = [$productId];
        $types  = [ParameterType::INTEGER];

        if ($variationId !== null) {
            $scope    = ' WHERE product_id = ? AND variation_id = ?';
            $params[] = $variationId;
            $types[]  = ParameterType::INTEGER;
        }

        $changed = $this->db->fetchOne(
            'SELECT MIN(price) FROM ' . $table . $scope . ' AND recorded_at >= ? AND recorded_at <= ?',
            [...$params, $from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')],
            [...$types, ParameterType::STRING, ParameterType::STRING],
        );

        // Only changes are logged, so the price in force when the period began
        // sits in the last row before it.
        $carried = $this->db->fetchOne(
            'SELECT price FROM ' . $table . $scope . ' AND recorded_at < ? ORDER BY recorded_at DESC, id DESC LIMIT 1',
            [...$params, $from->format('Y-m-d H:i:s')],
            [...$types, ParameterType::STRING],
        );

        $prices = array_filter([$changed, $carried], static fn ($price): bool => $price !== false && $price !== null);

        return $prices === [] ? null : min(array_map('floatval', $prices));
    }

    public function deleteForProduct(int $productId): void
    {
        $this->db->delete(VL_DB_PREFIX . 'product_price_history', ['product_id' => $productId]);
    }
}
