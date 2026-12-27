<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditPayments;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Shop\IdealoFeedService;
use ValeApp\Domain\Media\Repository\MediaRepositoryInterface;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Pagination;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Entity\Product;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;

final class IdealoFeedAuditTest extends TestCase
{
    public function testVariantRowUsesTheVariationShippingCostAndClass(): void
    {
        $product = new Product('Shirt', new Slug('shirt'));
        $product->setId(42);
        $product->setSku('SHIRT');
        $product->setPrice(20.0);
        $product->setStatus('published');
        $product->setType('variable');
        $product->setShippingClass('custom');
        $product->setShippingCost(2.0);

        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findAll')->willReturnCallback(
            static fn (Pagination $pagination, array $filters): array => $pagination->page === 1 ? [$product] : [],
        );
        $products->method('findVariationsByProductId')->willReturn([[
            'id'             => 7,
            'sku'            => 'SHIRT-M',
            'price'          => 20.0,
            'stock_status'   => 'in_stock',
            'attributes'     => json_encode(['size' => 'M']),
            'shipping_class' => 'custom',
            'shipping_cost'  => 4.99,
        ]]);

        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => $default,
        );

        $service = new IdealoFeedService(
            $products,
            $this->createStub(MediaRepositoryInterface::class),
            'https://example.com',
            'EUR',
            settings: $settings,
        );

        $lines  = preg_split('/\r?\n/', trim((string) $service->generateCsv())) ?: [];
        $header = str_getcsv($lines[0], ',', '"', '\\');
        $row    = str_getcsv($lines[1], ',', '"', '\\');

        $costIndex = array_search('deliveryCosts_dhl', $header, true);
        self::assertIsInt($costIndex);
        self::assertSame('4.99', $row[$costIndex]);
        self::assertSame('SHIRT-M', $row[array_search('sku', $header, true)]);
    }
}
