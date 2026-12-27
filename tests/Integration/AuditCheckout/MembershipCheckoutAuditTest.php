<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditCheckout;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\RequestFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use ValeApp\App\Controllers\Front\MembershipCheckoutController;
use ValeApp\Application\Mail\MailService;
use ValeApp\Application\Membership\SubscriptionService;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Infrastructure\Payment\PayPalGateway;
use ValeApp\Infrastructure\Payment\StripeGateway;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;

#[CoversNothing]
final class MembershipCheckoutAuditTest extends TestCase
{
    private App $app;
    private static string $testDbPath;
    private static ?DbalConnection $db = null;
    private int $userId                = 0;
    private int $planId                = 0;

    private const EXTRA_PLAN_SLUG = 'audit-expensive-plan';

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_membership_audit_' . bin2hex(random_bytes(8)) . '.sqlite';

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
        $_SESSION = [];

        /** @var App $app */
        $app       = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->app = $app;

        if (self::$db === null) {
            self::$db = $app->getContainer()->get(DbalConnection::class);
        }

        $this->cleanupFixtures();

        $this->userId = (int) self::$db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'users ORDER BY id LIMIT 1');
        $this->planId = (int) self::$db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'membership_plans ORDER BY id LIMIT 1');
        self::assertGreaterThan(0, $this->userId);
        self::assertGreaterThan(0, $this->planId);

        self::$db->executeStatement(
            'UPDATE ' . VL_DB_PREFIX . "membership_plans SET price = '9.99', plan_interval = 'monthly', trial_days = 0, trial_price = '0.00', gateway = 'stripe', tag = 'audit-plan', trial_tag = NULL WHERE id = ?",
            [$this->planId],
        );

        $this->ensureSubscriber();

        /** @var DbalSettingsRepository $settings */
        $settings = $this->app->getContainer()->get(DbalSettingsRepository::class);
        $settings->set('subscriptions_enabled', '1', 'general');
        $settings->set('paypal_enabled', '1', 'ecommerce');
        $settings->set('stripe_enabled', '1', 'ecommerce');
        $settings->set('currency', 'USD', 'ecommerce');
        $settings->set('allowed_currencies', '', 'ecommerce');
        $settings->set('blocked_currencies', '', 'ecommerce');

        $_SESSION['user_id'] = $this->userId;
    }

    protected function tearDown(): void
    {
        $this->cleanupFixtures();
        $_SESSION = [];
    }

    public function testPayPalAgreementTokenMustMatchPendingCheckout(): void
    {
        self::$db->insert(VL_DB_PREFIX . 'membership_plans', [
            'name'          => 'Expensive Plan',
            'slug'          => self::EXTRA_PLAN_SLUG,
            'price'         => '99.00',
            'plan_interval' => 'monthly',
            'gateway'       => 'paypal',
            'tag'           => 'audit-expensive',
            'is_active'     => 1,
        ]);
        $expensivePlanId = (int) self::$db->lastInsertId();

        $this->overrideGateways(function (string $method, string $url): array {
            $path = (string) parse_url($url, PHP_URL_PATH);

            if ($method === 'POST' && $path === '/v1/oauth2/token') {
                return $this->respond(200, ['access_token' => 'tok', 'expires_in' => 3600]);
            }
            if ($method === 'POST' && $path === '/v1/payments/billing-plans') {
                return $this->respond(201, ['id' => 'P-EXP']);
            }
            if ($method === 'PATCH' && str_starts_with($path, '/v1/payments/billing-plans/')) {
                return $this->respond(204, []);
            }
            if ($method === 'POST' && $path === '/v1/payments/billing-agreements') {
                return $this->respond(201, ['links' => [
                    ['rel' => 'approval_url', 'href' => 'https://paypal.example/approve-exp'],
                    ['rel' => 'execute', 'href' => 'https://paypal.example/BA-EXP'],
                ]]);
            }
            if ($method === 'POST' && $path === '/v1/payments/billing-agreements/BA-CHEAP/agreement-execute') {
                return $this->respond(200, ['id' => 'I-CHEAP', 'state' => 'Active']);
            }

            return $this->respond(500, ['error' => ['message' => 'Unexpected ' . $method . ' ' . $url]]);
        });

        /** @var MembershipCheckoutController $controller */
        $controller = $this->app->getContainer()->get(MembershipCheckoutController::class);

        $start = $controller->createSubscription(
            (new ServerRequestFactory())
                ->createServerRequest('POST', '/membership/subscribe')
                ->withParsedBody(['plan_id' => (string) $expensivePlanId, 'payment_method' => 'paypal']),
            new Response(),
        );
        self::assertSame('https://paypal.example/approve-exp', $start->getHeaderLine('Location'));

        $controller->paypalReturn(
            (new RequestFactory())->createRequest('GET', '/membership/paypal-return?token=BA-CHEAP'),
            new Response(),
        );

        self::assertSame(
            0,
            (int) self::$db->fetchOne(
                'SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
                ['I-CHEAP'],
            ),
            'An agreement token from another checkout must not activate the pending plan.',
        );
    }

    public function testLifetimeSubscriptionCanBeCancelledWithoutCallingStripe(): void
    {
        self::$db->insert(VL_DB_PREFIX . 'user_subscriptions', [
            'user_id'                 => $this->userId,
            'plan_id'                 => $this->planId,
            'gateway'                 => 'stripe',
            'gateway_subscription_id' => 'LIFETIME-PAY-CANCEL',
            'status'                  => 'active',
            'created_at'              => date('Y-m-d H:i:s'),
            'updated_at'              => date('Y-m-d H:i:s'),
        ]);

        $stripeCalls = [];
        $this->overrideGateways(function (string $method, string $url) use (&$stripeCalls): array {
            $stripeCalls[] = $method . ' ' . $url;
            return $this->respond(400, ['error' => ['message' => 'No such subscription']]);
        });

        /** @var MembershipCheckoutController $controller */
        $controller = $this->app->getContainer()->get(MembershipCheckoutController::class);
        $response   = $controller->cancel(
            (new ServerRequestFactory())->createServerRequest('POST', '/membership/cancel'),
            new Response(),
        );

        self::assertSame('/account/subscription', $response->getHeaderLine('Location'));
        self::assertSame([], $stripeCalls, 'A lifetime subscription has no gateway agreement to cancel.');
        self::assertSame(
            'cancelled',
            (string) self::$db->fetchOne(
                'SELECT status FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
                ['LIFETIME-PAY-CANCEL'],
            ),
        );
    }

    public function testPayPalCancellationEndsSubscriptionImmediatelyLikeAccountPage(): void
    {
        self::$db->insert(VL_DB_PREFIX . 'user_subscriptions', [
            'user_id'                 => $this->userId,
            'plan_id'                 => $this->planId,
            'gateway'                 => 'paypal',
            'gateway_subscription_id' => 'I-PAYPAL-PARITY',
            'status'                  => 'active',
            'created_at'              => date('Y-m-d H:i:s'),
            'updated_at'              => date('Y-m-d H:i:s'),
        ]);
        $subscriberId = (int) self::$db->fetchOne(
            'SELECT id FROM ' . VL_DB_PREFIX . 'newsletter_subscribers WHERE user_id = ?',
            [$this->userId],
        );
        self::$db->insert(VL_DB_PREFIX . 'newsletter_subscriber_tags', [
            'subscriber_id' => $subscriberId,
            'tag'           => 'audit-plan',
        ]);

        $calls = [];
        $this->overrideGateways(function (string $method, string $url) use (&$calls): array {
            $calls[] = $method . ' ' . $url;
            $path    = (string) parse_url($url, PHP_URL_PATH);
            if ($method === 'POST' && $path === '/v1/oauth2/token') {
                return $this->respond(200, ['access_token' => 'tok', 'expires_in' => 3600]);
            }
            if ($method === 'POST' && $path === '/v1/payments/billing-agreements/I-PAYPAL-PARITY/cancel') {
                return $this->respond(204, []);
            }

            return $this->respond(500, ['error' => ['message' => 'Unexpected ' . $method . ' ' . $url]]);
        });

        /** @var MembershipCheckoutController $controller */
        $controller = $this->app->getContainer()->get(MembershipCheckoutController::class);
        $response   = $controller->cancel(
            (new ServerRequestFactory())->createServerRequest('POST', '/membership/cancel'),
            new Response(),
        );

        self::assertSame('/account/subscription', $response->getHeaderLine('Location'));
        self::assertTrue(
            in_array('POST https://api-m.sandbox.paypal.com/v1/payments/billing-agreements/I-PAYPAL-PARITY/cancel', $calls, true)
            || count(array_filter($calls, static fn (string $c): bool => str_ends_with($c, '/v1/payments/billing-agreements/I-PAYPAL-PARITY/cancel'))) === 1,
            'The PayPal agreement must be cancelled at the gateway.',
        );

        $row = self::$db->fetchAssociative(
            'SELECT status, cancel_at_period_end FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            ['I-PAYPAL-PARITY'],
        );
        self::assertIsArray($row);
        self::assertSame('cancelled', $row['status'], 'PayPal cancellations end the subscription immediately.');
        self::assertSame(0, (int) $row['cancel_at_period_end']);
        self::assertFalse(
            self::$db->fetchOne(
                'SELECT 1 FROM ' . VL_DB_PREFIX . 'newsletter_subscriber_tags WHERE subscriber_id = ? AND tag = ?',
                [$subscriberId, 'audit-plan'],
            ),
            'Immediate cancellations must remove the plan tag.',
        );
    }

    public function testDisabledGatewayCannotBeStartedByDirectPost(): void
    {
        /** @var DbalSettingsRepository $settings */
        $settings = $this->app->getContainer()->get(DbalSettingsRepository::class);
        $settings->set('paypal_enabled', '0', 'ecommerce');

        $gatewayCalls = [];
        $this->overrideGateways(function (string $method, string $url) use (&$gatewayCalls): array {
            $path            = (string) parse_url($url, PHP_URL_PATH);
            $gatewayCalls[]  = $method . ' ' . $path;
            if ($method === 'POST' && $path === '/v1/oauth2/token') {
                return $this->respond(200, ['access_token' => 'tok', 'expires_in' => 3600]);
            }
            if ($method === 'POST' && $path === '/v1/payments/billing-plans') {
                return $this->respond(201, ['id' => 'P-DISABLED']);
            }
            if ($method === 'PATCH' && str_starts_with($path, '/v1/payments/billing-plans/')) {
                return $this->respond(204, []);
            }
            if ($method === 'POST' && $path === '/v1/payments/billing-agreements') {
                return $this->respond(201, ['links' => [
                    ['rel' => 'approval_url', 'href' => 'https://paypal.example/approve-disabled'],
                    ['rel' => 'execute', 'href' => 'https://paypal.example/BA-DISABLED'],
                ]]);
            }

            return $this->respond(500, ['error' => ['message' => 'Unexpected ' . $method . ' ' . $url]]);
        });

        /** @var MembershipCheckoutController $controller */
        $controller = $this->app->getContainer()->get(MembershipCheckoutController::class);
        $response   = $controller->createSubscription(
            (new ServerRequestFactory())
                ->createServerRequest('POST', '/membership/subscribe')
                ->withParsedBody(['plan_id' => (string) $this->planId, 'payment_method' => 'paypal']),
            new Response(),
        );

        self::assertSame('/membership/checkout/' . $this->planId, $response->getHeaderLine('Location'));
        self::assertSame([], $gatewayCalls);
    }

    public function testPayPalOneTimeReturnRejectsCurrencyMismatch(): void
    {
        self::$db->executeStatement(
            'UPDATE ' . VL_DB_PREFIX . "membership_plans SET plan_interval = 'one_time' WHERE id = ?",
            [$this->planId],
        );

        $_SESSION['paypal_pending_plan_id'] = $this->planId;
        unset($_SESSION['paypal_pending_payment_id'], $_SESSION['paypal_pending_order_number']);

        $this->overrideGateways(function (string $method, string $url): array {
            $path = (string) parse_url($url, PHP_URL_PATH);
            if ($method === 'POST' && $path === '/v1/oauth2/token') {
                return $this->respond(200, ['access_token' => 'tok', 'expires_in' => 3600]);
            }
            if ($method === 'POST' && $path === '/v2/checkout/orders/PAYID-CURR/capture') {
                return $this->respond(200, [
                    'status'         => 'COMPLETED',
                    'purchase_units' => [[
                        'payments' => ['captures' => [[
                            'id'     => 'CAP-CURR',
                            'status' => 'COMPLETED',
                            'amount' => ['value' => '9.99', 'currency_code' => 'EUR'],
                        ]]],
                    ]],
                ]);
            }

            return $this->respond(500, ['error' => ['message' => 'Unexpected ' . $method . ' ' . $url]]);
        });

        /** @var MembershipCheckoutController $controller */
        $controller = $this->app->getContainer()->get(MembershipCheckoutController::class);
        $response   = $controller->paypalReturn(
            (new RequestFactory())->createRequest('GET', '/membership/paypal-return?paymentId=PAYID-CURR'),
            new Response(),
        );

        self::assertSame('/membership', $response->getHeaderLine('Location'));
        self::assertSame(
            0,
            (int) self::$db->fetchOne(
                'SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
                ['LIFETIME-PAYID-CURR'],
            ),
            'A payment in another currency must not activate a lifetime membership.',
        );
    }

    private function ensureSubscriber(): void
    {
        $existing = self::$db->fetchOne(
            'SELECT id FROM ' . VL_DB_PREFIX . 'newsletter_subscribers WHERE user_id = ?',
            [$this->userId],
        );
        if ($existing !== false) {
            return;
        }

        self::$db->insert(VL_DB_PREFIX . 'newsletter_subscribers', [
            'user_id' => $this->userId,
            'email'   => 'audit-member-' . $this->userId . '@example.com',
            'status'  => 'active',
            'tier'    => 'free',
            'token'   => bin2hex(random_bytes(8)),
        ]);
    }

    /** @param callable(string, string, array<string>, ?string, int): array<string, mixed> $routes */
    private function overrideGateways(callable $routes): void
    {
        $container = $this->app->getContainer();
        $stripe    = new StripeGateway('sk_test_audit', '', [], \Closure::fromCallable($routes));
        $paypal    = new PayPalGateway('client', 'secret', true, '', '', '', \Closure::fromCallable($routes));
        $container->set(StripeGateway::class, $stripe);
        $container->set(PayPalGateway::class, $paypal);
        $container->set(SubscriptionService::class, new SubscriptionService(
            $container->get(DbalConnection::class),
            $container->get(SubscriberRepositoryInterface::class),
            $container->get(PlanRepositoryInterface::class),
            $stripe,
            $paypal,
            $container->get(MailService::class),
        ));
    }

    /**
     * @param array<string, mixed> $body
     * @return array{ok: bool, status: int, body: string, headers: string, error: string}
     */
    private function respond(int $status, array $body): array
    {
        return [
            'ok'      => $status >= 200 && $status < 300,
            'status'  => $status,
            'body'    => (string) json_encode($body),
            'headers' => '',
            'error'   => '',
        ];
    }

    private function cleanupFixtures(): void
    {
        $prefix = VL_DB_PREFIX;

        self::$db->executeStatement(
            "DELETE FROM {$prefix}user_subscriptions WHERE gateway_subscription_id IN (?, ?, ?, ?)",
            ['I-CHEAP', 'LIFETIME-PAY-CANCEL', 'LIFETIME-PAYID-CURR', 'I-PAYPAL-PARITY'],
        );
        self::$db->executeStatement(
            "DELETE FROM {$prefix}orders WHERE subscription_id IN (?, ?, ?, ?)",
            ['I-CHEAP', 'LIFETIME-PAY-CANCEL', 'LIFETIME-PAYID-CURR', 'I-PAYPAL-PARITY'],
        );
        self::$db->executeStatement(
            'DELETE FROM ' . $prefix . 'newsletter_subscriber_tags WHERE tag = ?',
            ['audit-plan'],
        );
        self::$db->executeStatement(
            'DELETE FROM ' . $prefix . 'membership_plans WHERE slug = ?',
            [self::EXTRA_PLAN_SLUG],
        );
    }
}
