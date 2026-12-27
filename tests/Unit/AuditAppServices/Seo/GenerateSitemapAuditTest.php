<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAppServices\Seo;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Seo\GenerateSitemapUseCase;
use ValeApp\Domain\Content\Repository\ContentTypeRepositoryInterface;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Seo\Repository\SeoMetaRepositoryInterface;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;

final class GenerateSitemapAuditTest extends TestCase
{
    public function testPagePrefixSlashDoesNotProduceDoubleSlashUrls(): void
    {
        $seoMeta = $this->createStub(SeoMetaRepositoryInterface::class);
        $seoMeta->method('findIndexableEntries')->willReturn([
            ['slug' => 'about', 'updated_at' => '2026-01-01 10:00:00', 'entity_type' => 'page', 'entity_id' => 2],
        ]);

        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => $key === 'routing_page_prefix' ? '/' : $default,
        );

        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findPublishedAuthors')->willReturn([]);

        $useCase = new GenerateSitemapUseCase(
            $seoMeta,
            $settings,
            $posts,
            $this->createStub(UserRepositoryInterface::class),
            'https://example.test',
            $this->createStub(ContentTypeRepositoryInterface::class),
        );

        $xml = $useCase->execute();

        self::assertStringContainsString('<loc>https://example.test/about</loc>', $xml);
        self::assertStringNotContainsString('https://example.test//about', $xml);
    }
}
