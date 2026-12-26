<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Front;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\RequestFactory;
use Slim\Views\Twig;
use ValeApp\Application\Mail\MailService;
use ValeApp\Domain\Mail\Port\MailInterface;
use ValeApp\Domain\Mail\ValueObject\MailMessage;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Infrastructure\Payment\PayPalGateway;
use ValeApp\Infrastructure\Payment\StripeGateway;
use ValeApp\Infrastructure\Theme\ThemeManager;
use ValeApp\Infrastructure\Translation\Translator;

/**
 * Drives the browser return URLs of the membership checkout with fake gateway
 * responses, so the subscription and its order are created exactly the way a
 * real Stripe Checkout or PayPal agreement return would create them.
 */
#[CoversNothing]
final class MembershipReturnPathsTest extends TestCase
{
    private const STRIPE_SESSION_ID  = 'cs_return_test';
    private const STRIPE_SUB_ID      = 'sub_return_test';
    private const TRIAL_SESSION_ID   = 'cs_trial_return';
    private const TRIAL_SUB_ID       = 'sub_trial_return';
    private const PAYPAL_TOKEN       = 'BA-RETURN-TEST';
    private const PAYPAL_AGREEMENT   = 'I-RETURNTEST';
    private const LIFETIME_PAYMENT   = 'PAYID-RETURNTEST';
    private const PLAN_TAG           = 'return-e2e-plan';

    private App $app;
    private static string $testDbPath;
    private static ?DbalConnection $db = null;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_membership_return_' . bin2hex(random_bytes(8)) . '.sqlite';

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

