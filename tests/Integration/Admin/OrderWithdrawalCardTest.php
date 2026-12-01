<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Admin;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\RequestFactory;
use ValeApp\Domain\Shared\ValueObject\Pagination;
use ValeApp\Domain\Shop\Repository\WithdrawalRequestRepositoryInterface;

#[CoversNothing]
final class OrderWithdrawalCardTest extends TestCase
{
    private const REFERENCE = 'WD-CARDTEST';

    private App $app;
    private static string $testDbPath;
    private static ?DbalConnection $db = null;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_order_withdrawal_' . bin2hex(random_bytes(8)) . '.sqlite';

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
        if (self::$db !== null) {
            try {
                self::$db->close();
            } catch (\Throwable) {
            }
            self::$db = null;
        }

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

        $_SESSION['user_id']      = 1;
        $_SESSION['user_role']    = 'super_admin';
        $_SESSION['user']         = [
            'id'       => 1,
            'email'    => 'admin@example.com',
            'role'     => 'super_admin',
            'username' => 'admin',
        ];
        $_SESSION['_csrf_tokens'] = 'test-token';

        /** @var App $app */
        $app       = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->app = $app;

        if (self::$db === null) {
            self::$db = $app->getContainer()->get(DbalConnection::class);
        }

        $this->deleteFixture();
    }

    protected function tearDown(): void
    {
        $this->deleteFixture();
    }

    public function testTheOrderPageListsItsWithdrawalDeclarations(): void
    {
        [$orderId, $orderNumber] = $this->firstOrder();
        $this->createFixture($orderId, $orderNumber);

        $response = $this->app->handle((new RequestFactory())->createRequest('GET', '/admin/orders/' . $orderId));
        $body     = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Withdrawal declared for this order', $body);
        self::assertStringContainsString(self::REFERENCE, $body);
    }

    public function testTheRepositoryFiltersDeclarationsByOrder(): void
    {
        [$orderId, $orderNumber] = $this->firstOrder();
        $this->createFixture($orderId, $orderNumber);

        /** @var WithdrawalRequestRepositoryInterface $repository */
        $repository = $this->app->getContainer()->get(WithdrawalRequestRepositoryInterface::class);

        $rows = $repository->findAll(new Pagination(1, 10), ['order_id' => $orderId]);

        self::assertCount(1, $rows);
        self::assertSame(self::REFERENCE, $rows[0]->getReference());

        $summaries = $repository->summariesForOrders([$orderId, $orderId, 0]);
        self::assertSame(['total' => 1, 'status' => 'pending'], $summaries[$orderId] ?? null);
    }

    public function testTheOrderListFiltersByWithdrawalDeclaration(): void
    {
        [$orderId, $orderNumber] = $this->firstOrder();
        $otherOrder              = $this->secondOrder();
        $this->createFixture($orderId, $orderNumber);

        $response = $this->app->handle(
            (new RequestFactory())->createRequest('GET', '/admin/orders?withdrawal=1'),
        );
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString($orderNumber, $body);
        self::assertStringNotContainsString($otherOrder[1], $body);
    }

    public function testTheOrderListBadgesOrdersWithDeclarations(): void
    {
        [$orderId, $orderNumber] = $this->firstOrder();
        $this->createFixture($orderId, $orderNumber);

        $body = (string) $this->app->handle(
            (new RequestFactory())->createRequest('GET', '/admin/orders'),
        )->getBody();

        self::assertStringContainsString('Withdrawal declared', $body);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function firstOrder(): array
    {
        $row = self::$db->fetchAssociative(
            'SELECT id, order_number FROM ' . VL_DB_PREFIX . "orders WHERE order_type <> 'subscription' ORDER BY id LIMIT 1",
        );

        self::assertIsArray($row, 'The seed must provide an order.');

        return [(int) $row['id'], (string) $row['order_number']];
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function secondOrder(): array
    {
        $row = self::$db->fetchAssociative(
            'SELECT id, order_number FROM ' . VL_DB_PREFIX . "orders WHERE order_type <> 'subscription' ORDER BY id LIMIT 1 OFFSET 1",
        );

        self::assertIsArray($row, 'The seed must provide a second order.');

        return [(int) $row['id'], (string) $row['order_number']];
    }

    private function createFixture(int $orderId, string $orderNumber): void
    {
        self::$db->insert(VL_DB_PREFIX . 'withdrawal_requests', [
            'order_id'       => $orderId,
            'order_number'   => $orderNumber,
            'customer_name'  => 'Test Customer',
            'customer_email' => 'card@example.com',
            'items'          => null,
            'items_note'     => null,
            'reason'         => null,
            'status'         => 'pending',
            'reference'      => self::REFERENCE,
            'locale'         => 'en',
            'source'         => 'online',
            'deadline_at'    => null,
            'created_at'     => date('Y-m-d H:i:s'),
        ]);
    }

    private function deleteFixture(): void
    {
        self::$db->executeStatement(
            'DELETE FROM ' . VL_DB_PREFIX . 'withdrawal_requests WHERE reference = ?',
            [self::REFERENCE],
        );
    }
}
