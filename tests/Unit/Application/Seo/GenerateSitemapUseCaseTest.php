<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Application\Seo;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Seo\GenerateSitemapUseCase;
use ValeApp\Domain\Content\Entity\ContentType;
use ValeApp\Domain\Content\Repository\ContentTypeRepositoryInterface;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Seo\Repository\SeoMetaRepositoryInterface;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;

final class GenerateSitemapUseCaseTest extends TestCase
{
    /** @param array<string, string> $settings */
    private function makeUseCase(array $settings, array $entries = [], array $contentTypes = []): GenerateSitemapUseCase
    {
        $seoMeta = $this->createStub(SeoMetaRepositoryInterface::class);
        $seoMeta->method('findIndexableEntries')->willReturn($entries);

        $settingsRepo = $this->createStub(SettingsRepositoryInterface::class);
        $settingsRepo->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => $settings[$key] ?? $default,
        );

        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findPublishedAuthors')->willReturn([]);

        $users = $this->createStub(UserRepositoryInterface::class);

        $types = $this->createStub(ContentTypeRepositoryInterface::class);
        $types->method('findActiveCustom')->willReturn($contentTypes);

        return new GenerateSitemapUseCase(
            $seoMeta,
            $settingsRepo,
            $posts,
            $users,
            'https://example.test',
            $types,
        );
    }

    /** @return array<int, array{slug: string, updated_at: ?string, entity_type: string, entity_id: int}> */
    private function entries(): array
    {
        return [
            ['slug' => 'hello-post', 'updated_at' => '2026-01-01 10:00:00', 'entity_type' => 'post', 'entity_id' => 1],
            ['slug' => 'about', 'updated_at' => '2026-01-02 10:00:00', 'entity_type' => 'page', 'entity_id' => 2],
            ['slug' => 'widget', 'updated_at' => '2026-01-03 10:00:00', 'entity_type' => 'product', 'entity_id' => 3],
            ['slug' => 'case-study', 'updated_at' => '2026-01-04 10:00:00', 'entity_type' => 'project', 'entity_id' => 4],
            ['slug' => 'stale-cpt', 'updated_at' => '2026-01-05 10:00:00', 'entity_type' => 'archived_type', 'entity_id' => 5],
        ];
    }

    private function projectType(): ContentType
    {
        $type = new ContentType('Projects', Slug::fromString('project'));
        $type->setRoutePrefix('work');

        return $type;
    }

    public function testIncludesEnabledModuleEntriesWithTheirPublicBasePaths(): void
    {
        $xml = $this->makeUseCase([], $this->entries(), [$this->projectType()])->execute();

        self::assertStringContainsString('<loc>https://example.test/blog/hello-post</loc>', $xml);
        self::assertStringContainsString('<loc>https://example.test/about</loc>', $xml);
        self::assertStringContainsString('<loc>https://example.test/shop/widget</loc>', $xml);
        self::assertStringContainsString('<loc>https://example.test/work/project/case-study</loc>', $xml);
        self::assertStringNotContainsString('stale-cpt', $xml);
    }

    public function testHidesEntriesWhenTheirModuleToggleIsOff(): void
    {
        $xml = $this->makeUseCase([
            'blog_enabled'                  => '0',
            'pages_enabled'                 => '0',
            'shop_enabled'                  => '0',
            'custom_content_types_enabled'  => '0',
        ], $this->entries(), [$this->projectType()])->execute();

        self::assertStringNotContainsString('hello-post', $xml);
        self::assertStringNotContainsString('about', $xml);
        self::assertStringNotContainsString('widget', $xml);
        self::assertStringNotContainsString('case-study', $xml);
        self::assertStringContainsString('<loc>https://example.test/</loc>', $xml);
    }

    public function testCustomContentTypesGateDropsAllCpts(): void
    {
        $xml = $this->makeUseCase([
            'blog_enabled'                  => '1',
            'pages_enabled'                 => '1',
            'shop_enabled'                  => '1',
            'custom_content_types_enabled'  => '0',
        ], $this->entries(), [$this->projectType()])->execute();

        self::assertStringContainsString('hello-post', $xml);
        self::assertStringContainsString('about', $xml);
        self::assertStringContainsString('widget', $xml);
        self::assertStringNotContainsString('case-study', $xml);
    }
}
