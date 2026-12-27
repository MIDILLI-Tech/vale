<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\App\Controllers\Front;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ValeApp\App\Controllers\Front\CheckoutController;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Entity\Product;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;

/** The cart can come from the visitor's own cookie. */
final class CheckoutCartItemsTest extends TestCase
{
    public function testOnlyProductsOnSaleCanBeBought(): void
    {
        $products = [];
        foreach ([1 => 'published', 2 => 'unlisted', 3 => 'draft', 4 => 'trash', 5 => 'published', 6 => 'published'] as $id => $status) {
            $product = new Product('Product ' . $id, new Slug('product-' . $id));
            $product->setId($id);
            $product->setPrice(10.0);
            $product->setStatus($status);
            $products[$id] = $product;
        }
        $products[5]->setExpiresAt(new DateTimeImmutable('-1 day'));

        $repository = $this->createStub(ProductRepositoryInterface::class);
        $repository->method('findById')->willReturnCallback(static fn (int $id): ?Product => $products[$id] ?? null);
        $repository->method('findVariationsByProductId')->willReturnCallback(
            static fn (int $id): array => $id === 6 ? [['id' => 60, 'price' => 99.0, 'sale_price' => null, 'attributes' => []]] : [],
        );

        $reflection = new ReflectionClass(CheckoutController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        foreach (['products' => $repository, 'exchangeRates' => null, 'cachedFxRate' => null] as $property => $value) {
            $reflection->getProperty($property)->setValue($controller, $value);
        }

        [$items, $subtotal] = $reflection->getMethod('resolveCartItems')->invoke(
            $controller,
            ['1' => 1, '2' => 1, '3' => 1, '4' => 1, '5' => 1, '6' => 1, '6_61' => 1, '6_60' => 1, '1_7' => 1],
        );

        self::assertSame(
            [[1, 10.0], [2, 10.0], [6, 99.0]],
            array_map(static fn (array $item): array => [$item['product']->getId(), $item['price']], $items),
        );
        self::assertSame(119.0, $subtotal);
    }
}
