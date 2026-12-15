<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Infrastructure\Content;

use PHPUnit\Framework\TestCase;
use ValeApp\Domain\Content\Entity\Post;
use ValeApp\Domain\Content\Repository\ContentTypeRepositoryInterface;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Content\AliasConflictResolver;
use ValeApp\Infrastructure\Content\RedirectService;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;

final class AliasConflictResolverTest extends TestCase
{
    /** @param array<string, Post> $pagesByPath */
    private function buildResolver(
        array $aliasLeafPaths = [],
        array $shadowedTargets = [],
        array $pagesByPath = [],
    ): AliasConflictResolver {
        $redirects = $this->createStub(RedirectService::class);
        $redirects->method('aliasLeafPaths')->willReturn($aliasLeafPaths);
        $redirects->method('findShadowedManualAliases')->willReturn($shadowedTargets);

        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findPageByPath')->willReturnCallback(
            static fn (string $path): ?Post => $pagesByPath[$path] ?? null
        );

        $products     = $this->createStub(ProductRepositoryInterface::class);
        $contentTypes = $this->createStub(ContentTypeRepositoryInterface::class);
        $contentTypes->method('findActiveCustom')->willReturn([]);

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => match ($key) {
                'routing_shop_prefix' => '/shop',
                'routing_blog_prefix' => '/blog',
                'routing_page_prefix' => '',
                default               => $default,
            }
        );

        return new AliasConflictResolver($redirects, $posts, $products, $contentTypes, $settings);
    }

    private function page(int $id, string $title, string $slug = 'promo'): Post
    {
        $page = new Post($title, new Slug($slug), 1);
        $page->setId($id);
        $page->setContentType('page');

        return $page;
    }

    public function testShadowedBySavedReportsAliasOwner(): void
    {
        $resolver = $this->buildResolver(
            shadowedTargets: ['/about'],
            pagesByPath: ['about' => $this->page(5, 'About', 'about')],
        );

        $items = $resolver->shadowedBySaved('/promo');

        self::assertCount(1, $items);
        self::assertSame('promo', $items[0]['leaf']);
        self::assertSame('page', $items[0]['kind']);
        self::assertSame('About', $items[0]['title']);
        self::assertSame('/pages/5/edit', $items[0]['edit_path']);
    }

    public function testChipConflictsMarksAliasUsedByAnotherPage(): void
    {
        $resolver = $this->buildResolver(
            aliasLeafPaths: [['leaf' => 'promo', 'old_path' => '/promo']],
            pagesByPath: ['promo' => $this->page(9, 'Landing')],
        );

        $conflicts = $resolver->chipConflicts('/about', '');

        self::assertCount(1, $conflicts);
        self::assertSame('promo', $conflicts[0]['leaf']);
        self::assertSame('Landing', $conflicts[0]['title']);
        self::assertSame('/pages/9/edit', $conflicts[0]['edit_path']);
    }

    public function testChipConflictsEmptyWhenAliasUrlIsFree(): void
    {
        $resolver = $this->buildResolver(
            aliasLeafPaths: [['leaf' => 'promo', 'old_path' => '/promo']],
        );

        self::assertSame([], $resolver->chipConflicts('/about', ''));
    }
}
