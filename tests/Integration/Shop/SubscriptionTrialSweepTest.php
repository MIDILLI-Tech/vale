<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Shop;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Slim\App;
use ValeApp\Application\Membership\SubscriptionService;
use ValeApp\Domain\Membership\Entity\MembershipPlan;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;

/**
 * A free trial charges nothing, but it still leaves a zero-amount order in the
 * history. That row must never be mistaken for a payment when the trial ends.
 */
#[CoversNothing]
final class SubscriptionTrialSweepTest extends TestCase
{
    private const TRIAL_GATEWAY_ID = 'sub_trial_start_test';
    private const PAID_GATEWAY_ID  = 'sub_trial_paid_test';

    private App $app;
    private static string $testDbPath;
    private static ?DbalConnection $db = null;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_trial_sweep_' . bin2hex(random_bytes(8)) . '.sqlite';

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

        $this->deleteFixture();
    }

    protected function tearDown(): void
    {
        $this->deleteFixture();
    }

    public function testAFreeTrialLeavesAZeroAmountOrderThatNeverActivatesTheSubscription(): void
    {
        [$userId, $plan] = $this->fixture();
        $service         = $this->service();

        $service->createSubscription(
            $userId,
            $plan,
            'stripe',
            self::TRIAL_GATEWAY_ID,
            'trialing',
            new \DateTimeImmutable('-1 hour'),
        );

        $orderId = $service->recordTrialStart(
            $userId,
            $plan,
            'stripe',
            self::TRIAL_GATEWAY_ID,
            'EUR',
            ['name' => 'Trial User', 'email' => 'trial@example.com'],
        );

        $order = self::$db->fetchAssociative('SELECT * FROM ' . VL_DB_PREFIX . 'orders WHERE id = ?', [$orderId]);
        self::assertIsArray($order);
        self::assertSame(0.0, (float) $order['total']);
        self::assertNull($order['paid_at']);
        self::assertSame('trial:' . self::TRIAL_GATEWAY_ID, $order['transaction_id']);
        self::assertSame('completed', $order['status']);

        // Same gateway, same call: the row must not be duplicated.
        self::assertSame(
            $orderId,
            $service->recordTrialStart($userId, $plan, 'stripe', self::TRIAL_GATEWAY_ID, 'EUR', []),
        );

        $service->processExpiredTrials();

        self::assertSame('expired', $this->subscriptionStatus(self::TRIAL_GATEWAY_ID));
    }

    public function testAPaidTrialConvertsToActive(): void
    {
        [$userId, $plan] = $this->fixture();
        $service         = $this->service();

        $service->createSubscription(
            $userId,
            $plan,
            'stripe',
            self::PAID_GATEWAY_ID,
            'trialing',
            new \DateTimeImmutable('-1 hour'),
        );

        $service->recordTrialStart(
            $userId,
            $plan,
            'stripe',
            self::PAID_GATEWAY_ID,
            'EUR',
            ['name' => 'Paid User', 'email' => 'paid@example.com'],
        );

        $service->recordPayment(
            $userId,
            $plan,
            'stripe',
            self::PAID_GATEWAY_ID,
            '4.99',
            'EUR',
            ['name' => 'Paid User', 'email' => 'paid@example.com'],
            'signup:' . self::PAID_GATEWAY_ID,
        );

        $service->processExpiredTrials();

        self::assertSame('active', $this->subscriptionStatus(self::PAID_GATEWAY_ID));
        // The trial end must not stay as the membership expiry once the
        // subscription actually bills for a period.
        self::assertGreaterThan(
            new \DateTimeImmutable(),
            new \DateTimeImmutable($this->subscriptionExpiresAt(self::PAID_GATEWAY_ID)),
        );
    }

    public function testARenewalChargeRollsThePeriodForwardOnlyOnce(): void
    {
        [$userId, $plan] = $this->fixture();
        $service         = $this->service();
        $gatewayId       = 'sub_renewal_test';

        $service->createSubscription($userId, $plan, 'stripe', $gatewayId, 'active');
        // Simulate a period that has just run out.
        self::$db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            ['expires_at' => (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s')],
            ['gateway_subscription_id' => $gatewayId],
        );

        $service->extendRenewal($gatewayId);
        $firstExpiry = $this->subscriptionExpiresAt($gatewayId);
        self::assertGreaterThan(new \DateTimeImmutable(), new \DateTimeImmutable($firstExpiry));

        // A duplicate webhook inside the same paid period must not add
        // another interval on top.
        $service->extendRenewal($gatewayId);
        self::assertSame($firstExpiry, $this->subscriptionExpiresAt($gatewayId));

        self::$db->executeStatement(
            'DELETE FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [$gatewayId],
        );
    }

    public function testAPayPalCancellationKeepsThePaidPeriod(): void
    {
        $row = ['gateway' => 'paypal', 'status' => 'cancelling', 'cancel_at_period_end' => 1];

        self::assertTrue(SubscriptionService::keepsAccessUntilPeriodEnd($row + ['expires_at' => date('Y-m-d H:i:s', time() + 3600)]));
        self::assertFalse(SubscriptionService::keepsAccessUntilPeriodEnd($row + ['expires_at' => date('Y-m-d H:i:s', time() - 3600)]));
        self::assertFalse(SubscriptionService::keepsAccessUntilPeriodEnd(['status' => 'active'] + $row + ['expires_at' => '2999-01-01 00:00:00']));
    }

    public function testAMonthlyPeriodEndsOnTheLastDayOfAShorterMonth(): void
    {
        $add = new \ReflectionMethod(SubscriptionService::class, 'addMonths');

        self::assertSame('2027-02-28 10:00', $add->invoke(null, new \DateTimeImmutable('2027-01-31 10:00'), 1)->format('Y-m-d H:i'));
        self::assertSame('2029-02-28', $add->invoke(null, new \DateTimeImmutable('2028-02-29'), 12)->format('Y-m-d'));
        self::assertSame('2027-05-15', $add->invoke(null, new \DateTimeImmutable('2027-04-15'), 1)->format('Y-m-d'));
    }

    public function testAPlanWithRunningSubscriptionsCannotBeDeleted(): void
    {
        [$userId, $plan] = $this->fixture();
        $this->service()->createSubscription($userId, $plan, 'stripe', self::PAID_GATEWAY_ID);

        $this->expectException(\DomainException::class);
        $this->app->getContainer()->get(PlanRepositoryInterface::class)->delete((int) $plan->getId());
    }

    private function service(): SubscriptionService
    {
        return $this->app->getContainer()->get(SubscriptionService::class);
    }

    /**
     * @return array{0: int, 1: MembershipPlan}
     */
    private function fixture(): array
    {
        $userId = (int) self::$db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'users ORDER BY id LIMIT 1');
        self::assertGreaterThan(0, $userId, 'The seed must provide a user.');

        $plan = $this->app->getContainer()->get(PlanRepositoryInterface::class)->findById(
            (int) self::$db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'membership_plans ORDER BY id LIMIT 1'),
        );
        self::assertInstanceOf(MembershipPlan::class, $plan, 'The seed must provide a membership plan.');

        $subscriberId = self::$db->fetchOne(
            'SELECT id FROM ' . VL_DB_PREFIX . 'newsletter_subscribers WHERE user_id = ? LIMIT 1',
            [$userId],
        );
        if ($subscriberId === false) {
            self::$db->insert(VL_DB_PREFIX . 'newsletter_subscribers', [
                'user_id'       => $userId,
                'email'         => 'trial-sweep-' . $userId . '@example.com',
                'name'          => 'Trial Sweep',
                'status'        => 'confirmed',
                'tier'          => 'free',
                'token'         => bin2hex(random_bytes(8)),
                'subscribed_at' => date('Y-m-d H:i:s'),
                'confirmed_at'  => date('Y-m-d H:i:s'),
                'created_at'    => date('Y-m-d H:i:s'),
            ]);
        }

        return [$userId, $plan];
    }

    private function subscriptionExpiresAt(string $gatewayId): string
    {
        return (string) self::$db->fetchOne(
            'SELECT expires_at FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [$gatewayId],
        );
    }

    private function subscriptionStatus(string $gatewayId): string
    {
        return (string) self::$db->fetchOne(
            'SELECT status FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [$gatewayId],
        );
    }

    private function deleteFixture(): void
    {
        foreach ([self::TRIAL_GATEWAY_ID, self::PAID_GATEWAY_ID] as $gatewayId) {
            $orderIds = self::$db->fetchFirstColumn(
                'SELECT id FROM ' . VL_DB_PREFIX . 'orders WHERE subscription_id = ?',
                [$gatewayId],
            );
            foreach ($orderIds as $orderId) {
                self::$db->executeStatement('DELETE FROM ' . VL_DB_PREFIX . 'order_items WHERE order_id = ?', [(int) $orderId]);
                self::$db->executeStatement('DELETE FROM ' . VL_DB_PREFIX . 'order_logs WHERE order_id = ?', [(int) $orderId]);
            }
            self::$db->executeStatement('DELETE FROM ' . VL_DB_PREFIX . 'orders WHERE subscription_id = ?', [$gatewayId]);
            self::$db->executeStatement('DELETE FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?', [$gatewayId]);
        }
    }
}