        $this->resetFixtures();
    }

    protected function tearDown(): void
    {
        $this->resetFixtures();
        $_SESSION = [];
    }

    public function testStripeReturnCreatesTheSubscriptionAndTheOrder(): void
    {
        $this->overrideGateways(function (string $method, string $url): array {
            if ($method === 'GET' && parse_url($url, PHP_URL_PATH) === '/v1/checkout/sessions/' . self::STRIPE_SESSION_ID) {
                return $this->respond(200, [
                    'id'             => self::STRIPE_SESSION_ID,
                    'payment_status' => 'paid',
                    'subscription'   => self::STRIPE_SUB_ID,
                    'amount_total'   => 999,
                    'currency'       => 'eur',
                ]);
            }

            return $this->unexpected($method, $url);
        });

        $response = $this->returnRequest('/membership/stripe-return?session_id=' . self::STRIPE_SESSION_ID);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/account/subscription', $response->getHeaderLine('Location'));

        $subscription = $this->subscriptionRow(self::STRIPE_SUB_ID);
        self::assertSame('stripe', $subscription['gateway']);
        self::assertSame('active', $subscription['status']);
        self::assertNotEmpty($subscription['expires_at']);
        self::assertContains(self::PLAN_TAG, $this->subscriberTags());

        $order = $this->orderRow(self::STRIPE_SUB_ID);
        self::assertSame('completed', $order['status']);
        self::assertEqualsWithDelta(9.99, (float) $order['total'], 0.001);
    }

    public function testPayPalAgreementReturnCreatesTheSubscriptionAndTheOrder(): void
    {
        $this->overrideGateways(function (string $method, string $url): array {
            $path = (string) parse_url($url, PHP_URL_PATH);

            if ($method === 'POST' && $path === '/v1/oauth2/token') {
                return $this->respond(200, ['access_token' => 'A21AA-return-test', 'expires_in' => 3600]);
            }

            if ($method === 'POST' && $path === '/v1/payments/billing-agreements/' . self::PAYPAL_TOKEN . '/agreement-execute') {
                return $this->respond(200, [
                    'id'    => self::PAYPAL_AGREEMENT,
                    'state' => 'Active',
                    'payer' => ['payer_info' => ['email' => 'payer@example.com']],
                ]);
            }

            return $this->unexpected($method, $url);
        });

        $response = $this->returnRequest('/membership/paypal-return?token=' . self::PAYPAL_TOKEN);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/account/subscription', $response->getHeaderLine('Location'));

        $subscription = $this->subscriptionRow(self::PAYPAL_AGREEMENT);
        self::assertSame('paypal', $subscription['gateway']);
        self::assertSame('active', $subscription['status']);
        self::assertNotEmpty($subscription['expires_at']);

        $order = $this->orderRow(self::PAYPAL_AGREEMENT);
        self::assertSame('completed', $order['status']);
        self::assertEqualsWithDelta(9.99, (float) $order['total'], 0.001);
    }

    public function testFreeTrialReturnSendsTheTrialEmail(): void
    {
        $this->setPlanTrialDays(3);

        $container = $this->app->getContainer();
        $mailer    = new RecordingMailer();
        $container->set(MailService::class, new MailService(
            $mailer,
            $container->get(Twig::class),
            $container->get(SettingsRepositoryInterface::class),
            $container->get(Translator::class),
            $container->get(ThemeManager::class),
        ));

        $this->overrideGateways(function (string $method, string $url): array {
            if ($method === 'GET' && parse_url($url, PHP_URL_PATH) === '/v1/checkout/sessions/' . self::TRIAL_SESSION_ID) {
                return $this->respond(200, [
                    'id'             => self::TRIAL_SESSION_ID,
                    'payment_status' => 'no_payment_required',
                    'subscription'   => self::TRIAL_SUB_ID,
                    'amount_total'   => 0,
                    'currency'       => 'eur',
                ]);
            }

            return $this->unexpected($method, $url);
        });

        $response = $this->returnRequest('/membership/stripe-return?session_id=' . self::TRIAL_SESSION_ID);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/account/subscription', $response->getHeaderLine('Location'));

        $subscription = $this->subscriptionRow(self::TRIAL_SUB_ID);
        self::assertSame('trialing', $subscription['status']);
        self::assertNotEmpty($subscription['trial_ends_at']);

        $trialOrders = self::$db->fetchAllAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'orders WHERE subscription_id = ?',
            [self::TRIAL_SUB_ID],
        );
        self::assertCount(1, $trialOrders);
        self::assertNull($trialOrders[0]['paid_at'], 'A free trial must not record a payment.');

        self::assertNotEmpty($mailer->messages, 'The customer must be told their trial started.');

        $trialMail = null;
        foreach ($mailer->messages as $message) {
            if (str_contains(strtolower($message->subject), 'free trial')) {
                $trialMail = $message;
                break;
            }
        }

        self::assertNotNull($trialMail, 'No trial-start email was sent.');
        self::assertStringContainsString(
            (new \DateTimeImmutable('+3 days'))->format('Y-m-d'),
            $trialMail->htmlBody,
            'The trial email must name the trial end date.',
        );
    }

    public function testPayPalLifetimeReturnCapturesThePaymentOnce(): void
    {
        $this->setPlanInterval('one_time');

        $this->overrideGateways(function (string $method, string $url): array {
            $path = (string) parse_url($url, PHP_URL_PATH);

            if ($method === 'POST' && $path === '/v1/oauth2/token') {
                return $this->respond(200, ['access_token' => 'A21AA-return-test', 'expires_in' => 3600]);
            }

            if ($method === 'POST' && $path === '/v2/checkout/orders/' . self::LIFETIME_PAYMENT . '/capture') {
                return $this->respond(200, [
                    'status'         => 'COMPLETED',
                    'purchase_units' => [[
                        'payments' => ['captures' => [['id' => 'CAPTURE-1']]],
                    ]],
                ]);
            }

            return $this->unexpected($method, $url);
        });

        $response = $this->returnRequest('/membership/paypal-return?paymentId=' . self::LIFETIME_PAYMENT);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/account/subscription', $response->getHeaderLine('Location'));

        $gatewayId    = 'LIFETIME-' . self::LIFETIME_PAYMENT;
        $subscription = $this->subscriptionRow($gatewayId);
        self::assertSame('paypal', $subscription['gateway']);
        self::assertSame('active', $subscription['status']);

        $orders = self::$db->fetchAllAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'orders WHERE subscription_id = ?',
            [$gatewayId],
        );
        self::assertCount(1, $orders, 'The lifetime capture must be recorded exactly once.');
        self::assertSame('completed', $orders[0]['status']);
    }

    public function testStripeReturnRejectsASessionPaidForAnotherPlan(): void
    {
        $this->overrideGateways(fn (string $method, string $url): array => $this->respond(200, [
            'id'             => self::STRIPE_SESSION_ID,
            'payment_status' => 'paid',
            'subscription'   => self::STRIPE_SUB_ID,
            'amount_total'   => 100,
            'currency'       => 'eur',
            'metadata'       => ['plan_id' => (string) ($this->planId() + 1000), 'user_id' => (string) $this->userId()],
        ]));

        $response = $this->returnRequest('/membership/stripe-return?session_id=' . self::STRIPE_SESSION_ID);

        self::assertSame('/membership', $response->getHeaderLine('Location'));
        $this->assertNoSubscription(self::STRIPE_SUB_ID);
    }

    public function testStripeReturnAfterTheWebhookDoesNotDuplicateTheMembership(): void
    {
        $container = $this->app->getContainer();
        $plan      = $container->get(\ValeApp\Domain\Membership\Repository\PlanRepositoryInterface::class)->findById($this->planId());
        $container->get(\ValeApp\Application\Membership\SubscriptionService::class)
            ->createSubscription($this->userId(), $plan, 'stripe', self::STRIPE_SUB_ID);

        $this->overrideGateways(fn (string $method, string $url): array => $this->respond(200, [
            'id'             => self::STRIPE_SESSION_ID,
            'payment_status' => 'paid',
            'subscription'   => self::STRIPE_SUB_ID,
            'amount_total'   => 750,
            'currency'       => 'eur',
        ]));
        $this->returnRequest('/membership/stripe-return?session_id=' . self::STRIPE_SESSION_ID);

        self::assertSame(1, (int) self::$db->fetchOne(
            'SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [self::STRIPE_SUB_ID],
        ));
        $order = $this->orderRow(self::STRIPE_SUB_ID);
        self::assertEqualsWithDelta(7.5, (float) $order['total'], 0.001, 'The collected amount is recorded, not the plan price.');
        self::assertSame('EUR', $order['currency']);
    }

    public function testALifetimeReturnRejectsAForeignOrTooCheapPayment(): void
    {
        $this->setPlanInterval('one_time');
        foreach ([
            ['reference_id' => 'SHOP-1', 'value' => '9999.00'],
            ['reference_id' => 'default', 'value' => '0.01'],
        ] as $case) {
            $this->overrideGateways(fn (string $method, string $url): array => $this->respond(200, [
                'access_token'   => 'A21AA-return-test',
                'expires_in'     => 3600,
                'status'         => 'COMPLETED',
                'purchase_units' => [[
                    'reference_id' => $case['reference_id'],
                    'payments'     => ['captures' => [[
                        'id'     => 'CAPTURE-X',
                        'status' => 'COMPLETED',
                        'amount' => ['value' => $case['value'], 'currency_code' => 'USD'],
                    ]]],
                ]],
            ]));

            $this->returnRequest('/membership/paypal-return?paymentId=' . self::LIFETIME_PAYMENT);
            $this->assertNoSubscription('LIFETIME-' . self::LIFETIME_PAYMENT);
        }
    }

    public function testALifetimePurchaseIsCompletedOnceWithoutTheBrowserReturn(): void
    {
        $this->setPlanInterval('one_time');
        $container = $this->app->getContainer();
        $service   = $container->get(\ValeApp\Application\Membership\SubscriptionService::class);
        $plan      = $container->get(\ValeApp\Domain\Membership\Repository\PlanRepositoryInterface::class)->findById($this->planId());
        $orderId   = $service->createPendingLifetimeOrder(
            $this->userId(),
            $plan,
            'paypal',
            'SUB-PAY-LIFETIMETEST',
            self::LIFETIME_PAYMENT,
            99.0,
            'EUR',
            [],
        );
        $this->assertNoSubscription('LIFETIME-' . self::LIFETIME_PAYMENT);

        self::assertTrue($service->activateLifetimeOrder($orderId, 'CAPTURE-1'));
        self::assertFalse($service->activateLifetimeOrder($orderId, 'CAPTURE-1'));

        self::assertSame('active', $this->subscriptionRow('LIFETIME-' . self::LIFETIME_PAYMENT)['status']);
        $order = $this->orderRow('LIFETIME-' . self::LIFETIME_PAYMENT);
        self::assertSame('completed', $order['status']);
        self::assertSame('CAPTURE-1', $order['transaction_id']);
    }

    public function testAPayPalTrialIsNotGrantedTwiceAndBillsFromItsEnd(): void
    {
        $this->setPlanTrialDays(7);
        self::$db->executeStatement(
            'UPDATE ' . VL_DB_PREFIX . "membership_plans SET gateway = 'paypal', trial_price = '1.00' WHERE id = ?",
            [$this->planId()],
        );

        $sent = [];
        $this->overrideGateways(function (string $method, string $url, array $headers, ?string $body) use (&$sent): array {
            $path        = (string) parse_url($url, PHP_URL_PATH);
            $sent[$path] = json_decode((string) $body, true);

            return match ($path) {
                '/v1/payments/billing-plans'      => $this->respond(201, ['id' => 'P-1']),
                '/v1/payments/billing-agreements' => $this->respond(201, ['links' => [
                    ['rel' => 'approval_url', 'href' => 'https://paypal.example/approve'],
                    ['rel' => 'execute', 'href' => 'https://paypal.example/BA-1'],
                ]]),
                default                           => $this->respond(200, ['access_token' => 'token', 'expires_in' => 3600]),
            };
        });

        $controller = $this->app->getContainer()->get(\ValeApp\App\Controllers\Front\MembershipCheckoutController::class);
        $response   = $controller->createSubscription(
            (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/membership/subscribe')
                ->withParsedBody(['plan_id' => $this->planId(), 'payment_method' => 'paypal']),
            new \Slim\Psr7\Response(),
        );

        self::assertSame('https://paypal.example/approve', $response->getHeaderLine('Location'));
        $plan = $sent['/v1/payments/billing-plans'];
        self::assertSame(['REGULAR'], array_column($plan['payment_definitions'], 'type'));
        self::assertSame('1.00', $plan['merchant_preferences']['setup_fee']['value']);
        self::assertSame(
            (new \DateTimeImmutable('+7 days'))->format('Y-m-d'),
            substr((string) $sent['/v1/payments/billing-agreements']['start_date'], 0, 10),
        );
    }

    public function testThePayPalWebhookGrantsALifetimeMembershipOnlyForTheFullAmount(): void
    {
        $this->setPlanInterval('one_time');
        $container = $this->app->getContainer();
        $plan      = $container->get(\ValeApp\Domain\Membership\Repository\PlanRepositoryInterface::class)->findById($this->planId());
        $container->get(\ValeApp\Application\Membership\SubscriptionService::class)->createPendingLifetimeOrder(
            $this->userId(),
            $plan,
            'paypal',
            'SUB-PAY-WEBHOOKTEST',
            self::LIFETIME_PAYMENT,
            99.0,
            'EUR',
            [],
        );
        $routes = fn (string $method, string $url): array => $this->respond(200, [
            'access_token'        => 'token',
            'expires_in'          => 3600,
            'verification_status' => 'SUCCESS',
        ]);
        $container->set(PayPalGateway::class, new PayPalGateway('id', 'secret', true, '', '', 'WH-ID', $routes));

        $send = fn (string $amount): int => $this->app->handle(
            (new RequestFactory())->createRequest('POST', '/webhooks/paypal')
                ->withHeader('Paypal-Auth-Algo', 'SHA256withRSA')
                ->withHeader('Paypal-Cert-Url', 'https://api.sandbox.paypal.com/cert')
                ->withHeader('Paypal-Transmission-Id', 'T-1')
                ->withHeader('Paypal-Transmission-Sig', 'sig')
                ->withHeader('Paypal-Transmission-Time', '2027-01-01T00:00:00Z')
                ->withBody((new \Slim\Psr7\Factory\StreamFactory())->createStream((string) json_encode([
                    'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
                    'resource'   => [
                        'id'        => 'CAPTURE-W',
                        'custom_id' => 'SUB-PAY-WEBHOOKTEST',
                        'amount'    => ['value' => $amount, 'currency_code' => 'EUR'],
                    ],
                ]))),
        )->getStatusCode();

        self::assertSame(200, $send('1.00'));
        $this->assertNoSubscription('LIFETIME-' . self::LIFETIME_PAYMENT);

        self::assertSame(200, $send('99.00'));
        self::assertSame(200, $send('99.00'));
        self::assertSame('active', $this->subscriptionRow('LIFETIME-' . self::LIFETIME_PAYMENT)['status']);
        self::assertSame('CAPTURE-W', $this->orderRow('LIFETIME-' . self::LIFETIME_PAYMENT)['transaction_id']);
    }

    private function assertNoSubscription(string $gatewayId): void
    {
        self::assertFalse(self::$db->fetchOne(
            'SELECT id FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [$gatewayId],
        ));
    }

    private function returnRequest(string $url): ResponseInterface
    {
        return $this->app->handle((new RequestFactory())->createRequest('GET', $url));
    }

    /**
     * Swaps the real gateways for instances that answer from $routes.
     *
     * @param callable(string, string, array<string>, ?string, int): array<string, mixed> $routes
     */
    private function overrideGateways(callable $routes): void
    {
        $container = $this->app->getContainer();
        $container->set(
            StripeGateway::class,
            new StripeGateway('sk_test_return', '', [], \Closure::fromCallable($routes)),
        );
        $container->set(
            PayPalGateway::class,
            new PayPalGateway(
                'paypal-client',
                'paypal-secret',
                true,
                '',
                '',
                '',
                \Closure::fromCallable($routes),
            ),
        );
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

    /**
     * @return array{ok: bool, status: int, body: string, headers: string, error: string}
     */
    private function unexpected(string $method, string $url): array
    {
        return $this->respond(500, ['error' => ['message' => 'Unexpected ' . $method . ' ' . $url]]);
    }

    /** @return array<string, mixed> */
    private function subscriptionRow(string $gatewayId): array
    {
        $row = self::$db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [$gatewayId],
        );

        self::assertIsArray($row, 'The return path must create the subscription for ' . $gatewayId);

        return $row;
    }

    /** @return array<string, mixed> */
    private function orderRow(string $gatewayId): array
    {
        $row = self::$db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'orders WHERE subscription_id = ? AND order_type = ?',
            [$gatewayId, 'subscription'],
        );

        self::assertIsArray($row, 'The return path must record the order for ' . $gatewayId);

        return $row;
    }

    /** @return list<string> */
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

    private function userId(): int
    {
        $userId = (int) self::$db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'users ORDER BY id LIMIT 1');
        self::assertGreaterThan(0, $userId, 'The seed must provide a user.');

        return $userId;
    }

    private function planId(): int
    {
        $planId = (int) self::$db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'membership_plans ORDER BY id LIMIT 1');
        self::assertGreaterThan(0, $planId, 'The seed must provide a membership plan.');

        return $planId;
    }

    private function setPlanInterval(string $interval): void
    {
        self::$db->executeStatement(
            'UPDATE ' . VL_DB_PREFIX . 'membership_plans SET plan_interval = ? WHERE id = ?',
            [$interval, $this->planId()],
        );
    }

    private function setPlanTrialDays(int $days): void
    {
        self::$db->executeStatement(
            'UPDATE ' . VL_DB_PREFIX . 'membership_plans SET trial_days = ? WHERE id = ?',
            [$days, $this->planId()],
        );
    }

    private function resetFixtures(): void
    {
        $prefix = VL_DB_PREFIX;

        $gatewayIds = [
            self::STRIPE_SUB_ID,
            self::TRIAL_SUB_ID,
            self::PAYPAL_AGREEMENT,
            'LIFETIME-' . self::LIFETIME_PAYMENT,
        ];
        $orderIds   = self::$db->fetchFirstColumn(
            "SELECT id FROM {$prefix}orders WHERE subscription_id IN (?, ?, ?, ?)",
            $gatewayIds,
        );
        foreach ($orderIds as $orderId) {
            self::$db->executeStatement("DELETE FROM {$prefix}order_items WHERE order_id = ?", [(int) $orderId]);
            self::$db->executeStatement("DELETE FROM {$prefix}order_logs WHERE order_id = ?", [(int) $orderId]);
        }
        self::$db->executeStatement(
            "DELETE FROM {$prefix}orders WHERE subscription_id IN (?, ?, ?, ?)",
            $gatewayIds,
        );
        self::$db->executeStatement(
            "DELETE FROM {$prefix}user_subscriptions WHERE gateway_subscription_id IN (?, ?, ?, ?)",
            $gatewayIds,
        );
        self::$db->executeStatement(
            "DELETE FROM {$prefix}newsletter_subscriber_tags WHERE tag = ?",
            [self::PLAN_TAG],
        );

        $userId   = $this->userId();
        $existing = self::$db->fetchOne(
            'SELECT id FROM ' . $prefix . 'newsletter_subscribers WHERE user_id = ?',
            [$userId],
        );
        if ($existing === false) {
            self::$db->insert($prefix . 'newsletter_subscribers', [
                'user_id' => $userId,
                'email'   => 'return-e2e-' . $userId . '@example.com',
                'status'  => 'confirmed',
                'tier'    => 'free',
                'token'   => bin2hex(random_bytes(16)),
            ]);
        }

        $planId = $this->planId();
        self::$db->executeStatement(
            "UPDATE {$prefix}membership_plans
             SET plan_interval = 'monthly', trial_days = 0, trial_tag = NULL, price = '9.99', trial_price = '0.00', tag = ?
             WHERE id = ?",
            [self::PLAN_TAG, $planId],
        );

        $_SESSION['user_id']                               = $userId;
        $_SESSION['stripe_pending_plan_id']                = $planId;
        $_SESSION['paypal_pending_plan_id']                = $planId;
        $_SESSION['membership_discount_amount_' . $planId] = 0.0;
        $_SESSION['membership_setup_fee_' . $planId]       = 0.0;
    }
}

/**
 * Collects the transactional mail the checkout flow sends instead of
 * delivering it.
 */
final class RecordingMailer implements MailInterface
{
    /** @var list<MailMessage> */
    public array $messages = [];

    public function send(MailMessage $message): void
    {
        $this->messages[] = $message;
    }

    public function sendBatch(array $messages): void
    {
        foreach ($messages as $message) {
            $this->send($message);
        }
    }

    public function getMaxBatchSize(): int
    {
        return 50;
    }

    public function driverName(): string
    {
        return 'log';
    }
}
