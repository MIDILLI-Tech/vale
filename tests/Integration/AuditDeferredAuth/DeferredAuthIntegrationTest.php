<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditDeferredAuth;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\RequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;

#[CoversNothing]
final class DeferredAuthIntegrationTest extends TestCase
{
    private const WEBHOOK_SECRET = 'whsec_deferred_auth';
    private const SUB_ID         = 'sub_deferred_zero_cycle';
    private const PLAN_TAG       = 'deferred-auth-plan-tag';

    private App $app;
    private static string $testDbPath;
    private static ?DbalConnection $db = null;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_deferred_auth_' . bin2hex(random_bytes(8)) . '.sqlite';

        $_ENV['APP_KEY']   = bin2hex(random_bytes(32));
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['DB_NAME']   = self::$testDbPath;

        putenv('APP_KEY=' . $_ENV['APP_KEY']);
        putenv('DB_DRIVER=sqlite');
        putenv('DB_NAME=' . self::$testDbPath);

        $wrapper = new \Phinx\Wrapper\TextWrapper(new \Phinx\Console\PhinxApplication(), [
            'configuration' => dirname(__DIR__, 3) . '/phinx.php',
            'environment'   => 'default',
        ]);
        $wrapper->getMigrate();
        $wrapper->getSeed();

        // The gateway reads its secrets while the container is built.
        $app      = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $settings = $app->getContainer()->get(DbalSettingsRepository::class);
        $settings->set('stripe_secret_key', 'sk_test_deferred', 'payment');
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
        $_SESSION = [];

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
        $_SESSION = [];
    }

    public function testZeroAmountRecurringInvoiceRenewsSubscriptionPeriod(): void
    {
        $userId = $this->userId();
        $planId = $this->planId();
        $now    = date('Y-m-d H:i:s');

        self::$db->insert(VL_DB_PREFIX . 'user_subscriptions', [
            'user_id'                 => $userId,
            'plan_id'                 => $planId,
            'gateway'                 => 'stripe',
            'gateway_subscription_id' => self::SUB_ID,
            'status'                  => 'active',
            'expires_at'              => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s'),
            'created_at'              => $now,
            'updated_at'              => $now,
        ]);

        $response = $this->sendStripeEvent([
            'type' => 'invoice.paid',
            'data' => ['object' => [
                'id'             => 'in_deferred_zero_cycle_1',
                'subscription'   => self::SUB_ID,
                'customer'       => 'cus_deferred',
                'amount_paid'    => 0,
                'currency'       => 'eur',
                'billing_reason' => 'subscription_cycle',
            ]],
        ]);

        self::assertSame(200, $response->getStatusCode());

        $row = self::$db->fetchAssociative(
            'SELECT status, expires_at FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [self::SUB_ID],
        );
        self::assertIsArray($row);
        self::assertSame('active', $row['status']);
        self::assertGreaterThan(
            new \DateTimeImmutable(),
            new \DateTimeImmutable((string) $row['expires_at']),
            'A 100% discounted recurring invoice must still roll the paid period forward.',
        );
        self::assertSame(
            0,
            (int) self::$db->fetchOne(
                'SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'orders WHERE subscription_id = ?',
                [self::SUB_ID],
            ),
            'A zero-amount invoice must not create a fake payment order.',
        );
    }

    public function testFlashMiddlewareRedirectsToConfiguredLoginPrefix(): void
    {
        $this->settings()->set('routing_login_prefix', '/signin');

        $_SESSION = [
            'user_id'         => 999999,
            'session_version' => 0,
        ];

        $response = $this->app->handle((new RequestFactory())->createRequest('GET', '/'));
        $location = $response->getHeaderLine('Location');

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('/signin', $location);
        self::assertStringNotContainsString('/login', $location);
    }

    public function testAuthMiddlewareRedirectsToConfiguredLoginPrefixInApplication(): void
    {
        $this->settings()->set('routing_login_prefix', '/signin');
        $_SESSION = [];

        $response = $this->app->handle((new RequestFactory())->createRequest('GET', '/admin/posts'));
        $location = $response->getHeaderLine('Location');

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('/signin', $location);
        self::assertStringNotContainsString('/login', $location);
    }

    public function testMembershipCheckoutRedirectsToConfiguredLoginPrefix(): void
    {
        $this->settings()->set('routing_login_prefix', '/signin');
        $this->settings()->set('subscriptions_enabled', '1', 'general');
        $_SESSION = [];

        $planId = $this->planId();
        self::$db->executeStatement(
            'UPDATE ' . VL_DB_PREFIX . 'membership_plans SET is_active = 1 WHERE id = ?',
            [$planId],
        );

        $response = $this->app->handle((new RequestFactory())->createRequest('GET', '/membership/checkout/' . $planId));
        $location = $response->getHeaderLine('Location');

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('/signin', $location);
        self::assertStringNotContainsString('/login', $location);
    }

    private function settings(): DbalSettingsRepository
    {
        return $this->app->getContainer()->get(DbalSettingsRepository::class);
    }

    /** @param array<string, mixed> $event */
    private function sendStripeEvent(array $event): ResponseInterface
    {
        $payload   = (string) json_encode($event);
        $timestamp = time();
        $signature = 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, self::WEBHOOK_SECRET);

        $request = (new RequestFactory())->createRequest('POST', '/webhooks/stripe/subscriptions')
            ->withHeader('Stripe-Signature', $signature)
            ->withBody((new StreamFactory())->createStream($payload));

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

    private function resetFixtures(): void
    {
        $prefix = VL_DB_PREFIX;

        self::$db->executeStatement(
            'DELETE FROM ' . $prefix . 'orders WHERE subscription_id = ?',
            [self::SUB_ID],
        );
        self::$db->executeStatement(
            'DELETE FROM ' . $prefix . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [self::SUB_ID],
        );
        self::$db->executeStatement(
            'DELETE FROM ' . $prefix . 'newsletter_subscriber_tags WHERE tag = ?',
            [self::PLAN_TAG],
        );

        $userId = $this->userId();
        self::assertGreaterThan(0, $userId);
        $planId = $this->planId();
        self::assertGreaterThan(0, $planId);

        $existing = self::$db->fetchOne(
            'SELECT id FROM ' . $prefix . 'newsletter_subscribers WHERE user_id = ?',
            [$userId],
        );
        if ($existing === false) {
            self::$db->insert($prefix . 'newsletter_subscribers', [
                'user_id' => $userId,
                'email'   => 'deferred-auth-' . $userId . '@example.com',
                'status'  => 'confirmed',
                'token'   => bin2hex(random_bytes(16)),
            ]);
        }

        self::$db->executeStatement(
            'UPDATE ' . $prefix . 'membership_plans SET tag = ? WHERE id = ?',
            [self::PLAN_TAG, $planId],
        );
    }
}
