<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Shop;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Slim\App;
use ValeApp\Application\Membership\SubscriptionService;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Infrastructure\Payment\PayPalGateway;
use ValeApp\Infrastructure\Payment\StripeGateway;

/**
 * A self-service cancellation must never be reported as done when the gateway
 * refused it. The service is built with an unconfigured Stripe gateway, which
 * throws before any HTTP call, so the behavior is checked offline.
 */
#[CoversNothing]
final class SubscriptionGatewayFailureTest extends TestCase
{
    private const GATEWAY_ID = 'sub_gateway_failure';

    private App $app;
    private static string $testDbPath;
    private static ?DbalConnection $db = null;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_sub_failure_' . bin2hex(random_bytes(8)) . '.sqlite';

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

        /** @var App $app */
        $app       = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->app = $app;

        if (self::$db === null) {
            self::$db = $app->getContainer()->get(DbalConnection::class);
        }

        $this->deleteFixture();
        $this->createFixture();
    }

    protected function tearDown(): void
    {
        $this->deleteFixture();
    }

    public function testAGatewayFailureKeepsTheSubscriptionActive(): void
    {
        $service = $this->service();

        try {
            $service->cancelByGatewayId(self::GATEWAY_ID);
            self::fail('The gateway failure must surface to the caller.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Gateway cancellation failed', $e->getMessage());
        }

        self::assertSame('active', $this->subscriptionStatus());
    }

    public function testTheAccountDeletionPathStillCancelsLocally(): void
    {
        $this->service()->cancelByGatewayId(self::GATEWAY_ID, false);

        self::assertSame('cancelling', $this->subscriptionStatus());
    }

    public function testTerminatingAStripeSubscriptionCancelsItImmediately(): void
    {
        $calls  = [];
        $stripe = new StripeGateway('sk_test', '', [], function (string $method, string $url) use (&$calls): array {
            $calls[] = $method . ' ' . parse_url($url, PHP_URL_PATH);

            return [
                'ok'      => true,
                'status'  => 200,
                'body'    => (string) json_encode(['id' => self::GATEWAY_ID, 'status' => 'canceled']),
                'headers' => '',
                'error'   => '',
            ];
        });

        $container = $this->app->getContainer();
        $service   = new SubscriptionService(
            $container->get(DbalConnection::class),
            $container->get(SubscriberRepositoryInterface::class),
            $container->get(PlanRepositoryInterface::class),
            $stripe,
            null,
        );

        $service->terminateByUserId($this->userId());

        self::assertSame('cancelled', $this->subscriptionStatus(), 'Terminate must end the subscription now.');
        self::assertSame(
            ['DELETE /v1/subscriptions/' . self::GATEWAY_ID],
            $calls,
            'Stripe must be asked to delete the subscription, not to cancel at period end.',
        );
    }

    public function testADeletedAccountStopsEverySubscriptionThatStillCharges(): void
    {
        $ids  = ['active' => 'sub_del_active', 'past_due' => 'sub_del_overdue', 'expired' => 'sub_del_expired'];
        $plan = (int) self::$db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'membership_plans ORDER BY id LIMIT 1');
        foreach ($ids as $status => $gatewayId) {
            self::$db->insert(VL_DB_PREFIX . 'user_subscriptions', [
                'user_id'                 => $this->userId(),
                'plan_id'                 => $plan,
                'status'                  => $status,
                'gateway'                 => 'stripe',
                'gateway_subscription_id' => $gatewayId,
            ]);
        }

        $calls  = [];
        $stripe = new StripeGateway('sk_test', '', [], function (string $method, string $url) use (&$calls): array {
            $calls[] = $method . ' ' . basename((string) parse_url($url, PHP_URL_PATH));

            return ['ok' => true, 'status' => 200, 'body' => '{}', 'headers' => '', 'error' => ''];
        });
        $container = $this->app->getContainer();
        $service   = new SubscriptionService(
            self::$db,
            $container->get(SubscriberRepositoryInterface::class),
            $container->get(PlanRepositoryInterface::class),
            $stripe,
        );

        try {
            $service->endForDeletedUser($this->userId());

            sort($calls);
            self::assertSame(['DELETE sub_del_overdue', 'POST sub_del_active', 'POST ' . self::GATEWAY_ID], $calls);
            self::assertSame('cancelled', $this->subscriptionStatus());
            $status = self::$db->fetchAllKeyValue('SELECT gateway_subscription_id, status FROM ' . VL_DB_PREFIX . "user_subscriptions WHERE gateway_subscription_id LIKE 'sub_del_%'");
            self::assertSame('cancelled', $status['sub_del_active']);
            self::assertSame('cancelled', $status['sub_del_overdue']);
            self::assertSame('expired', $status['sub_del_expired']);
        } finally {
            self::$db->executeStatement('DELETE FROM ' . VL_DB_PREFIX . "user_subscriptions WHERE gateway_subscription_id LIKE 'sub_del_%'");
        }
    }

    public function testAFailedPayPalTerminationStaysCancelling(): void
    {
        self::$db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            ['gateway' => 'paypal'],
            ['gateway_subscription_id' => self::GATEWAY_ID],
        );

        $container = $this->app->getContainer();
        $service   = new SubscriptionService(
            $container->get(DbalConnection::class),
            $container->get(SubscriberRepositoryInterface::class),
            $container->get(PlanRepositoryInterface::class),
            null,
            new PayPalGateway('id', 'secret', true, '', '', '', static function (): array {
                throw new \RuntimeException('PayPal unavailable');
            }),
        );

        $service->terminateByUserId($this->userId());

        self::assertSame(
            'cancelling',
            $this->subscriptionStatus(),
            'A failed PayPal cancellation must not be reported as terminated.',
        );
    }

    private function userId(): int
    {
        return (int) self::$db->fetchOne(
            'SELECT user_id FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [self::GATEWAY_ID],
        );
    }

    private function service(): SubscriptionService
    {
        $container = $this->app->getContainer();

        return new SubscriptionService(
            $container->get(DbalConnection::class),
            $container->get(SubscriberRepositoryInterface::class),
            $container->get(PlanRepositoryInterface::class),
            new StripeGateway('', '', []),
            null,
        );
    }

    private function createFixture(): void
    {
        $prefix = VL_DB_PREFIX;

        $userId = (int) self::$db->fetchOne("SELECT id FROM {$prefix}users ORDER BY id LIMIT 1");
        $planId = (int) self::$db->fetchOne("SELECT id FROM {$prefix}membership_plans ORDER BY id LIMIT 1");

        self::assertGreaterThan(0, $userId);
        self::assertGreaterThan(0, $planId);

        self::$db->insert($prefix . 'user_subscriptions', [
            'user_id'                 => $userId,
            'plan_id'                 => $planId,
            'status'                  => 'active',
            'gateway'                 => 'stripe',
            'gateway_subscription_id' => self::GATEWAY_ID,
            'expires_at'              => date('Y-m-d H:i:s', strtotime('+30 days')),
        ]);
    }

    private function deleteFixture(): void
    {
        self::$db->executeStatement(
            'DELETE FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [self::GATEWAY_ID],
        );
    }

    private function subscriptionStatus(): string
    {
        return (string) self::$db->fetchOne(
            'SELECT status FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [self::GATEWAY_ID],
        );
    }
}
