<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditPayments;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Slim\App;
use ValeApp\Application\Membership\SubscriptionService;
use ValeApp\Application\Shop\ChangeOrderStatusUseCase;
use ValeApp\Application\Shop\OrderStatusEffects;
use ValeApp\Domain\Membership\Entity\MembershipPlan;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Repository\CouponRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderLogRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Infrastructure\Payment\StripeGateway;

#[CoversNothing]
final class SubscriptionServiceAuditTest extends TestCase
{
    private const string PREFIX = 'audit_sub_';

    private App $app;
    private static string $testDbPath;
    private static ?DbalConnection $db = null;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_audit_sub_' . bin2hex(random_bytes(8)) . '.sqlite';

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
        /** @var App $app */
        $app       = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->app = $app;

        if (self::$db === null) {
            self::$db = $app->getContainer()->get(DbalConnection::class);
        }

        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
    }

    public function testTrialConversionAfterALongGapGivesAnActiveFuturePeriod(): void
    {
        [$userId, $plan] = $this->fixture();
        $service         = $this->service();
        $gatewayId       = self::PREFIX . 'trial_stale';

        $service->createSubscription(
            $userId,
            $plan,
            'stripe',
            $gatewayId,
            'trialing',
            new \DateTimeImmutable('-40 days'),
        );

        $service->recordPayment(
            $userId,
            $plan,
            'stripe',
            $gatewayId,
            '9.99',
            'EUR',
            ['name' => 'Audit User', 'email' => 'audit@example.com'],
            'signup:' . $gatewayId,
        );

        $service->processExpiredTrials();

        $status    = (string) $this->field($gatewayId, 'status');
        $expiresAt = new \DateTimeImmutable((string) $this->field($gatewayId, 'expires_at'));

        self::assertSame('active', $status);
        self::assertGreaterThan(new \DateTimeImmutable(), $expiresAt);
    }

    public function testCancellingClearsAScheduledPlanChange(): void
    {
        [$userId, $plan] = $this->fixture();
        $service         = $this->service();
        $gatewayId       = self::PREFIX . 'cancel_pending';

        $service->createSubscription($userId, $plan, 'paypal', $gatewayId, 'active');
        self::$db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            [
                'pending_plan_id'           => $plan->getId(),
                'pending_plan_effective_at' => (new \DateTimeImmutable('+10 days'))->format('Y-m-d H:i:s'),
            ],
            ['gateway_subscription_id' => $gatewayId],
        );

        $service->cancelSubscription($gatewayId);

        self::assertSame('cancelling', (string) $this->field($gatewayId, 'status'));
        self::assertNull($this->field($gatewayId, 'pending_plan_id'));
        self::assertNull($this->field($gatewayId, 'pending_plan_effective_at'));
    }

    public function testMarkCancelledClearsAScheduledPlanChange(): void
    {
        [$userId, $plan] = $this->fixture();
        $service         = $this->service();
        $gatewayId       = self::PREFIX . 'mark_cancelled';

        $service->createSubscription($userId, $plan, 'stripe', $gatewayId, 'active');
        self::$db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            [
                'pending_plan_id'           => $plan->getId(),
                'pending_plan_effective_at' => (new \DateTimeImmutable('+10 days'))->format('Y-m-d H:i:s'),
            ],
            ['gateway_subscription_id' => $gatewayId],
        );

        $service->markCancelled($gatewayId);

        self::assertSame('cancelled', (string) $this->field($gatewayId, 'status'));
        self::assertNull($this->field($gatewayId, 'pending_plan_id'));
        self::assertNull($this->field($gatewayId, 'pending_plan_effective_at'));
        self::assertNull($service->findPendingPlanByUserId($userId));
    }

    public function testGatewayFailureOnOrderReversalDoesNotFakeALocalCancellation(): void
    {
        [$userId, $plan] = $this->fixture();
        $gatewayId       = self::PREFIX . 'gateway_failure';

        $failingStripe = new StripeGateway('sk_test', '', [], static fn (): array => [
            'ok'      => true,
            'status'  => 500,
            'body'    => (string) json_encode(['error' => ['message' => 'gateway down']]),
            'headers' => '',
            'error'   => '',
        ]);

        $service = $this->service($failingStripe);
        $service->createSubscription($userId, $plan, 'stripe', $gatewayId, 'active');

        $useCase = $this->useCase($service, $failingStripe);
        $order   = $this->subscriptionOrder(77, $gatewayId, 'processing', 'stripe');

        self::assertTrue($useCase->execute($order, 'cancelled'));
        self::assertSame('active', (string) $this->field($gatewayId, 'status'));
    }

    public function testRefundingALifetimeMembershipDoesNotCallStripeWithTheLifetimeReference(): void
    {
        [$userId, $plan] = $this->fixture();
        $gatewayId       = 'LIFETIME-pi_123';

        $calls           = [];
        $recordingStripe = new StripeGateway('sk_test', '', [], static function (string $method, string $url) use (&$calls): array {
            $calls[] = $method . ' ' . parse_url($url, PHP_URL_PATH);

            return [
                'ok'      => true,
                'status'  => 200,
                'body'    => (string) json_encode(['id' => 'x', 'status' => 'canceled']),
                'headers' => '',
                'error'   => '',
            ];
        });

        $service = $this->service($recordingStripe);
        $service->createSubscription($userId, $plan, 'stripe', $gatewayId, 'active');

        $useCase = $this->useCase($service, $recordingStripe);
        $order   = $this->subscriptionOrder(78, $gatewayId, 'processing', 'stripe');

        self::assertTrue($useCase->execute($order, 'refunded'));
        self::assertSame([], $calls);
        self::assertSame('cancelled', (string) $this->field($gatewayId, 'status'));
    }

    private function service(?StripeGateway $stripe = null): SubscriptionService
    {
        $container = $this->app->getContainer();

        return new SubscriptionService(
            $container->get(DbalConnection::class),
            $container->get(SubscriberRepositoryInterface::class),
            $container->get(PlanRepositoryInterface::class),
            $stripe ?? new StripeGateway('sk_test'),
        );
    }

    private function useCase(SubscriptionService $service, StripeGateway $stripe): ChangeOrderStatusUseCase
    {
        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('save')->willReturnCallback(static fn (Order $order): Order => $order);

        $effects = new OrderStatusEffects(
            $orders,
            $this->createStub(CouponRepositoryInterface::class),
        );

        return new ChangeOrderStatusUseCase(
            $orders,
            $this->createStub(OrderLogRepositoryInterface::class),
            $this->createStub(EventDispatcherInterface::class),
            $effects,
            null,
            null,
            $stripe,
            null,
            $service,
        );
    }

    private function subscriptionOrder(int $id, string $gatewayId, string $status, string $gateway): Order
    {
        return Order::fromRow([
            'id'              => $id,
            'order_number'    => 'AUDIT-' . $id,
            'status'          => $status,
            'order_type'      => 'subscription',
            'subscription_id' => $gatewayId,
            'payment_method'  => $gateway,
            'currency'        => 'EUR',
            'total'           => '9.99',
            'paid_at'         => '2026-10-01 10:00:00',
            'created_at'      => '2026-10-01 09:59:00',
            'billing'         => (string) json_encode(['email' => 'audit@example.com']),
        ]);
    }

    /** @return array{0: int, 1: MembershipPlan} */
    private function fixture(): array
    {
        $userId = (int) self::$db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'users ORDER BY id LIMIT 1');
        self::assertGreaterThan(0, $userId, 'The seed must provide a user.');

        if (self::$db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'newsletter_subscribers WHERE user_id = ?', [$userId]) === false) {
            self::$db->insert(VL_DB_PREFIX . 'newsletter_subscribers', [
                'user_id' => $userId,
                'email'   => 'audit-sub-' . $userId . '@example.com',
                'status'  => 'active',
                'tier'    => 'free',
                'token'   => bin2hex(random_bytes(8)),
            ]);
        }

        $planId = (int) self::$db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'membership_plans ORDER BY id LIMIT 1');
        $plan   = $this->app->getContainer()->get(PlanRepositoryInterface::class)->findById($planId);
        self::assertInstanceOf(MembershipPlan::class, $plan);

        return [$userId, $plan];
    }

    private function field(string $gatewayId, string $column): mixed
    {
        $value = self::$db->fetchOne(
            'SELECT ' . $column . ' FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ? ORDER BY id DESC LIMIT 1',
            [$gatewayId],
        );

        return $value === false ? null : $value;
    }

    private function cleanup(): void
    {
        $prefix = VL_DB_PREFIX . 'orders';
        $rows   = self::$db->fetchFirstColumn(
            'SELECT id FROM ' . $prefix . ' WHERE subscription_id LIKE ? OR subscription_id = ?',
            [self::PREFIX . '%', 'LIFETIME-pi_123'],
        );
        foreach ($rows as $orderId) {
            self::$db->executeStatement('DELETE FROM ' . VL_DB_PREFIX . 'order_items WHERE order_id = ?', [(int) $orderId]);
            self::$db->executeStatement('DELETE FROM ' . VL_DB_PREFIX . 'order_logs WHERE order_id = ?', [(int) $orderId]);
        }
        self::$db->executeStatement(
            'DELETE FROM ' . VL_DB_PREFIX . 'orders WHERE subscription_id LIKE ? OR subscription_id = ?',
            [self::PREFIX . '%', 'LIFETIME-pi_123'],
        );
        self::$db->executeStatement(
            'DELETE FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id LIKE ? OR gateway_subscription_id = ?',
            [self::PREFIX . '%', 'LIFETIME-pi_123'],
        );
    }
}
