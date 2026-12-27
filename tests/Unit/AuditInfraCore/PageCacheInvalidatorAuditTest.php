<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditInfraCore;

use PHPUnit\Framework\TestCase;
use ValeApp\Domain\Content\Entity\Category;
use ValeApp\Domain\Content\Entity\ContentType;
use ValeApp\Domain\Content\Entity\Post;
use ValeApp\Domain\Content\Entity\Tag;
use ValeApp\Domain\Content\Repository\CategoryRepositoryInterface;
use ValeApp\Domain\Content\Repository\ContentTypeRepositoryInterface;
use ValeApp\Domain\Content\Repository\TagRepositoryInterface;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Infrastructure\Cache\PageCache;
use ValeApp\Infrastructure\Cache\PageCacheInvalidator;

final class PageCacheInvalidatorAuditTest extends TestCase
{
    private string $cacheDir = '';

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/vl_inv_audit_' . bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cacheDir . '/*.html') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->cacheDir);
    }

    public function testSavingAPostDropsItsAuthorArchive(): void
    {
        $settings = $this->settings([]);
        $cache    = new PageCache($this->cacheDir, 3600, [], true);

        $invalidator = new PageCacheInvalidator($cache, $settings);

        $post = new Post('Haber', new Slug('haber'), 42);
        $post->setContentType('post');

        $this->seed($cache, ['/blog/author/42', '/blog/author/43']);

        $invalidator->forPost($post);

        self::assertNull($cache->get(site_url('/blog/author/42')), 'the author archive must drop');
        self::assertNotNull($cache->get(site_url('/blog/author/43')), 'another author stays cached');
    }

    public function testCustomPostTypeTaxonomyArchivesUseBasePathAndConfiguredPrefixes(): void
    {
        $settings = $this->settings([
            'routing_category_prefix' => '/kategori',
            'routing_tag_prefix'      => '/etiket',
        ]);

        $contentTypes = $this->createStub(ContentTypeRepositoryInterface::class);
        $contentTypes->method('findBySlug')->willReturnCallback(
            static function (Slug $slug): ?ContentType {
                if ((string) $slug !== 'recipe') {
                    return null;
                }
                $type = new ContentType('Recipe', new Slug('recipe'));
                $type->setRoutePrefix(null);
                return $type;
            },
        );

        $categories = $this->createStub(CategoryRepositoryInterface::class);
        $categories->method('findById')->willReturnCallback(
            static fn (int $id): ?Category => $id === 3 ? new Category('Pasta', new Slug('pasta')) : null,
        );

        $tags = $this->createStub(TagRepositoryInterface::class);
        $tags->method('findById')->willReturnCallback(
            static fn (int $id): ?Tag => $id === 7 ? new Tag('Quick', new Slug('quick')) : null,
        );

        $cache       = new PageCache($this->cacheDir, 3600, [], true);
        $invalidator = new PageCacheInvalidator($cache, $settings, $contentTypes, $categories, $tags);

        $post = new Post('Pasta Tarifi', new Slug('pasta-tarifi'), 1);
        $post->setContentType('recipe');
        $post->setCategoryIds([3]);
        $post->setTagIds([7]);

        $this->seed($cache, ['/recipe/kategori/pasta', '/recipe/etiket/quick', '/unrelated']);

        $invalidator->forPost($post);

        self::assertNull($cache->get(site_url('/recipe/kategori/pasta')), 'custom category archive must drop');
        self::assertNull($cache->get(site_url('/recipe/etiket/quick')), 'custom tag archive must drop');
        self::assertNotNull($cache->get(site_url('/unrelated')));
    }

    /** @param array<string, string> $values */
    private function settings(array $values): SettingsRepositoryInterface
    {
        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => $values[$key] ?? $default,
        );

        return $settings;
    }

    /** @param string[] $paths */
    private function seed(PageCache $cache, array $paths): void
    {
        foreach ($paths as $path) {
            $cache->put(site_url($path), '<html>cached</html>');
        }
    }
}
