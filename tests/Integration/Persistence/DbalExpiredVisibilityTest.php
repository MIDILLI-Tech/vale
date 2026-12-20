<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Persistence;

use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use Phinx\Config\Config;
use Phinx\Migration\Manager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use ValeApp\Domain\Content\Entity\Post;
use ValeApp\Domain\Shared\ValueObject\Pagination;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Infrastructure\Persistence\DbalPostRepository;
use ValeApp\Infrastructure\Persistence\DbalProductRepository;

/**
 * Expired content must never leak into public reads even when the cron has not
 * flipped its status to "expired" yet. Public queries opt into exclude_expired
 * while admin queries keep seeing the record for review.
 */
final class DbalExpiredVisibilityTest extends TestCase
{
    private static DbalConnection $db;

    public static function setUpBeforeClass(): void
    {
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['DB_NAME']   = sys_get_temp_dir() . '/vl_expired_' . bin2hex(random_bytes(8)) . '.sqlite';
        putenv('DB_DRIVER=sqlite');
        putenv('DB_NAME=' . $_ENV['DB_NAME']);

        if (!defined('VL_DB_PREFIX')) {
            define('VL_DB_PREFIX', 'vl_');
        }

        self::$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $config                                = Config::fromPhp(dirname(__DIR__, 3) . '/phinx.php');
        $environments                          = $config['environments'];
        $environments['default']['connection'] = self::$db->getNativeConnection();
        $config['environments']                = $environments;

        $manager = new Manager($config, new ArrayInput([]), new NullOutput());
        $manager->migrate('default');
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$db)) {
            try {
                self::$db->close();
            } catch (\Throwable) {
            }
        }
    }

    protected function setUp(): void
    {
        self::$db->beginTransaction();
    }

    protected function tearDown(): void
    {
        try {
            self::$db->rollBack();
        } catch (\Throwable) {
        }
    }

    private function posts(): DbalPostRepository
    {
        return new DbalPostRepository(self::$db);
    }

    private function products(): DbalProductRepository
    {
        return new DbalProductRepository(self::$db);
    }

    private function insertPost(string $slug, array $overrides = []): int
    {
        self::$db->insert(VL_DB_PREFIX . 'posts', array_merge([
            'author_id'    => 1,
            'title'        => $slug,
            'slug'         => $slug,
            'content_type' => 'post',
            'status'       => 'published',
        ], $overrides));

        return (int) self::$db->lastInsertId();
    }

    private function insertProduct(string $slug, array $overrides = []): int
    {
        self::$db->insert(VL_DB_PREFIX . 'products', array_merge([
            'name'   => $slug,
            'slug'   => $slug,
            'status' => 'published',
        ], $overrides));

        return (int) self::$db->lastInsertId();
    }

    private function insertCategory(string $slug): int
    {
        self::$db->insert(VL_DB_PREFIX . 'categories', ['name' => $slug, 'slug' => $slug]);

        return (int) self::$db->lastInsertId();
    }

    private function insertTag(string $slug): int
    {
        self::$db->insert(VL_DB_PREFIX . 'tags', ['name' => $slug, 'slug' => $slug]);

        return (int) self::$db->lastInsertId();
    }

    public function testPostListingExcludesExpiredOnlyWhenOptedIn(): void
    {
        $this->insertPost('no-expiry');
        $this->insertPost('future-expiry', ['expires_at' => (new \DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s')]);
        $this->insertPost('past-expiry', ['expires_at' => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')]);

        $publicSlugs = array_map(
            static fn (Post $post): string => (string) $post->getSlug(),
            $this->posts()->findAll(new Pagination(1, 20), ['status' => 'published', 'exclude_expired' => true]),
        );
        sort($publicSlugs);

        self::assertSame(['future-expiry', 'no-expiry'], $publicSlugs);
        self::assertSame(2, $this->posts()->count(['status' => 'published', 'exclude_expired' => true]));
        self::assertSame(3, $this->posts()->count(['status' => 'published']));
    }

    public function testCategoryAndTagListingsExcludeExpiredPosts(): void
    {
        $categoryId = $this->insertCategory('news');
        $tagId      = $this->insertTag('php');

        $liveId    = $this->insertPost('live-news');
        $expiredId = $this->insertPost('expired-news', ['expires_at' => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')]);

        foreach ([$liveId, $expiredId] as $postId) {
            self::$db->insert(VL_DB_PREFIX . 'post_categories', ['post_id' => $postId, 'category_id' => $categoryId]);
            self::$db->insert(VL_DB_PREFIX . 'post_tags', ['post_id' => $postId, 'tag_id' => $tagId]);
        }

        $byCategory = array_map(
            static fn (Post $post): string => (string) $post->getSlug(),
            $this->posts()->findByCategorySlug('news', new Pagination(1, 20)),
        );
        self::assertSame(['live-news'], $byCategory);
        self::assertSame(1, $this->posts()->countByCategorySlug('news'));

        $byTag = array_map(
            static fn (Post $post): string => (string) $post->getSlug(),
            $this->posts()->findByTagSlug('php', new Pagination(1, 20)),
        );
        self::assertSame(['live-news'], $byTag);
        self::assertSame(1, $this->posts()->countByTagSlug('php'));
    }

    public function testFindRelatedExcludesExpiredPosts(): void
    {
        $categoryId = $this->insertCategory('guides');

        $sourceId  = $this->insertPost('source-post');
        $liveId    = $this->insertPost('live-related');
        $expiredId = $this->insertPost('expired-related', ['expires_at' => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')]);

        foreach ([$sourceId, $liveId, $expiredId] as $postId) {
            self::$db->insert(VL_DB_PREFIX . 'post_categories', ['post_id' => $postId, 'category_id' => $categoryId]);
        }

        $source = $this->posts()->findById($sourceId);
        self::assertNotNull($source);

        $related = array_map(
            static fn (Post $post): string => (string) $post->getSlug(),
            $this->posts()->findRelated($source, 10),
        );

        self::assertContains('live-related', $related);
        self::assertNotContains('expired-related', $related);
        self::assertNotContains('source-post', $related);
    }

    public function testPageTreeAndPublishedAuthorsExcludeExpiredContent(): void
    {
        $parent = new Post('Parent', new Slug('parent-page'), 1);
        $parent->setContentType('page');
        $parent->setStatus('published');
        $parent = $this->posts()->save($parent);

        $liveChild = new Post('Live Child', new Slug('live-child'), 1);
        $liveChild->setContentType('page');
        $liveChild->setStatus('published');
        $liveChild->setParentId($parent->getId());
        $this->posts()->save($liveChild);

        $expiredChild = new Post('Expired Child', new Slug('expired-child'), 1);
        $expiredChild->setContentType('page');
        $expiredChild->setStatus('published');
        $expiredChild->setParentId($parent->getId());
        $expiredChild->setExpiresAt(new \DateTimeImmutable('-1 hour'));
        $this->posts()->save($expiredChild);

        $children = array_map(
            static fn (Post $page): string => (string) $page->getSlug(),
            $this->posts()->findPagesByParent($parent->getId()),
        );

        self::assertSame(['live-child'], $children);

        $this->insertPost('author-one-live', ['author_id' => 11]);
        $this->insertPost('author-two-expired', [
            'author_id'  => 12,
            'expires_at' => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s'),
        ]);
        $this->insertPost('author-three-future', [
            'author_id'  => 13,
            'expires_at' => (new \DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s'),
        ]);

        $authorIds = array_column($this->posts()->findPublishedAuthors(), 'id');

        self::assertContains(11, $authorIds);
        self::assertContains(13, $authorIds);
        self::assertNotContains(12, $authorIds);
    }

    public function testProductListingExcludesExpiredOnlyWhenOptedIn(): void
    {
        $this->insertProduct('no-expiry-product');
        $this->insertProduct('future-product', ['expires_at' => (new \DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s')]);
        $this->insertProduct('expired-product', ['expires_at' => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')]);

        $publicSlugs = array_map(
            static fn ($product): string => (string) $product->getSlug(),
            $this->products()->findAll(new Pagination(1, 20), ['status' => 'published', 'exclude_expired' => true]),
        );
        sort($publicSlugs);

        self::assertSame(['future-product', 'no-expiry-product'], $publicSlugs);
        self::assertSame(2, $this->products()->count(['status' => 'published', 'exclude_expired' => true]));
        self::assertSame(3, $this->products()->count(['status' => 'published']));
    }
}
