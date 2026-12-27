<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditPayments;

use PHPUnit\Framework\TestCase;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Entity\Product;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;

final class OrderDigitalAuditTest extends TestCase
{
    private function orderWithVariation(int $productId, int $variationId): Order
    {
        $order = new Order('ORD-1', ['email' => 'buyer@example.com']);
        $order->setItems([
            ['product_id' => $productId, 'variation_id' => $variationId, 'quantity' => 1, 'price' => 10.0],
        ]);

        return $order;
    }

    private function repository(Product $product, array $variations): ProductRepositoryInterface
    {
        $repo = $this->createStub(ProductRepositoryInterface::class);
        $repo->method('findById')->willReturn($product);
        $repo->method('findVariationsByProductId')->willReturn($variations);

        return $repo;
    }

    public function testDigitalVariationOnAPhysicalParentCountsAsDigital(): void
    {
        $product = new Product('Shirt', new Slug('shirt'));
        $product->setId(1);
        $product->setShippingClass('use_global');

        $order = $this->orderWithVariation(1, 5);
        $repo  = $this->repository($product, [[
            'id'             => 5,
            'shipping_class' => 'digital',
            'download_mode'  => 'use_parent',
        ]]);

        self::assertTrue($order->isAllItemsDigital($repo));
    }

    public function testPhysicalVariationOnADigitalParentCountsAsPhysical(): void
    {
        $product = new Product('Ebook', new Slug('ebook'));
        $product->setId(2);
        $product->setShippingClass('digital');

        $order = $this->orderWithVariation(2, 6);
        $repo  = $this->repository($product, [[
            'id'             => 6,
            'shipping_class' => 'custom',
            'download_mode'  => 'use_parent',
        ]]);

        self::assertFalse($order->isAllItemsDigital($repo));
    }
}
