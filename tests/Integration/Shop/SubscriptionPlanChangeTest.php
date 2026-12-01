<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Shop;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Slim\App;
use ValeApp\Application\Membership\SubscriptionService;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Infrastructure\Payment\StripeGateway;

/**
 * A plan change updates the Stripe subscription and the local record in one
 * step, including the tag the subscriber carries.
 */
#[CoversNothing]
final class SubscriptionPlanChangeTest extends TestCase
{
    private const GATEWAY_ID = 'sub_plan_change_test';

    private App $app;
    private static string $testDbPath;
    private static ?DbalConnection $db = null;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_plan_change_' . bin2hex(random_bytes(8)) . '.sqlite';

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

    public function testChangingThePlanUpdatesStripeAndTheLocalRecord(): void
    {
        [$userId, $planA, $planB] = $this->fixture();

        $service = $this->serviceStub($calls);

        $service->createSubscription($userId, $planA, 'stripe', self::GATEWAY_ID, 'active');
        $service->assignPlanTag($this->subscriber($userId), $planA);

        $expiresBefore = $this->subscriptionField('expires_at');

        $service->changePlan($userId, $planB, 1999, 'EUR');

        self::assertSame($planB->getId(), (int) $this->subscriptionField('plan_id'));
        self::assertSame('active', (string) $this->subscriptionField('status'));
        self::assertSame($expiresBefore, $this->subscriptionField('expires_at'), 'The current period must not change.');

        $tags = $this->subscriberTags($userId);
        self::assertContains('plan-b-tag', $tags);
        self::assertNotContains('plan-a-tag', $tags);

        self::assertSame('GET /v1/subscriptions/' . self::GATEWAY_ID, $calls[0] ?? null);
        self::assertSame('POST /v1/subscriptions/' . self::GATEWAY_ID, $calls[1] ?? null);
    }

    public function testChangePlanOptionsListOnlyReachablePlans(): void
    {
        [$userId, $planA, $planB] = $this->fixture();

        self::$db->insert(VL_DB_PREFIX . 'membership_plans', [
            'name'          => 'Lifetime',
            'slug'          => 'lifetime-' . $userId,
            'price'         => '99.00',
            'plan_interval' => 'one_time',
            'gateway'       => 'stripe',
            'tag'           => 'lifetime-tag',
            'is_active'     => 1,
        ]);
        $lifetimeId = (int) self::$db->lastInsertId();

        $service = $this->serviceStub($calls);

        $options = $service->changePlanOptions([
            'gateway' => 'stripe',
            'status'  => 'active',
            'plan_id' => $planA->getId(),
        ]);
        $ids = array_map(static fn ($plan): int => (int) $plan->getId(), $options);

        self::assertContains($planB->getId(), $ids);
        self::assertNotContains($planA->getId(), $ids, 'The current plan is not offered again.');
        self::assertNotContains($lifetimeId, $ids, 'One-time plans cannot be switched to.');
        self::assertNotContains(
            'one_time',
            array_map(static fn ($plan): string => $plan->getInterval(), $options),
        );

        self::assertSame([], $service->changePlanOptions(['gateway' => 'paypal', 'status' => 'active']));
        self::assertSame([], $service->changePlanOptions(['gateway' => 'stripe', 'status' => 'cancelling']));
    }

    public function testPayPalSubscriptionsCannotChangePlan(): void
    {
        [$userId, $planA, $planB] = $this->fixture();

        $service = $this->serviceStub($calls);
        $service->createSubscription($userId, $planA, 'paypal', self::GATEWAY_ID, 'active');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('only available for Stripe');

        $service->changePlan($userId, $planB, 1999, 'EUR');
    }

    /**
     * @param list<string>|null $calls
     */
    private function serviceStub(?array &$calls): SubscriptionService
    {
        $container = $this->app->getContainer();
        $calls     = [];

        $stripe = new StripeGateway('sk_test_plan_change', '', [], function (string $method, string $url) use (&$calls): array {
            $calls[] = $method . ' ' . parse_url($url, PHP_URL_PATH);

            if ($method === 'GET') {
                return $this->respond([
                    'id'    => self::GATEWAY_ID,
                    'items' => ['data' => [[
                        'id'    => 'si_test_1',
                        'price' => ['product' => 'prod_test_1', 'recurring' => ['interval' => 'month']],
                    ]]],
                ]);
            }

            return $this->respond(['id' => self::GATEWAY_ID, 'status' => 'active']);
        });

        return new SubscriptionService(
            $container->get(DbalConnection::class),
            $container->get(\ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface::class),
            $container->get(PlanRepositoryInterface::class),
            $stripe,
            null,
        );
    }

