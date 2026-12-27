<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Admin;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use ValeApp\Application\Shop\ProductImporter;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;

#[CoversNothing]
final class ShopAdminWorkflowTest extends TestCase
{
    private App $app;
    private DbalConnection $db;
    private static string $testDbPath;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vlsaw_' . bin2hex(random_bytes(8)) . '.sqlite';

        $_ENV['APP_KEY']   = bin2hex(random_bytes(32));
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['DB_NAME']   = self::$testDbPath;

        putenv('APP_KEY=' . $_ENV['APP_KEY']);
        putenv('DB_DRIVER=sqlite');
        putenv('DB_NAME=' . self::$testDbPath);

        $phinxApp = new \Phinx\Console\PhinxApplication();
        $wrapper  = new \Phinx\Wrapper\TextWrapper($phinxApp, [
            'configuration' => dirname(__DIR__, 3) . '/phinx.php',
            'environment'   => 'default',
        ]);
        $wrapper->getMigrate();
        $wrapper->getSeed();
    }

    public static function tearDownAfterClass(): void
    {
        gc_collect_cycles();
        clearstatcache();

        @unlink(self::$testDbPath);
        @unlink(self::$testDbPath . '-wal');
        @unlink(self::$testDbPath . '-shm');
    }

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        /** @var App $app */
        $app       = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->app = $app;
        $this->db  = $app->getContainer()->get(DbalConnection::class);

        $this->db->insert(VL_DB_PREFIX . 'users', [
            'email'    => bin2hex(random_bytes(4)) . '@example.com',
            'password' => 'unused',
            'name'     => 'Admin',
        ]);
        $_SESSION = [
            'user_id'      => (int) $this->db->lastInsertId(),
            'user_role'    => 'super_admin',
            '_csrf_tokens' => 'form-csrf',
        ];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    /** @param array<string, mixed> $body */
    private function send(string $method, string $path, array $body = [], string $referer = ''): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, 'http://localhost' . $path)
            ->withHeader('X-CSRF-Token', 'form-csrf')
            ->withParsedBody($body);
        if ($referer !== '') {
            $request = $request->withHeader('Referer', $referer);
        }

        return $this->app->handle($request);
    }

    /** @param array<string, mixed> $values */
    private function insert(string $table, array $values): int
    {
        $this->db->insert(VL_DB_PREFIX . $table, $values);

        return (int) $this->db->lastInsertId();
    }

    /** @return array<string, mixed> */
    private function row(string $table, int $id): array
    {
        return $this->db->fetchAssociative('SELECT * FROM ' . VL_DB_PREFIX . $table . ' WHERE id = ?', [$id]) ?: [];
    }

    private function product(string $slug): int
    {
        return $this->insert('products', ['name' => $slug, 'slug' => $slug, 'price' => 10, 'status' => 'published', 'type' => 'variable']);
    }

    public function testAnImportWithAFewFieldsKeepsTheRestOfTheVariation(): void
    {
        $productId = $this->product('import-shirt');
        $mediaId   = $this->insert('media', [
            'user_id'     => $_SESSION['user_id'], 'filename' => 'manual.pdf', 'original_name' => 'manual.pdf',
            'path'        => 'manual.pdf', 'mime_type' => 'application/pdf', 'size' => 1,
        ]);
        $withSku = $this->insert('product_variations', [
            'product_id' => $productId, 'sku' => 'IMP-S', 'attributes' => '{"Size":"S"}', 'price' => 10,
            'weight'     => 1.5, 'image_id' => $mediaId, 'download_file_id' => $mediaId, 'batch_number' => 'B1',
        ]);
        $withoutSku = $this->insert('product_variations', [
            'product_id' => $productId, 'attributes' => '{"Size":"L"}', 'price' => 10, 'weight' => 2.5,
        ]);
        $this->insert('product_variation_download_files', ['variation_id' => $withSku, 'media_id' => $mediaId, 'sort_order' => 0]);

        $file = sys_get_temp_dir() . '/vlimp_' . bin2hex(random_bytes(6)) . '.csv';
        $json = (string) json_encode([
            ['sku' => 'IMP-S', 'attributes' => ['Size' => 'S'], 'price' => 12, 'image_url' => null, 'download_files' => []],
            ['attributes' => ['Size' => 'L'], 'price' => 13],
        ]);
        file_put_contents($file, "Name,Slug,SKU,Price,Type,Variations\nimport-shirt,import-shirt,IMP,10,variable,\"" . str_replace('"', '""', $json) . "\"\n");
        $result = $this->app->getContainer()->get(ProductImporter::class)->importProducts($file, false, false, true);
        unlink($file);

        self::assertTrue($result['success'], (string) json_encode($result));
        $first = $this->row('product_variations', $withSku);
        self::assertEquals(12, $first['price']);
        self::assertEquals(1.5, $first['weight']);
        self::assertSame('B1', $first['batch_number']);
        self::assertSame($mediaId, (int) $first['image_id']);
        self::assertSame($mediaId, (int) $first['download_file_id']);
        self::assertSame(1, (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'product_variation_download_files WHERE variation_id = ?',
            [$withSku],
        ));
        $second = $this->row('product_variations', $withoutSku);
        self::assertEquals(13, $second['price'] ?? null);
        self::assertEquals(2.5, $second['weight']);
    }

    public function testTheCouponPreviewMatchesWhatTheOrderWillGet(): void
    {
        $eligible = $this->product('coupon-yes');
        $other    = $this->product('coupon-no');
        $this->insert('coupons', [
            'code'                => 'ONLYYES', 'type' => 'percent', 'amount' => 10, 'enabled' => 1,
            'allowed_product_ids' => (string) $eligible, 'allowed_emails' => 'vip@example.com',
        ]);
        $preview = fn (array $items, string $email): array => (array) json_decode((string) $this->send(
            'POST',
            '/admin/orders/coupon-preview',
            ['code' => 'ONLYYES', 'subtotal' => '150', 'email' => $email, 'items' => $items],
        )->getBody(), true);

        $line  = ['product_id' => $eligible, 'variation_id' => '', 'price' => '50', 'qty' => '1'];
        $mixed = [$line, ['product_id' => $other, 'variation_id' => '', 'price' => '100', 'qty' => '1']];

        self::assertEquals(5, $preview($mixed, 'VIP@example.com')['discount']);
        self::assertFalse($preview($mixed, 'someone@example.com')['valid']);
        self::assertFalse($preview([$mixed[1]], 'vip@example.com')['valid']);
    }

    public function testBulkActionsReturnToTheAdminPageTheyCameFrom(): void
    {
        $formId = $this->insert('forms', ['name' => 'Back', 'slug' => 'back-' . bin2hex(random_bytes(3)), 'fields' => '[]', 'settings' => '{}']);
        $subId  = $this->insert('form_submissions', ['form_id' => $formId, 'data' => '{}']);
        $page   = admin_url('/forms/' . $formId . '/submissions') . '?page=2';
        $body   = ['ids' => json_encode([$subId]), 'action' => 'mark-read'];

        $location = fn (string $referer): string => $this->send('POST', '/admin/bulk/submissions', $body, $referer)->getHeaderLine('Location');

        self::assertSame($page, $location('http://localhost' . $page));
        self::assertSame(admin_url('/forms'), $location('https://evil.example' . $page));
        self::assertSame(admin_url('/forms'), $location('http://localhost' . admin_url('/../submissions')));
    }

    public function testSaleDatesAcceptSecondsAndAreCheckedOnVariations(): void
    {
        $id   = $this->product('dated');
        $body = ['name' => 'dated', 'slug' => 'dated', 'price' => '10', 'type' => 'simple', 'status' => 'published', 'language' => 'en'];

        $this->send('PUT', '/admin/products/' . $id, $body + ['sale_price' => '8', 'sale_price_start' => '2027-01-02T03:04:05']);
        self::assertSame('2027-01-02 03:04:05', $this->row('products', $id)['sale_price_start']);

        $this->send('PUT', '/admin/products/' . $id, ['price' => '11', 'variations' => [['price' => '1', 'sale_price_end' => '2027-02-31T10:00']]] + $body);
        self::assertEquals(10, $this->row('products', $id)['price'], 'An unreadable variation date must stop the save.');
    }

    public function testTheOriginalPageWinsWhenATranslationSharesItsSlug(): void
    {
        $page = ['author_id' => $_SESSION['user_id'], 'title' => 'Shared', 'slug' => 'shared-slug', 'content_type' => 'page', 'status' => 'published'];

        // The translation is stored first, as after an import.
        $translation = $this->insert('posts', $page + ['language' => 'de']);
        $original    = $this->insert('posts', $page + ['language' => 'tr']);
        $this->db->update(VL_DB_PREFIX . 'posts', ['translation_of' => $original], ['id' => $translation]);

        $posts = $this->app->getContainer()->get(PostRepositoryInterface::class);

        self::assertSame($original, $posts->findPageByPath('shared-slug')?->getId());
        self::assertSame($translation, $posts->findPageByPath('shared-slug', 'de')?->getId());
    }
}
