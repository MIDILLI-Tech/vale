<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditAdminSystem;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use ValeApp\Domain\Shop\Entity\Coupon;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Repository\CouponRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;

#[CoversNothing]
final class ApiAuditTest extends TestCase
{
    private App $app;
    private DbalConnection $db;
    private static string $dbPath;
    private static bool $createdTaxonomy = false;
    private string $uid;
    private string $token;

    public static function setUpBeforeClass(): void
    {
        self::$dbPath = sys_get_temp_dir() . '/vl_audit_api_' . bin2hex(random_bytes(8)) . '.sqlite';

        $_ENV['APP_KEY']   = bin2hex(random_bytes(32));
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['DB_NAME']   = self::$dbPath;
        putenv('APP_KEY=' . $_ENV['APP_KEY']);
        putenv('DB_DRIVER=sqlite');
        putenv('DB_NAME=' . self::$dbPath);

        $wrapper = new \Phinx\Wrapper\TextWrapper(new \Phinx\Console\PhinxApplication(), [
            'configuration' => dirname(__DIR__, 3) . '/phinx.php',
            'environment'   => 'default',
        ]);
        $wrapper->getMigrate();

        $taxonomy = dirname(__DIR__, 3) . '/resources/google-taxonomy.json';
        if (!file_exists($taxonomy)) {
            file_put_contents($taxonomy, json_encode(['Apparel', 'Electronics']));
            self::$createdTaxonomy = true;
        }
    }

    public static function tearDownAfterClass(): void
    {
        gc_collect_cycles();
        clearstatcache();
        @unlink(self::$dbPath);
        @unlink(self::$dbPath . '-wal');
        @unlink(self::$dbPath . '-shm');
        if (self::$createdTaxonomy) {
            @unlink(dirname(__DIR__, 3) . '/resources/google-taxonomy.json');
        }
    }

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [];

        $this->app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->db  = $this->app->getContainer()->get(DbalConnection::class);

        $this->uid   = bin2hex(random_bytes(4));
        $this->token = 'tok-' . bin2hex(random_bytes(8));

