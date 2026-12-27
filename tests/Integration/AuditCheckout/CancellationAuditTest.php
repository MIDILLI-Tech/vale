<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditCheckout;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\RequestFactory;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;

#[CoversNothing]
final class CancellationAuditTest extends TestCase
{
    private const GATEWAY_ID = 'TEST-SUB-CASE';
    private const ORDER_NO   = 'SUB-CASETEST';

    private App $app;
    private static string $testDbPath;
    private static ?DbalConnection $db = null;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_cancellation_audit_' . bin2hex(random_bytes(8)) . '.sqlite';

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
        $_SESSION['_csrf_tokens'] = 'test-token';

        /** @var App $app */
        $app       = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->app = $app;

        if (self::$db === null) {
            self::$db = $app->getContainer()->get(DbalConnection::class);
        }

        $this->deleteFixtures();

        /** @var DbalSettingsRepository $settings */
        $settings = $this->app->getContainer()->get(DbalSettingsRepository::class);
        $settings->set('compliance_cancellation_function', '1', 'legal');
        $settings->set('subscriptions_enabled', '1', 'general');
    }

    protected function tearDown(): void
    {
        $this->deleteFixtures();
        $_SESSION = [];
    }

    public function testOrderNumberIsMatchedCaseInsensitively(): void
    {
        $prefix = VL_DB_PREFIX;
        $userId = (int) self::$db->fetchOne("SELECT id FROM {$prefix}users ORDER BY id LIMIT 1");
        $planId = (int) self::$db->fetchOne("SELECT id FROM {$prefix}membership_plans ORDER BY id LIMIT 1");

        self::$db->insert($prefix . 'user_subscriptions', [
            'user_id'                 => $userId,
            'plan_id'                 => $planId,
            'status'                  => 'active',
            'gateway'                 => 'manual',
            'gateway_subscription_id' => self::GATEWAY_ID,
            'expires_at'              => date('Y-m-d H:i:s', strtotime('+30 days')),
        ]);

        self::$db->insert($prefix . 'orders', [
            'order_number'    => self::ORDER_NO,
            'user_id'         => $userId,
            'order_type'      => 'subscription',
            'plan_id'         => $planId,
            'plan_name'       => 'Test Plan',
            'subscription_id' => self::GATEWAY_ID,
            'status'          => 'completed',
            'currency'        => 'EUR',
            'total'           => 9.99,
            'payment_method'  => 'manual',
            'transaction_id'  => 'TEST-TXN-CASE',
            'billing'         => json_encode(['name' => 'Case Customer', 'email' => 'case-test@example.com']),
        ]);

        $request = (new RequestFactory())->createRequest('POST', '/cancel-contract')
            ->withHeader('X-CSRF-Token', 'test-token')
            ->withParsedBody([
                'order_number' => strtolower(self::ORDER_NO),
                'email'        => 'case-test@example.com',
            ]);

        $response = $this->app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Cancellation confirmed', (string) $response->getBody());
        self::assertSame(
            'cancelling',
            (string) self::$db->fetchOne(
                'SELECT status FROM ' . $prefix . 'user_subscriptions WHERE gateway_subscription_id = ?',
                [self::GATEWAY_ID],
            ),
        );
    }

    private function deleteFixtures(): void
    {
        $prefix = VL_DB_PREFIX;
        self::$db->executeStatement("DELETE FROM {$prefix}orders WHERE subscription_id = ?", [self::GATEWAY_ID]);
        self::$db->executeStatement("DELETE FROM {$prefix}user_subscriptions WHERE gateway_subscription_id = ?", [self::GATEWAY_ID]);
    }
}