    /**
     * @param array<string, mixed> $body
     * @return array{ok: bool, status: int, body: string, headers: string, error: string}
     */
    private function respond(array $body): array
    {
        return [
            'ok'      => true,
            'status'  => 200,
            'body'    => (string) json_encode($body),
            'headers' => '',
            'error'   => '',
        ];
    }

    /**
     * @return array{0: int, 1: \ValeApp\Domain\Membership\Entity\MembershipPlan, 2: \ValeApp\Domain\Membership\Entity\MembershipPlan}
     */
    private function fixture(): array
    {
        $prefix = VL_DB_PREFIX;

        $userId = (int) self::$db->fetchOne('SELECT id FROM ' . $prefix . 'users ORDER BY id LIMIT 1');
        self::assertGreaterThan(0, $userId, 'The seed must provide a user.');

        if (self::$db->fetchOne('SELECT id FROM ' . $prefix . 'newsletter_subscribers WHERE user_id = ?', [$userId]) === false) {
            self::$db->insert($prefix . 'newsletter_subscribers', [
                'user_id' => $userId,
                'email'   => 'plan-change-' . $userId . '@example.com',
                'status'  => 'active',
                'tier'    => 'free',
                'token'   => bin2hex(random_bytes(8)),
            ]);
        }

        $plans = $this->app->getContainer()->get(PlanRepositoryInterface::class);

        $planA = $plans->findById((int) self::$db->fetchOne('SELECT id FROM ' . $prefix . 'membership_plans ORDER BY id LIMIT 1'));
        self::assertNotNull($planA);

        self::$db->update(
            $prefix . 'membership_plans',
            ['plan_interval' => 'monthly', 'price' => '9.99', 'tag' => 'plan-a-tag', 'trial_days' => 0, 'trial_tag' => null],
            ['id' => $planA->getId()],
        );

        self::$db->insert($prefix . 'membership_plans', [
            'name'          => 'Plan B',
            'slug'          => 'plan-b-' . $userId,
            'price'         => '19.99',
            'plan_interval' => 'monthly',
            'gateway'       => 'stripe',
            'tag'           => 'plan-b-tag',
            'is_active'     => 1,
        ]);
        $planB = $plans->findById((int) self::$db->lastInsertId());
        self::assertNotNull($planB);

        return [$userId, $planA, $planB];
    }

    private function subscriber(int $userId): \ValeApp\Domain\Newsletter\Entity\Subscriber
    {
        $repository = $this->app->getContainer()->get(\ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface::class);
        $subscriber = $repository->findByUserId($userId);
        self::assertNotNull($subscriber);

        return $subscriber;
    }

    /** @return list<string> */
    private function subscriberTags(int $userId): array
    {
        $subscriberId = self::$db->fetchOne(
            'SELECT id FROM ' . VL_DB_PREFIX . 'newsletter_subscribers WHERE user_id = ?',
            [$userId],
        );

        if ($subscriberId === false) {
            return [];
        }

        return self::$db->fetchFirstColumn(
            'SELECT tag FROM ' . VL_DB_PREFIX . 'newsletter_subscriber_tags WHERE subscriber_id = ?',
            [(int) $subscriberId],
        );
    }

    private function subscriptionField(string $column): mixed
    {
        return self::$db->fetchOne(
            'SELECT ' . $column . ' FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [self::GATEWAY_ID],
        );
    }

    private function cleanup(): void
    {
        $prefix = VL_DB_PREFIX;

        $orderIds = self::$db->fetchFirstColumn(
            'SELECT id FROM ' . $prefix . 'orders WHERE subscription_id = ?',
            [self::GATEWAY_ID],
        );
        foreach ($orderIds as $orderId) {
            self::$db->executeStatement('DELETE FROM ' . $prefix . 'order_items WHERE order_id = ?', [(int) $orderId]);
            self::$db->executeStatement('DELETE FROM ' . $prefix . 'order_logs WHERE order_id = ?', [(int) $orderId]);
        }

        self::$db->executeStatement('DELETE FROM ' . $prefix . 'orders WHERE subscription_id = ?', [self::GATEWAY_ID]);
        self::$db->executeStatement('DELETE FROM ' . $prefix . 'user_subscriptions WHERE gateway_subscription_id = ?', [self::GATEWAY_ID]);
        self::$db->executeStatement('DELETE FROM ' . $prefix . 'newsletter_subscriber_tags WHERE tag IN (?, ?)', ['plan-a-tag', 'plan-b-tag']);
        self::$db->executeStatement("DELETE FROM {$prefix}membership_plans WHERE slug LIKE 'plan-b-%' OR slug LIKE 'lifetime-%'");
    }
}