        $this->db->insert(VL_DB_PREFIX . 'users', [
            'email'     => 'api-' . $this->uid . '@example.com',
            'password'  => 'x',
            'name'      => 'API Audit',
            'is_active' => 1,
        ]);
        $userId = (int) $this->db->lastInsertId();
        if ($this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . "roles WHERE slug = 'super_admin'") === false) {
            $this->db->insert(VL_DB_PREFIX . 'roles', ['slug' => 'super_admin', 'name' => 'Super Admin', 'created_at' => date('Y-m-d H:i:s')]);
        }
        $this->db->executeStatement(
            'INSERT INTO ' . VL_DB_PREFIX . 'user_roles (user_id, role_id, created_at) SELECT ?, id, CURRENT_TIMESTAMP FROM '
            . VL_DB_PREFIX . "roles WHERE slug = 'super_admin'",
            [$userId],
        );

        $this->db->insert(VL_DB_PREFIX . 'api_tokens', [
            'user_id'   => $userId,
            'name'      => 'Audit token',
            'token'     => hash('sha256', $this->token),
            'abilities' => '*',
        ]);
    }

    /** @param array<string, mixed>|null $body */
    private function api(string $method, string $path, ?array $body = null, array $query = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, $path, [
                'REMOTE_ADDR' => '198.51.' . random_int(100, 250) . '.' . random_int(1, 254),
            ])
            ->withHeader('Authorization', 'Bearer ' . $this->token)
            ->withHeader('Content-Type', 'application/json');
        if ($query !== []) {
            $request = $request->withQueryParams($query);
        }
        if ($body !== null) {
            $request->getBody()->write((string) json_encode($body));
            $request->getBody()->rewind();
        }

        return $this->app->handle($request);
    }

    private function hugePage(string $path): ResponseInterface
    {
        return $this->api('GET', $path, null, ['page' => '9223372036854775807']);
    }

    /** @return array<string, mixed> */
    private function json(ResponseInterface $response): array
    {
        return (array) json_decode((string) $response->getBody(), true);
    }

    private function createProduct(array $extra = []): int
    {
        $response = $this->api('POST', '/api/v1/products', array_merge([
            'name'  => 'Audit Product ' . $this->uid,
            'slug'  => 'audit-product-' . $this->uid,
            'price' => 20,
        ], $extra));

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->json($response);

        return (int) $body['data']['id'];
    }

    private function makeCoupon(string $suffix, callable $configure, string $type = 'percent', float $amount = 10.0): string
    {
        $code = strtoupper('AUDIT' . $suffix . $this->uid);
        /** @var CouponRepositoryInterface $coupons */
        $coupons = $this->app->getContainer()->get(CouponRepositoryInterface::class);
        $coupon  = new Coupon($code, $type, $amount);
        $coupon->setEnabled(true);
        $configure($coupon);
        $coupons->save($coupon);

        return $code;
    }

    // ── Pagination overflow on list endpoints ───────────────────────────

    public function testPostsListHandlesHugePageNumber(): void
    {
        $response = $this->hugePage('/api/v1/posts');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    public function testPagesListHandlesHugePageNumber(): void
    {
        $response = $this->hugePage('/api/v1/pages');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    public function testProductsListHandlesHugePageNumber(): void
    {
        $response = $this->hugePage('/api/v1/products');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    public function testOrdersListHandlesHugePageNumber(): void
    {
        $response = $this->hugePage('/api/v1/orders');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    public function testSubscribersListHandlesHugePageNumber(): void
    {
        $response = $this->hugePage('/api/v1/subscribers');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    public function testMediaListHandlesHugePageNumber(): void
    {
        $response = $this->hugePage('/api/v1/media');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    public function testGoogleTaxonomyFeedHandlesHugePageNumber(): void
    {
        $response = $this->hugePage('/api/v1/feed/google-taxonomy');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->json($response);
        self::assertArrayHasKey('data', $body);
    }

    // ── Subscriber API validation ───────────────────────────────────────

    public function testStoreSubscriberTrimsEmailAddress(): void
    {
        $email    = 'trim-' . $this->uid . '@example.com';
        $response = $this->api('POST', '/api/v1/subscribers', [
            'email'      => '  ' . $email . '  ',
            'skip_optin' => true,
        ]);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->json($response);
        self::assertSame($email, $body['data']['email']);

        $stored = $this->db->fetchOne(
            'SELECT email FROM ' . VL_DB_PREFIX . 'newsletter_subscribers WHERE id = ?',
            [(int) $body['data']['id']]
        );
        self::assertSame($email, $stored);
    }

    public function testUpdateSubscriberTrimsEmailAddress(): void
    {
        $email    = 'trim-orig-' . $this->uid . '@example.com';
        $created  = $this->api('POST', '/api/v1/subscribers', [
            'email'      => $email,
            'skip_optin' => true,
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $id = (int) $this->json($created)['data']['id'];

        $newEmail = 'trim-new-' . $this->uid . '@example.com';
        $response = $this->api('PUT', '/api/v1/subscribers/' . $id, ['email' => '  ' . $newEmail . '  ']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame($newEmail, $this->json($response)['data']['email']);
        self::assertSame(
            $newEmail,
            $this->db->fetchOne('SELECT email FROM ' . VL_DB_PREFIX . 'newsletter_subscribers WHERE id = ?', [$id])
        );
    }

    // ── Post API date validation ────────────────────────────────────────

    public function testStorePostRejectsNonExistentCalendarPublishDate(): void
    {
        $slug     = 'audit-post-' . $this->uid;
        $response = $this->api('POST', '/api/v1/posts', [
            'title'        => 'Audit Post',
            'slug'         => $slug,
            'body'         => '<p>x</p>',
            'status'       => 'published',
            'published_at' => '2027-02-31T10:00:00+00:00',
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'posts WHERE slug = ?', [$slug])
        );
    }

    public function testStorePostRejectsUnparsablePublishDate(): void
    {
        $slug     = 'audit-post-' . $this->uid;
        $response = $this->api('POST', '/api/v1/posts', [
            'title'        => 'Audit Post',
            'slug'         => $slug,
            'body'         => '<p>x</p>',
            'status'       => 'published',
            'published_at' => 'not-a-date',
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'posts WHERE slug = ?', [$slug])
        );
    }

    // ── Product API validation ──────────────────────────────────────────

    public function testStoreProductRejectsNegativePrice(): void
    {
        $slug     = 'neg-price-' . $this->uid;
        $response = $this->api('POST', '/api/v1/products', [
            'name'  => 'Negative Price',
            'slug'  => $slug,
            'price' => -5,
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'products WHERE slug = ?', [$slug])
        );
    }

    public function testStoreProductRejectsNonNumericPrice(): void
    {
        $slug     = 'bad-price-' . $this->uid;
        $response = $this->api('POST', '/api/v1/products', [
            'name'  => 'Bad Price',
            'slug'  => $slug,
            'price' => 'abc',
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'products WHERE slug = ?', [$slug])
        );
    }

    public function testStoreProductRejectsNegativeShippingCost(): void
    {
        $slug     = 'neg-ship-' . $this->uid;
        $response = $this->api('POST', '/api/v1/products', [
            'name'          => 'Negative Shipping',
            'slug'          => $slug,
            'price'         => 10,
            'shipping_cost' => -2,
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'products WHERE slug = ?', [$slug])
        );
    }

    public function testStoreProductRejectsWhitespaceOnlyName(): void
    {
        $response = $this->api('POST', '/api/v1/products', [
            'name'  => '   ',
            'price' => 10,
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'products WHERE TRIM(name) = \'\'')
        );
    }

    public function testUpdateProductRejectsWhitespaceOnlyName(): void
    {
        $id       = $this->createProduct();
        $original = (string) $this->db->fetchOne('SELECT name FROM ' . VL_DB_PREFIX . 'products WHERE id = ?', [$id]);

        $response = $this->api('PUT', '/api/v1/products/' . $id, ['name' => '   ']);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            $original,
            $this->db->fetchOne('SELECT name FROM ' . VL_DB_PREFIX . 'products WHERE id = ?', [$id])
        );
    }

    public function testStoreProductRejectsNonExistentSalePriceStartDate(): void
    {
        $slug     = 'bad-sale-date-' . $this->uid;
        $response = $this->api('POST', '/api/v1/products', [
            'name'             => 'Bad Sale Date',
            'slug'             => $slug,
            'price'            => 10,
            'sale_price'       => 8,
            'sale_price_start' => '2027-02-31T00:00:00+00:00',
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'products WHERE slug = ?', [$slug])
        );
    }

    public function testStoreProductRejectsNegativeVariationPrice(): void
    {
        $slug     = 'neg-var-' . $this->uid;
        $sku      = 'NEGVAR-' . $this->uid;
        $response = $this->api('POST', '/api/v1/products', [
            'name'       => 'Negative Variation',
            'slug'       => $slug,
            'price'      => 10,
            'type'       => 'variable',
            'variations' => [[
                'attributes' => ['Size' => 'M'],
                'sku'        => $sku,
                'price'      => -3,
            ]],
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'products WHERE slug = ?', [$slug])
        );
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'product_variations WHERE sku = ?', [$sku])
        );
    }

    public function testUpdateProductClearingVariationSalePriceStoresNull(): void
    {
        $sku = 'VAR-CLEAR-' . $this->uid;
        $id  = $this->createProduct([
            'type'       => 'variable',
            'variations' => [[
                'attributes' => ['Size' => 'L'],
                'sku'        => $sku,
                'price'      => 25,
                'sale_price' => 5,
            ]],
        ]);
        $variationId = (int) $this->db->fetchOne(
            'SELECT id FROM ' . VL_DB_PREFIX . 'product_variations WHERE product_id = ? AND sku = ?',
            [$id, $sku]
        );
        self::assertGreaterThan(0, $variationId);

        $response = $this->api('PUT', '/api/v1/products/' . $id, [
            'variations' => [[
                'id'         => $variationId,
                'sale_price' => '',
            ]],
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $salePrice = $this->db->fetchOne(
            'SELECT sale_price FROM ' . VL_DB_PREFIX . 'product_variations WHERE id = ?',
            [$variationId]
        );
        self::assertNull($salePrice, 'Clearing the sale price must store NULL, not 0.00.');
    }

    public function testStoreProductCategoryRejectsUnknownParent(): void
    {
        $slug     = 'cat-child-' . $this->uid;
        $response = $this->api('POST', '/api/v1/products/categories', [
            'name'      => 'Child Category',
            'slug'      => $slug,
            'parent_id' => 999999,
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'product_categories WHERE slug = ?', [$slug])
        );
    }

    public function testStoreProductCategoryRejectsWhitespaceOnlyName(): void
    {
        $response = $this->api('POST', '/api/v1/products/categories', ['name' => '   ']);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'product_categories WHERE TRIM(name) = \'\'')
        );
    }

    public function testStoreProductDoesNotPersistWhenGalleryReferenceIsInvalid(): void
    {
        $slug     = 'partial-create-' . $this->uid;
        $response = $this->api('POST', '/api/v1/products', [
            'name'    => 'Partial Create',
            'slug'    => $slug,
            'price'   => 10,
            'gallery' => ['not-a-valid-image-reference'],
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'products WHERE slug = ?', [$slug]),
            'A rejected product payload must not leave a stored product behind.'
        );
    }

    public function testUpdateProductDoesNotPersistWhenGalleryReferenceIsInvalid(): void
    {
        $id       = $this->createProduct();
        $original = (string) $this->db->fetchOne('SELECT name FROM ' . VL_DB_PREFIX . 'products WHERE id = ?', [$id]);

        $response = $this->api('PUT', '/api/v1/products/' . $id, [
            'name'    => 'Changed Name',
            'gallery' => ['not-a-valid-image-reference'],
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            $original,
            $this->db->fetchOne('SELECT name FROM ' . VL_DB_PREFIX . 'products WHERE id = ?', [$id]),
            'A rejected update must not change the stored product.'
        );
    }

    // ── Order API coupon handling ───────────────────────────────────────

    public function testOrderCouponMaxUsesPerEmailIsEnforced(): void
    {
        $email = 'buyer-' . $this->uid . '@example.com';
        $code  = $this->makeCoupon('M', static function (Coupon $coupon): void {
            $coupon->setMaxUsesPerEmail(1);
        });

        /** @var OrderRepositoryInterface $orders */
        $orders = $this->app->getContainer()->get(OrderRepositoryInterface::class);
        $prior  = new Order('PRIOR-' . $this->uid, ['first_name' => 'Ada', 'email' => $email]);
        $prior->setStatus('completed');
        $prior->setSubtotal(100.0);
        $prior->setTotal(100.0);
        $prior->setCouponCode($code);
        $orders->save($prior);

        $response = $this->api('POST', '/api/v1/orders', [
            'billing'     => ['first_name' => 'Ada', 'email' => $email],
            'items'       => [['name' => 'Widget', 'price' => 100, 'qty' => 1]],
            'coupon_code' => $code,
        ]);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $orderId = (int) $this->json($response)['data']['id'];
        $row     = $this->db->fetchAssociative('SELECT * FROM ' . VL_DB_PREFIX . 'orders WHERE id = ?', [$orderId]);
        self::assertIsArray($row);
        self::assertSame('0.00', number_format((float) $row['discount'], 2, '.', ''));
        self::assertNull($row['coupon_code'], 'The per-e-mail limit must block the coupon.');
        self::assertSame('100.00', number_format((float) $row['total'], 2, '.', ''));
    }

    public function testOrderFreeShippingCouponZeroesShipping(): void
    {
        $code = $this->makeCoupon('F', static function (Coupon $coupon): void {
            $coupon->setFreeShipping(true);
        }, 'fixed_cart', 0.0);

        $response = $this->api('POST', '/api/v1/orders', [
            'billing'     => ['first_name' => 'Ada', 'email' => 'ship-' . $this->uid . '@example.com'],
            'items'       => [['name' => 'Widget', 'price' => 100, 'qty' => 1]],
            'shipping'    => 10,
            'coupon_code' => $code,
        ]);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $orderId = (int) $this->json($response)['data']['id'];
        $row     = $this->db->fetchAssociative('SELECT * FROM ' . VL_DB_PREFIX . 'orders WHERE id = ?', [$orderId]);
        self::assertIsArray($row);
        self::assertSame('0.00', number_format((float) $row['shipping'], 2, '.', ''), 'A free-shipping coupon must zero shipping.');
        self::assertSame('100.00', number_format((float) $row['total'], 2, '.', ''));
    }

    public function testInitiallyCancelledApiOrderReturnsReservedCouponUse(): void
    {
        $code = $this->makeCoupon('C', static function (Coupon $coupon): void {
        });

        $response = $this->api('POST', '/api/v1/orders', [
            'billing'     => ['first_name' => 'Ada', 'email' => 'cancel-' . $this->uid . '@example.com'],
            'items'       => [['name' => 'Widget', 'price' => 100, 'qty' => 1]],
            'coupon_code' => $code,
            'status'      => 'cancelled',
        ]);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $orderId = (int) $this->json($response)['data']['id'];

        $uses = (int) $this->db->fetchOne('SELECT uses_count FROM ' . VL_DB_PREFIX . 'coupons WHERE code = ?', [$code]);
        self::assertSame(0, $uses, 'A cancelled order never paid, so its reserved coupon use must go back.');

        $returned = $this->db->fetchOne('SELECT coupon_returned FROM ' . VL_DB_PREFIX . 'orders WHERE id = ?', [$orderId]);
        self::assertTrue((bool) $returned);
    }
}
