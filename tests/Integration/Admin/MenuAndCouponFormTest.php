<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Admin;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

#[CoversNothing]
final class MenuAndCouponFormTest extends TestCase
{
    private App $app;
    private DbalConnection $db;
    private static string $testDbPath;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vlmc_' . bin2hex(random_bytes(8)) . '.sqlite';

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
    private function send(string $method, string $path, array $body = []): string
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)
            ->withHeader('X-CSRF-Token', 'form-csrf')
            ->withParsedBody($body);

        return (string) $this->app->handle($request)->getBody();
    }

    private function value(string $sql): mixed
    {
        return $this->db->fetchOne(str_replace('{p}', VL_DB_PREFIX, $sql));
    }

    public function testACloneKeepsTheLanguageAndAMenuCanBeEmptied(): void
    {
        $body = ['name' => 'Ana', 'language' => 'tr', 'location' => ''];
        $this->send('POST', '/admin/menus', $body + ['item_label' => ['Bir', 'Iki'], 'item_url' => ['/a', '/b']]);
        $id = (int) $this->value("SELECT id FROM {p}menus WHERE name = 'Ana'");
        $this->send('POST', '/admin/menus/' . $id . '/clone');

        self::assertSame('tr', $this->value("SELECT language FROM {p}menus WHERE name = 'Ana (Copy)'"));
        self::assertSame(2, (int) $this->value('SELECT COUNT(*) FROM {p}menu_items WHERE menu_id = ' . $id));

        $this->send('PUT', '/admin/menus/' . $id, $body);

        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM {p}menu_items WHERE menu_id = ' . $id));
        self::assertSame(2, (int) $this->value("SELECT COUNT(*) FROM {p}menu_items i INNER JOIN {p}menus m ON m.id = i.menu_id WHERE m.name = 'Ana (Copy)'"));
    }

    public function testMenuLinksOfACustomTypeCarryItsRoutePrefix(): void
    {
        $this->db->insert(VL_DB_PREFIX . 'content_types', [
            'name'         => 'Recipes',
            'slug'         => 'recipe',
            'route_prefix' => '/kitchen',
        ]);
        $this->db->insert(VL_DB_PREFIX . 'posts', [
            'author_id'    => $_SESSION['user_id'],
            'title'        => 'Soup',
            'slug'         => 'soup',
            'content_type' => 'recipe',
            'status'       => 'published',
        ]);

        $items = json_decode($this->send('GET', '/admin/menus/content-items?type=recipe'), true);

        self::assertIsArray($items);
        self::assertSame([site_url('/kitchen/recipe/soup')], array_column($items, 'url'));
    }

    public function testACouponWithAnUnreadableDateIsRefused(): void
    {
        $body = ['type' => 'percent', 'amount' => '10', 'enabled' => '1'];
        foreach (['not a date', '2027-02-31T10:00', '10:00', ['nested']] as $i => $date) {
            $this->send('POST', '/admin/coupons', $body + ['code' => 'BAD' . $i, 'expires_at' => $date]);
            $this->send('POST', '/admin/coupons', $body + ['code' => 'WORSE' . $i, 'starts_at' => $date]);
        }
        self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM {p}coupons WHERE code LIKE 'BAD%' OR code LIKE 'WORSE%'"));

        $this->send('POST', '/admin/coupons', $body + ['code' => 'GOOD', 'expires_at' => '2027-02-28T10:00']);
        $id   = (int) $this->value("SELECT id FROM {p}coupons WHERE code = 'GOOD'");
        $sql  = 'SELECT expires_at FROM {p}coupons WHERE id = ' . $id;
        $path = '/admin/coupons/' . $id;
        self::assertSame('2027-02-28 10:00:00', $this->value($sql));

        $this->send('PUT', $path, $body + ['code' => 'GOOD', 'expires_at' => '2027-02-31T10:00']);
        self::assertSame('2027-02-28 10:00:00', $this->value($sql));

        $this->send('PUT', $path, $body + ['code' => 'GOOD', 'expires_at' => '']);
        self::assertNull($this->value($sql));
    }
}
