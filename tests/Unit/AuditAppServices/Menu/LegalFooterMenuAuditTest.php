<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAppServices\Menu;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Menu\LegalFooterMenuService;
use ValeApp\Domain\Content\Entity\Post;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Tests\Unit\AuditAppServices\Support\InMemoryMenuRepository;

final class LegalFooterMenuAuditTest extends TestCase
{
    public function testExpiredLegalPageIsNotLinkedInTheFooter(): void
    {
        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findBySlug')->willReturnCallback(function (Slug $slug): Post {
            $page = $this->createStub(Post::class);
            $page->method('isPublished')->willReturn(true);
            $page->method('isExpired')->willReturn(true);
            $page->method('getId')->willReturn(42);
            $page->method('getSlug')->willReturn($slug);

            return $page;
        });
        $posts->method('buildPagePath')->willReturn('privacy');

        $menus   = new InMemoryMenuRepository();
        $service = new LegalFooterMenuService($menus, $posts);

        $result = $service->apply(['policy_page_privacy' => 'privacy']);

        self::assertSame(0, $result['added']);
    }
}
