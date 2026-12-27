<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditPersistence;

use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use Phinx\Config\Config;
use Phinx\Migration\Manager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use ValeApp\Domain\Shared\ValueObject\Pagination;
use ValeApp\Infrastructure\Persistence\DbalAutomationRepository;
use ValeApp\Infrastructure\Persistence\DbalCampaignRepository;
use ValeApp\Infrastructure\Persistence\DbalCategoryRepository;
use ValeApp\Infrastructure\Persistence\DbalDownloadRepository;
use ValeApp\Infrastructure\Persistence\DbalMediaRepository;
use ValeApp\Infrastructure\Persistence\DbalOrderRepository;
use ValeApp\Infrastructure\Persistence\DbalPostRepository;
use ValeApp\Infrastructure\Persistence\DbalProductRepository;
use ValeApp\Infrastructure\Persistence\DbalRoleRepository;
use ValeApp\Infrastructure\Persistence\DbalSubscriberRepository;
use ValeApp\Infrastructure\Persistence\DbalTagRepository;
use ValeApp\Infrastructure\Persistence\DbalUserRepository;
use ValeApp\Infrastructure\Persistence\DbalWithdrawalRequestRepository;
use ValeApp\Infrastructure\Security\Encrypter;

final class DbalPersistenceAuditTest extends TestCase
{
    private static DbalConnection $db;

