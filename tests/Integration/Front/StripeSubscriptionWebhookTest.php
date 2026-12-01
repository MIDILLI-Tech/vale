<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Front;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\RequestFactory;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;

/**
 * Drives the real Stripe subscription webhook with signed fake events, so the
 * whole lifecycle — checkout creates the subscription, invoice records the
 * payment, deleted removes access — runs without talking to Stripe.
 *
 * PayPal cannot be exercised this way: its webhook is verified through PayPal's
 * API (fail-closed), so an offline test would only assert the rejection path.
 */
#[CoversNothing]
final class StripeSubscriptionWebhookTest extends TestCase
{
    private const WEBHOOK_SECRET = 'whsec_e2e_test';
    private const STRIPE_SUB_ID  = 'sub_e2e_test_1';
    private const PLAN_TAG       = 'e2e-plan-tag';

    private App $app;
    private static string $testDbPath;
    private static ?DbalConnection $db = null;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_stripe_e2e_' . bin2hex(random_bytes(8)) . '.sqlite';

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

        // The gateway reads its secret while the container is built, so the
        // fake credentials must be in the database before the first boot.
        $app      = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $settings = $app->getContainer()->get(DbalSettingsRepository::class);
        $settings->set('stripe_secret_key', 'sk_test_e2e', 'payment');
        $settings->set('stripe_webhook_secret', self::WEBHOOK_SECRET, 'payment');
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

