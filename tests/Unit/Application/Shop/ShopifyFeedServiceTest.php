<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Application\Shop;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Shop\ShopifyFeedService;
use ValeApp\Domain\Media\Entity\Media;
use ValeApp\Domain\Media\Repository\MediaRepositoryInterface;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Pagination;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Entity\Product;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;

final class ShopifyFeedServiceTest extends TestCase
{
    public function testGenerateRssIncludesPublishedAndExcludesGmcExcluded(): void
    {
        $p1 = new Product('Shopify Item 1', Slug::fromString('shopify-item-1'));
        $p1->setSku('SPF-001');
        $p1->setPrice(10.00);
        $p1->setStatus('published');
        $p1->setGmcExclude(false);
        $p1->setFeaturedImageId(5);

        $p2 = new Product('Shopify Item Excluded', Slug::fromString('shopify-item-2'));
        $p2->setSku('SPF-002');
        $p2->setPrice(20.00);
        $p2->setStatus('published');
        $p2->setGmcExclude(true);

        $p3 = new Product('Shopify Item Expired', Slug::fromString('shopify-item-3'));
        $p3->setSku('SPF-003');
        $p3->setPrice(30.00);
        $p3->setStatus('published');
        $p3->setGmcExclude(false);
        $p3->setExpiresAt(new \DateTimeImmutable('-1 hour'));

        $productRepo = $this->createStub(ProductRepositoryInterface::class);
        $captured    = [];
        $productRepo->method('findAll')->willReturnCallback(
            static function (Pagination $pagination, array $filters) use (&$captured, $p1, $p2, $p3): array {
                $captured[] = $filters;
                return [$p1, $p2, $p3];
            }
        );

        $mediaRepo    = $this->createStub(MediaRepositoryInterface::class);
        $mediaRepo->method('findById')->willReturn(Media::fromRow([
            'id'            => 5,
            'user_id'       => 1,
            'filename'      => 'item1.jpg',
            'original_name' => 'item1.jpg',
            'mime_type'     => 'image/jpeg',
            'size'          => 12345,
            'path'          => '2026/10/item1.jpg',
        ]));
        $settingsRepo = $this->createStub(SettingsRepositoryInterface::class);

        $service = new ShopifyFeedService(
            products: $productRepo,
            media: $mediaRepo,
            siteUrl: 'https://example.com',
            shopName: 'Test Shop',
            settings: $settingsRepo,
        );

        $rss = $service->generateRss();

        $this->assertSame(true, $captured[0]['exclude_expired'] ?? null);
        $this->assertStringContainsString('<title>Shopify Item 1</title>', $rss);
        $this->assertStringContainsString(
            '<enclosure url="https://example.com/uploads/2026/10/item1.jpg" length="12345" type="image/jpeg"/>',
            $rss,
        );
        $this->assertStringNotContainsString('image_link', $rss);
        $this->assertStringNotContainsString('Shopify Item Excluded', $rss);
        $this->assertStringNotContainsString('Shopify Item Expired', $rss);
        $this->assertStringNotContainsString('SPF-003', $rss);
    }
}
