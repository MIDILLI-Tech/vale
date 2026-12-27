<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditAuth;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\RequestFactory;

#[CoversNothing]
final class CouponExposureTest extends TestCase
{
    private App $app;
    private static string $testDbPath;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_coupon_exp_' . bin2hex(random_bytes(8)) . '.sqlite';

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

        $db = $app->getContainer()->get(DbalConnection::class);
        if ($db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'users WHERE id = 98') === false) {
            $db->insert(VL_DB_PREFIX . 'users', [
                'id'       => 98,
                'email'    => 'author@example.com',
                'password' => 'unused',
                'name'     => 'Author',
            ]);
        }
        if ($db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . "coupons WHERE code = 'SECRETCOUPON'") === false) {
            $db->insert(VL_DB_PREFIX . 'coupons', [
                'code'   => 'SECRETCOUPON',
                'type'   => 'percent',
                'amount' => '15.00',
            ]);
        }
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testAuthorWithoutShopPermissionDoesNotReceiveCouponList(): void
    {
        $_SESSION = [
            'user_id'          => 98,
            'user_role'        => 'author',
            'user_name'        => 'Author',
            'user_email'       => 'author@example.com',
            'user_permissions' => ['posts.list'],
            'session_version'  => 0,
            '_csrf_tokens'     => 'coupon-test-token',
        ];

        $response = $this->app->handle((new RequestFactory())->createRequest('GET', '/admin/posts'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('SECRETCOUPON', (string) $response->getBody());
    }

    public function testShopManagerReceivesCouponList(): void
    {
        $_SESSION = [
            'user_id'          => 98,
            'user_role'        => 'shop_manager',
            'user_name'        => 'Author',
            'user_email'       => 'author@example.com',
            'user_permissions' => ['posts.list', 'products.list'],
            'session_version'  => 0,
            '_csrf_tokens'     => 'coupon-test-token',
        ];

        $response = $this->app->handle((new RequestFactory())->createRequest('GET', '/admin/posts'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('SECRETCOUPON', (string) $response->getBody());
    }
}