        $this->resetFixtures();
    }

    protected function tearDown(): void
    {
        $this->resetFixtures();
    }

    public function testCheckoutSessionCreatesTheSubscriptionAndRecordsThePayment(): void
    {
        $event                 = $this->checkoutEvent();
        [$payload, $signature] = $this->sign($event);

        $settings = $this->app->getContainer()->get(DbalSettingsRepository::class);
        self::assertSame(self::WEBHOOK_SECRET, $settings->get('stripe_webhook_secret'));

        $gateway = $this->app->getContainer()->get(\ValeApp\Infrastructure\Payment\StripeGateway::class);
        self::assertNotNull($gateway->handleWebhook($payload, $signature), 'The signed event must parse');

        $response = $this->sendEvent($event);

        self::assertSame(200, $response->getStatusCode());

        $subscription = self::$db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [self::STRIPE_SUB_ID],
        );

        self::assertIsArray($subscription);
        self::assertSame('stripe', $subscription['gateway']);
        self::assertSame('active', $subscription['status']);
        self::assertNotEmpty($subscription['expires_at']);
        self::assertContains(self::PLAN_TAG, $this->subscriberTags());

        $order = self::$db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'orders WHERE subscription_id = ? AND order_type = ?',
            [self::STRIPE_SUB_ID, 'subscription'],
        );

        self::assertIsArray($order);
        self::assertSame('completed', $order['status']);
        self::assertEqualsWithDelta(9.99, (float) $order['total'], 0.001);
    }

    public function testSubscriptionDeletedRemovesAccessAndCancelsTheOrder(): void
    {
        $this->sendEvent($this->checkoutEvent());

        $response = $this->sendEvent([
            'type' => 'customer.subscription.deleted',
            'data' => ['object' => [
                'id'                   => self::STRIPE_SUB_ID,
                'status'               => 'canceled',
                'cancel_at_period_end' => false,
                'customer'             => 'cus_e2e_test',
            ]],
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('cancelled', $this->subscriptionStatus());
        self::assertNotContains(self::PLAN_TAG, $this->subscriberTags());

        $orderStatus = self::$db->fetchOne(
            'SELECT status FROM ' . VL_DB_PREFIX . 'orders WHERE subscription_id = ? AND order_type = ?',
            [self::STRIPE_SUB_ID, 'subscription'],
        );
        self::assertSame('cancelled', $orderStatus);
    }

    public function testAnInvalidSignatureCreatesNothing(): void
    {
        $payload = json_encode($this->checkoutEvent());

        $response = $this->app->handle(
            (new RequestFactory())->createRequest('POST', '/webhooks/stripe/subscriptions')
                ->withHeader('Stripe-Signature', 't=' . time() . ',v1=' . str_repeat('0', 64))
                ->withBody((new \Slim\Psr7\Factory\StreamFactory())->createStream((string) $payload)),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse(self::$db->fetchOne(
            'SELECT id FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [self::STRIPE_SUB_ID],
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function checkoutEvent(): array
    {
        return [
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id'             => 'cs_e2e_test',
                'subscription'   => self::STRIPE_SUB_ID,
                'customer'       => 'cus_e2e_test',
                'payment_status' => 'paid',
                'amount_total'   => 999,
                'currency'       => 'eur',
                'metadata'       => [
                    'plan_id' => (string) $this->planId(),
                    'user_id' => (string) $this->userId(),
                ],
            ]],
        ];
    }

    /**
     * @param array<string, mixed> $event
     * @return array{0: string, 1: string}
     */
    private function sign(array $event): array
    {
        $payload   = (string) json_encode($event);
        $timestamp = time();

        return [$payload, 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, self::WEBHOOK_SECRET)];
    }

    /**
     * @param array<string, mixed> $event
     */
    private function sendEvent(array $event): ResponseInterface
    {
        [$payload, $signature] = $this->sign($event);

        $request = (new RequestFactory())->createRequest('POST', '/webhooks/stripe/subscriptions')
            ->withHeader('Stripe-Signature', $signature)
            ->withBody((new \Slim\Psr7\Factory\StreamFactory())->createStream($payload));

        return $this->app->handle($request);
    }

    private function userId(): int
    {
        return (int) self::$db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'users ORDER BY id LIMIT 1');
    }

    private function planId(): int
    {
        return (int) self::$db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'membership_plans ORDER BY id LIMIT 1');
    }

    /**
     * @return list<string>
     */
    private function subscriberTags(): array
    {
        $subscriberId = self::$db->fetchOne(
            'SELECT id FROM ' . VL_DB_PREFIX . 'newsletter_subscribers WHERE user_id = ?',
            [$this->userId()],
        );

        if ($subscriberId === false) {
            return [];
        }

        return self::$db->fetchFirstColumn(
            'SELECT tag FROM ' . VL_DB_PREFIX . 'newsletter_subscriber_tags WHERE subscriber_id = ?',
            [(int) $subscriberId],
        );
    }

    private function subscriptionStatus(): string
    {
        return (string) self::$db->fetchOne(
            'SELECT status FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [self::STRIPE_SUB_ID],
        );
    }

    private function resetFixtures(): void
    {
        $prefix = VL_DB_PREFIX;

        self::$db->executeStatement("DELETE FROM {$prefix}orders WHERE subscription_id = ?", [self::STRIPE_SUB_ID]);
        self::$db->executeStatement("DELETE FROM {$prefix}user_subscriptions WHERE gateway_subscription_id = ?", [self::STRIPE_SUB_ID]);

        $userId = $this->userId();
        self::assertGreaterThan(0, $userId, 'The seed must provide a user.');

        self::$db->executeStatement(
            "DELETE FROM {$prefix}newsletter_subscriber_tags WHERE tag = ?",
            [self::PLAN_TAG],
        );

        $existing = self::$db->fetchOne(
            'SELECT id FROM ' . $prefix . 'newsletter_subscribers WHERE user_id = ?',
            [$userId],
        );
        if ($existing === false) {
            self::$db->insert($prefix . 'newsletter_subscribers', [
                'user_id' => $userId,
                'email'   => 'stripe-e2e-' . $userId . '@example.com',
                'status'  => 'confirmed',
                'token'   => bin2hex(random_bytes(16)),
            ]);
        }

        $planId = $this->planId();
        self::assertGreaterThan(0, $planId, 'The seed must provide a membership plan.');
        self::$db->executeStatement(
            "UPDATE {$prefix}membership_plans SET tag = ? WHERE id = ?",
            [self::PLAN_TAG, $planId],
        );
    }
}