    public static function setUpBeforeClass(): void
    {
        $dbFile = sys_get_temp_dir() . '/vl_persaudit_' . bin2hex(random_bytes(8)) . '.sqlite';

        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['DB_NAME']   = $dbFile;
        putenv('DB_DRIVER=sqlite');
        putenv('DB_NAME=' . $dbFile);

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

    private function table(string $name): string
    {
        return VL_DB_PREFIX . $name;
    }

    private function insertOrder(string $number, string $status, ?string $email = null, array $extra = []): int
    {
        self::$db->insert($this->table('orders'), array_merge([
            'order_number' => $number,
            'status'       => $status,
            'billing'      => $email !== null ? json_encode(['email' => $email]) : null,
            'total'        => '10.00',
        ], $extra));

        return (int) self::$db->lastInsertId();
    }

    private function insertUser(string $email, string $name): int
    {
        self::$db->insert($this->table('users'), [
            'email'    => $email,
            'password' => 'hashed',
            'name'     => $name,
        ]);

        return (int) self::$db->lastInsertId();
    }

    private function insertSubscriber(string $email, array $extra = []): int
    {
        self::$db->insert($this->table('newsletter_subscribers'), array_merge([
            'email'  => $email,
            'name'   => '',
            'status' => 'active',
            'tier'   => 'free',
            'token'  => bin2hex(random_bytes(16)),
        ], $extra));

        return (int) self::$db->lastInsertId();
    }

    private function insertPost(string $slug, array $overrides = []): int
    {
        self::$db->insert($this->table('posts'), array_merge([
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
        self::$db->insert($this->table('products'), array_merge([
            'name'   => $slug,
            'slug'   => $slug,
            'status' => 'published',
        ], $overrides));

        return (int) self::$db->lastInsertId();
    }

    private function insertCategory(string $slug, array $overrides = []): int
    {
        self::$db->insert($this->table('categories'), array_merge([
            'name' => $slug,
            'slug' => $slug,
        ], $overrides));

        return (int) self::$db->lastInsertId();
    }

    private function insertTag(string $slug, array $overrides = []): int
    {
        self::$db->insert($this->table('tags'), array_merge([
            'name' => $slug,
            'slug' => $slug,
        ], $overrides));

        return (int) self::$db->lastInsertId();
    }

    private function insertMedia(string $path): int
    {
        self::$db->insert($this->table('media'), [
            'user_id'       => 1,
            'filename'      => basename($path),
            'original_name' => basename($path),
            'mime_type'     => 'application/octet-stream',
            'size'          => 100,
            'path'          => $path,
        ]);

        return (int) self::$db->lastInsertId();
    }

    private function insertCampaign(string $subject): int
    {
        self::$db->insert($this->table('newsletter_campaigns'), [
            'subject'   => $subject,
            'body_html' => '<p>Hello</p>',
        ]);

        return (int) self::$db->lastInsertId();
    }

    private function countRows(string $table, array $where): int
    {
        return (int) self::$db->fetchOne(
            'SELECT COUNT(*) FROM ' . $this->table($table) . ' WHERE ' . implode(' AND ', array_map(static fn (string $c): string => $c . ' = ?', array_keys($where))),
            array_values($where),
        );
    }

    // ── Download grants ─────────────────────────────────────────────

    public function testDownloadGrantLookupAcceptsPlaintextToken(): void
    {
        $repo  = new DbalDownloadRepository(self::$db);
        $token = bin2hex(random_bytes(32));
        $repo->createGrant([
            'order_id'         => 1,
            'order_item_index' => 0,
            'product_id'       => 1,
            'product_name'     => 'Ebook',
            'token'            => $token,
            'source_type'      => 'internal',
            'source_file_id'   => 1,
            'download_limit'   => 3,
        ]);

        $grant = $repo->findGrantByToken($token);

        self::assertNotNull($grant, 'A download link must resolve with the plaintext token from its URL.');
        self::assertSame('Ebook', $grant['product_name']);
    }

    public function testRegeneratedDownloadTokenWorksWithPlaintextLookup(): void
    {
        $repo  = new DbalDownloadRepository(self::$db);
        $grant = $repo->createGrant([
            'order_id'         => 1,
            'order_item_index' => 0,
            'product_id'       => 1,
            'product_name'     => 'Ebook',
            'token'            => bin2hex(random_bytes(32)),
            'source_type'      => 'internal',
            'source_file_id'   => 1,
            'download_limit'   => 3,
        ]);

        $fresh = $repo->regenerateToken($grant);
        self::assertNotNull($repo->findGrantByToken($fresh));
    }

    // ── Paid-order checks ───────────────────────────────────────────

    public function testHasPaidOrdersByEmailExcludesOnHoldOrders(): void
    {
        $repo = new DbalOrderRepository(self::$db);
        $this->insertOrder('ORD-HOLD-1', 'on-hold', 'hold@example.com');
        $this->insertOrder('ORD-PAID-1', 'processing', 'paid@example.com');

        self::assertFalse($repo->hasPaidOrdersByEmail('hold@example.com'), 'An unpaid on-hold order is not a paid order.');
        self::assertTrue($repo->hasPaidOrdersByEmail('paid@example.com'));
    }

    public function testHasPurchasedProductExcludesOnHoldOrders(): void
    {
        $repo   = new DbalOrderRepository(self::$db);
        $holdId = $this->insertOrder('ORD-HOLD-2', 'on-hold', 'buyer@example.com');
        self::$db->insert($this->table('order_items'), [
            'order_id'   => $holdId,
            'product_id' => 99,
            'name'       => 'Course',
            'quantity'   => 1,
            'price'      => '10.00',
            'subtotal'   => '10.00',
            'total'      => '10.00',
        ]);

        self::assertFalse($repo->hasPurchasedProduct('buyer@example.com', 99), 'An unpaid on-hold order does not grant purchased access.');

        $paidId = $this->insertOrder('ORD-PAID-2', 'completed', 'buyer2@example.com');
        self::$db->insert($this->table('order_items'), [
            'order_id'   => $paidId,
            'product_id' => 99,
            'name'       => 'Course',
            'quantity'   => 1,
            'price'      => '10.00',
            'subtotal'   => '10.00',
            'total'      => '10.00',
        ]);
        self::assertTrue($repo->hasPurchasedProduct('buyer2@example.com', 99));
    }

    // ── Expired content in usage counters ───────────────────────────

    public function testCategoryUsageCountsIgnoreExpiredPosts(): void
    {
        $categoryId = $this->insertCategory('news');
        $expiredId  = $this->insertPost('old-news', ['expires_at' => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')]);
        $liveId     = $this->insertPost('new-news');
        self::$db->insert($this->table('post_categories'), ['post_id' => $expiredId, 'category_id' => $categoryId]);
        self::$db->insert($this->table('post_categories'), ['post_id' => $liveId, 'category_id' => $categoryId]);

        $counts = (new DbalCategoryRepository(self::$db))->getUsageCounts('post');

        self::assertSame(1, $counts[$categoryId] ?? 0, 'Expired posts must not keep a category visible.');
    }

    public function testTagUsageCountsIgnoreExpiredPosts(): void
    {
        $tagId     = $this->insertTag('php');
        $expiredId = $this->insertPost('old-php', ['expires_at' => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')]);
        self::$db->insert($this->table('post_tags'), ['post_id' => $expiredId, 'tag_id' => $tagId]);

        $counts = (new DbalTagRepository(self::$db))->getUsageCounts('post');

        self::assertSame(0, $counts[$tagId] ?? 0, 'Expired posts must not keep a tag visible.');
    }

    // ── Language fallback ───────────────────────────────────────────

    public function testExpiredPostTranslationDoesNotHideOriginalFallback(): void
    {
        $original = $this->insertPost('about', ['content_type' => 'page', 'language' => 'en', 'title' => 'About']);
        $this->insertPost('about-de', [
            'content_type'   => 'page',
            'language'       => 'de',
            'title'          => 'Ueber',
            'translation_of' => $original,
            'expires_at'     => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s'),
        ]);

        $pages = (new DbalPostRepository(self::$db))->findPagesByParent(null, [
            'language'          => 'de',
            'language_fallback' => true,
        ]);

        self::assertSame(['about'], array_map(static fn ($p): string => (string) $p->getSlug(), $pages));
    }

    public function testDraftProductTranslationDoesNotHideOriginalFallback(): void
    {
        $original = $this->insertProduct('green-tea', ['language' => 'en', 'name' => 'Green Tea']);
        $this->insertProduct('gruener-tee', [
            'language'       => 'de',
            'name'           => 'Gruener Tee',
            'status'         => 'draft',
            'translation_of' => $original,
        ]);

        $repo    = new DbalProductRepository(self::$db);
        $filters = ['language' => 'de', 'language_fallback' => true, 'status' => 'published'];
        $items   = $repo->findAll(new Pagination(1, 20), $filters);

        self::assertSame(['green-tea'], array_map(static fn ($p): string => (string) $p->getSlug(), $items));
        self::assertSame(1, $repo->count($filters));
    }

    // ── LIKE wildcard escaping ──────────────────────────────────────

    public function testUserSearchTreatsLikeWildcardsLiterally(): void
    {
        $this->insertUser('alpha@example.com', 'Alpha');
        $this->insertUser('beta@example.com', 'Beta');
        $repo = new DbalUserRepository(self::$db, new Encrypter(str_repeat('a', 64)));

        self::assertSame(0, $repo->count(['search' => '%']), 'A percent sign must not match every user.');
        self::assertSame(0, $repo->count(['search' => '_']), 'An underscore must not match every user.');
    }

    public function testSubscriberSearchTreatsLikeWildcardsLiterally(): void
    {
        $this->insertSubscriber('alpha@example.com');
        $this->insertSubscriber('beta@example.com');
        $repo = new DbalSubscriberRepository(self::$db);

        self::assertSame(0, $repo->count(['search' => '%']));
        self::assertSame(0, $repo->count(['search' => '_']));
    }

    public function testOrderSearchTreatsLikeWildcardsLiterally(): void
    {
        $this->insertOrder('ORD-AAA-1', 'completed');
        $this->insertOrder('ORD-BBB-2', 'completed');
        $repo = new DbalOrderRepository(self::$db);

        self::assertSame(0, $repo->count(['search' => '%']));
        self::assertSame(0, $repo->count(['search' => '_']));
    }

    public function testCampaignSearchTreatsLikeWildcardsLiterally(): void
    {
        $this->insertCampaign('Spring sale');
        $this->insertCampaign('Summer sale');
        $repo = new DbalCampaignRepository(self::$db);

        self::assertSame(0, $repo->count('%'));
        self::assertSame([], $repo->findAll(new Pagination(1, 20), '%'));
    }

    public function testCampaignRecipientSearchTreatsLikeWildcardsLiterally(): void
    {
        $campaignId = $this->insertCampaign('Spring sale');
        $subId      = $this->insertSubscriber('alpha@example.com');
        self::$db->insert($this->table('newsletter_campaign_recipients'), [
            'campaign_id'    => $campaignId,
            'subscriber_id'  => $subId,
            'tracking_token' => bin2hex(random_bytes(16)),
        ]);
        $repo = new DbalCampaignRepository(self::$db);

        self::assertSame([], $repo->findRecipientsByCampaignId($campaignId, new Pagination(1, 20), '%'));
        self::assertSame(0, $repo->countRecipientsByCampaignId($campaignId, '%'));
    }

    public function testWithdrawalSearchTreatsLikeWildcardsLiterally(): void
    {
        foreach (['WD-AAA-1', 'WD-BBB-2'] as $i => $reference) {
            self::$db->insert($this->table('withdrawal_requests'), [
                'order_number'   => 'ORD-' . $i,
                'customer_email' => 'customer' . $i . '@example.com',
                'reference'      => $reference,
            ]);
        }
        $repo = new DbalWithdrawalRequestRepository(self::$db);

        self::assertSame(0, $repo->count(['search' => '%']));
        self::assertSame(0, $repo->count(['search' => '_']));
    }

    public function testTagSearchTreatsLikeWildcardsLiterally(): void
    {
        $this->insertTag('alpha');
        $this->insertTag('beta');
        $repo = new DbalTagRepository(self::$db);

        self::assertSame(0, $repo->count(null, null, false, '%'));
        self::assertSame([], $repo->findAllWithUsageCount(null, null, null, false, '%'));
    }

    public function testSubscriberLookupFindsMixedCaseLegacyEmail(): void
    {
        $this->insertSubscriber('Legacy.Mixed@Example.com');
        $repo = new DbalSubscriberRepository(self::$db);

        self::assertNotNull($repo->findByEmail('legacy.mixed@example.com'));
    }

    // ── SQLite (FK enforcement off) child-row cleanup ───────────────

    public function testRoleDeleteRemovesPivotRowsOnSqlite(): void
    {
        self::$db->insert($this->table('roles'), ['slug' => 'auditor', 'name' => 'Auditor']);
        $roleId = (int) self::$db->lastInsertId();
        self::$db->insert($this->table('permissions'), ['slug' => 'audit.view', 'name' => 'Audit View']);
        $permId = (int) self::$db->lastInsertId();
        $userId = $this->insertUser('auditor@example.com', 'Auditor');
        self::$db->insert($this->table('role_permissions'), ['role_id' => $roleId, 'permission_id' => $permId]);
        self::$db->insert($this->table('user_roles'), ['role_id' => $roleId, 'user_id' => $userId]);

        (new DbalRoleRepository(self::$db))->delete($roleId);

        self::assertSame(0, $this->countRows('role_permissions', ['role_id' => $roleId]));
        self::assertSame(0, $this->countRows('user_roles', ['role_id' => $roleId]));
    }

    public function testProductDeleteRemovesRelatedRowsOnSqlite(): void
    {
        $mediaId    = $this->insertMedia('uploads/audit-product.pdf');
        $categoryId = 7;
        $productId  = $this->insertProduct('audit-product');
        self::$db->insert($this->table('product_variations'), ['product_id' => $productId, 'price' => '5.00']);
        $variationId = (int) self::$db->lastInsertId();
        self::$db->insert($this->table('product_images'), ['product_id' => $productId, 'media_id' => $mediaId]);
        self::$db->insert($this->table('product_download_files'), ['product_id' => $productId, 'media_id' => $mediaId]);
        self::$db->insert($this->table('product_variation_download_files'), ['variation_id' => $variationId, 'media_id' => $mediaId]);
        self::$db->insert($this->table('product_to_categories'), ['product_id' => $productId, 'category_id' => $categoryId]);
        self::$db->insert($this->table('product_price_history'), ['product_id' => $productId, 'price' => '5.00', 'recorded_at' => '2026-01-01 00:00:00']);
        self::$db->insert($this->table('product_votes'), ['product_id' => $productId, 'session_id' => 'sess', 'rating' => 5]);

        (new DbalProductRepository(self::$db))->delete($productId);

        self::assertSame(0, $this->countRows('products', ['id' => $productId]));
        self::assertSame(0, $this->countRows('product_variations', ['product_id' => $productId]));
        self::assertSame(0, $this->countRows('product_variation_download_files', ['variation_id' => $variationId]));
        self::assertSame(0, $this->countRows('product_images', ['product_id' => $productId]));
        self::assertSame(0, $this->countRows('product_download_files', ['product_id' => $productId]));
        self::assertSame(0, $this->countRows('product_to_categories', ['product_id' => $productId]));
        self::assertSame(0, $this->countRows('product_price_history', ['product_id' => $productId]));
        self::assertSame(0, $this->countRows('product_votes', ['product_id' => $productId]));
    }

    public function testCategoryDeleteReparentsChildrenAndRemovesPivots(): void
    {
        $grandparent = $this->insertCategory('root');
        $parent      = $this->insertCategory('parent', ['parent_id' => $grandparent]);
        $child       = $this->insertCategory('child', ['parent_id' => $parent]);
        $translation = $this->insertCategory('parent-de', ['translation_of' => $parent, 'language' => 'de']);
        $postId      = $this->insertPost('cat-post');
        self::$db->insert($this->table('post_categories'), ['post_id' => $postId, 'category_id' => $parent]);

        (new DbalCategoryRepository(self::$db))->delete($parent);

        self::assertSame($grandparent, (int) self::$db->fetchOne('SELECT parent_id FROM ' . $this->table('categories') . ' WHERE id = ?', [$child]));
        self::assertNull(self::$db->fetchOne('SELECT translation_of FROM ' . $this->table('categories') . ' WHERE id = ?', [$translation]));
        self::assertSame(0, $this->countRows('post_categories', ['category_id' => $parent]));
    }

    public function testTagDeleteRemovesPostLinksAndClearsTranslationReference(): void
    {
        $tag         = $this->insertTag('original');
        $translation = $this->insertTag('original-de', ['translation_of' => $tag, 'language' => 'de']);
        $postId      = $this->insertPost('tag-post');
        self::$db->insert($this->table('post_tags'), ['post_id' => $postId, 'tag_id' => $tag]);

        (new DbalTagRepository(self::$db))->delete($tag);

        self::assertSame(0, $this->countRows('post_tags', ['tag_id' => $tag]));
        self::assertNull(self::$db->fetchOne('SELECT translation_of FROM ' . $this->table('tags') . ' WHERE id = ?', [$translation]));
    }

    public function testSubscriberDeleteRemovesOwnedRows(): void
    {
        $subscriberId = $this->insertSubscriber('owned@example.com');
        self::$db->insert($this->table('newsletter_subscriber_tags'), ['subscriber_id' => $subscriberId, 'tag' => 'promo']);
        $campaignId = $this->insertCampaign('Campaign');
        self::$db->insert($this->table('newsletter_campaign_recipients'), [
            'campaign_id'    => $campaignId,
            'subscriber_id'  => $subscriberId,
            'tracking_token' => bin2hex(random_bytes(16)),
        ]);
        self::$db->insert($this->table('automation_sequences'), ['name' => 'Welcome']);
        $sequenceId = (int) self::$db->lastInsertId();
        self::$db->insert($this->table('automation_enrollments'), ['sequence_id' => $sequenceId, 'subscriber_id' => $subscriberId]);

        (new DbalSubscriberRepository(self::$db))->delete($subscriberId);

        self::assertSame(0, $this->countRows('newsletter_subscriber_tags', ['subscriber_id' => $subscriberId]));
        self::assertSame(0, $this->countRows('newsletter_campaign_recipients', ['subscriber_id' => $subscriberId]));
        self::assertSame(0, $this->countRows('automation_enrollments', ['subscriber_id' => $subscriberId]));
    }

    public function testCampaignDeleteRemovesRecipients(): void
    {
        $campaignId = $this->insertCampaign('Campaign');
        $subId      = $this->insertSubscriber('recipient@example.com');
        self::$db->insert($this->table('newsletter_campaign_recipients'), [
            'campaign_id'    => $campaignId,
            'subscriber_id'  => $subId,
            'tracking_token' => bin2hex(random_bytes(16)),
        ]);

        (new DbalCampaignRepository(self::$db))->delete($campaignId);

        self::assertSame(0, $this->countRows('newsletter_campaign_recipients', ['campaign_id' => $campaignId]));
    }

    public function testAutomationSequenceDeleteRemovesStepsAndEnrollments(): void
    {
        self::$db->insert($this->table('automation_sequences'), ['name' => 'Welcome']);
        $sequenceId = (int) self::$db->lastInsertId();
        self::$db->insert($this->table('automation_steps'), ['sequence_id' => $sequenceId, 'subject' => 'Hi', 'body_html' => '<p>Hi</p>']);
        $subId = $this->insertSubscriber('auto@example.com');
        self::$db->insert($this->table('automation_enrollments'), ['sequence_id' => $sequenceId, 'subscriber_id' => $subId]);

        (new DbalAutomationRepository(self::$db))->deleteSequence($sequenceId);

        self::assertSame(0, $this->countRows('automation_steps', ['sequence_id' => $sequenceId]));
        self::assertSame(0, $this->countRows('automation_enrollments', ['sequence_id' => $sequenceId]));
    }

    public function testPostDeleteRemovesRevisions(): void
    {
        $postId = $this->insertPost('revision-post');
        self::$db->insert($this->table('revisions'), ['post_id' => $postId, 'author_id' => 1, 'title' => 'v1', 'revision_number' => 1]);

        (new DbalPostRepository(self::$db))->delete($postId);

        self::assertSame(0, $this->countRows('revisions', ['post_id' => $postId]));
    }

    public function testOrderDeleteRemovesLogsAndDownloadGrants(): void
    {
        $orderId = $this->insertOrder('ORD-DEL-1', 'completed');
        self::$db->insert($this->table('order_items'), ['order_id' => $orderId, 'name' => 'Item', 'price' => '10.00', 'subtotal' => '10.00', 'total' => '10.00']);
        self::$db->insert($this->table('order_logs'), ['order_id' => $orderId, 'event' => 'created']);
        self::$db->insert($this->table('order_downloads'), [
            'order_id'         => $orderId,
            'order_item_index' => 0,
            'product_id'       => 1,
            'product_name'     => 'Ebook',
            'token'            => hash('sha256', bin2hex(random_bytes(16))),
            'source_type'      => 'internal',
            'download_limit'   => 1,
        ]);

        (new DbalOrderRepository(self::$db))->delete($orderId);

        self::assertSame(0, $this->countRows('orders', ['id' => $orderId]));
        self::assertSame(0, $this->countRows('order_items', ['order_id' => $orderId]));
        self::assertSame(0, $this->countRows('order_logs', ['order_id' => $orderId]));
        self::assertSame(0, $this->countRows('order_downloads', ['order_id' => $orderId]));
    }

    public function testMediaDeleteCleansProductReferences(): void
    {
        $mediaId    = $this->insertMedia('uploads/audit-media.jpg');
        $productId  = $this->insertProduct('media-product', ['featured_image_id' => $mediaId]);
        $categoryId = 3;
        self::$db->insert($this->table('product_images'), ['product_id' => $productId, 'media_id' => $mediaId]);
        self::$db->insert($this->table('product_download_files'), ['product_id' => $productId, 'media_id' => $mediaId]);
        self::$db->insert($this->table('product_variations'), ['product_id' => $productId, 'price' => '5.00', 'image_id' => $mediaId]);
        $variationId = (int) self::$db->lastInsertId();
        self::$db->insert($this->table('product_variation_download_files'), ['variation_id' => $variationId, 'media_id' => $mediaId]);
        self::$db->insert($this->table('product_categories'), ['name' => 'Cat', 'slug' => 'cat', 'image_id' => $mediaId]);
        self::$db->insert($this->table('seo_meta'), ['entity_type' => 'post', 'entity_id' => 1, 'og_image_id' => $mediaId]);

        (new DbalMediaRepository(self::$db))->delete($mediaId);

        self::assertSame(0, $this->countRows('media', ['id' => $mediaId]));
        self::assertSame(0, $this->countRows('product_images', ['media_id' => $mediaId]));
        self::assertSame(0, $this->countRows('product_download_files', ['media_id' => $mediaId]));
        self::assertSame(0, $this->countRows('product_variation_download_files', ['media_id' => $mediaId]));
        self::assertNull(self::$db->fetchOne('SELECT featured_image_id FROM ' . $this->table('products') . ' WHERE id = ?', [$productId]));
        self::assertNull(self::$db->fetchOne('SELECT image_id FROM ' . $this->table('product_variations') . ' WHERE id = ?', [$variationId]));
        self::assertNull(self::$db->fetchOne('SELECT image_id FROM ' . $this->table('product_categories') . " WHERE slug = 'cat'"));
        self::assertNull(self::$db->fetchOne('SELECT og_image_id FROM ' . $this->table('seo_meta') . ' WHERE entity_id = 1'));
    }

    public function testMediaReferenceChecksIncludeProductDownloadColumns(): void
    {
        $mediaId   = $this->insertMedia('uploads/audit-download.pdf');
        $productId = $this->insertProduct('download-product', ['download_file_id' => $mediaId]);
        self::$db->insert($this->table('product_variations'), ['product_id' => $productId, 'price' => '5.00', 'download_file_id' => $mediaId]);
        $repo = new DbalMediaRepository(self::$db);

        $referenced = $repo->findReferencedIds();
        self::assertArrayHasKey($mediaId, $referenced, 'A download file wired straight to a product or variation is referenced.');

        $unused = $repo->findUnused();
        self::assertArrayNotHasKey($mediaId, $unused, 'Cleanup must not delete a product download file.');
    }

    public function testUserDeleteRemovesRoleAssignments(): void
    {
        $userId = $this->insertUser('role-user@example.com', 'Role User');
        self::$db->insert($this->table('roles'), ['slug' => 'subscriber', 'name' => 'Subscriber']);
        $roleId = (int) self::$db->lastInsertId();
        self::$db->insert($this->table('user_roles'), ['role_id' => $roleId, 'user_id' => $userId]);

        (new DbalUserRepository(self::$db, new Encrypter(str_repeat('a', 64))))->delete($userId);

        self::assertSame(0, $this->countRows('user_roles', ['user_id' => $userId]));
    }
}
