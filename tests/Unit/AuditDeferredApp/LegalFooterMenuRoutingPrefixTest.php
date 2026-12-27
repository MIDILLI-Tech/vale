<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredApp;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Menu\LegalFooterMenuService;
use ValeApp\Domain\Content\Entity\Post;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Menu\Entity\MenuItem;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Tests\Unit\AuditAppServices\Support\InMemoryMenuRepository;

final class LegalFooterMenuRoutingPrefixTest extends TestCase
{
    private function service(string $prefix): LegalFooterMenuService
    {
        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findBySlug')->willReturnCallback(function (Slug $slug): Post {
            $page = $this->createStub(Post::class);
            $page->method('isPublished')->willReturn(true);
            $page->method('isExpired')->willReturn(false);
            $page->method('getId')->willReturn(42);
            $page->method('getSlug')->willReturn($slug);

            return $page;
        });
        $posts->method('buildPagePath')->willReturn('privacy/policy');

        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => $key === 'routing_page_prefix' ? $prefix : $default,
        );

        return new LegalFooterMenuService(new InMemoryMenuRepository(), $posts, $settings);
    }

    public function testPageUrlIncludesConfiguredRoutingPrefix(): void
    {
        $service = $this->service('/pages');
        $result  = $service->apply(['policy_page_privacy' => 'privacy-policy']);

        $menus = $this->menuRepositoryOf($service);
        $urls  = array_map(
            static fn (MenuItem $item): ?string => $item->getUrl(),
            $menus->findItemsByMenuId($result['menu_id']),
        );

        self::assertContains('/pages/privacy/policy', $urls);
    }

    public function testSlashPrefixDoesNotProduceDoubleSlash(): void
    {
        $service = $this->service('/');
        $result  = $service->apply(['policy_page_privacy' => 'privacy-policy']);

        $menus = $this->menuRepositoryOf($service);
        $urls  = array_map(
            static fn (MenuItem $item): ?string => $item->getUrl(),
            $menus->findItemsByMenuId($result['menu_id']),
        );

        self::assertContains('/privacy/policy', $urls);
    }

    private function menuRepositoryOf(LegalFooterMenuService $service): InMemoryMenuRepository
    {
        $property = new \ReflectionProperty(LegalFooterMenuService::class, 'menus');

        /** @var InMemoryMenuRepository $menus */
        $menus = $property->getValue($service);

        return $menus;
    }
}
