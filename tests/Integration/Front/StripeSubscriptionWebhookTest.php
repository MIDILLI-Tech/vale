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

    public function testAFailedProrationInvoiceRollsThePlanChangeBack(): void
    {
        $calls  = [];
        $stripe = new \ValeApp\Infrastructure\Payment\StripeGateway(
            'sk_test_webhook',
            self::WEBHOOK_SECRET,
            [],
            function (string $method, string $url) use (&$calls): array {
                $calls[] = $method . ' ' . parse_url($url, PHP_URL_PATH);

                $body = $method === 'GET'
                    ? ['id' => self::STRIPE_SUB_ID, 'items' => ['data' => [['id' => 'si_1', 'price' => ['product' => 'prod_1']]]]]
                    : ['id' => self::STRIPE_SUB_ID, 'status' => 'active'];

                return ['ok' => true, 'status' => 200, 'body' => (string) json_encode($body), 'headers' => '', 'error' => ''];
            },
        );

        $container = $this->app->getContainer();
        $container->set(\ValeApp\Infrastructure\Payment\StripeGateway::class, $stripe);
        $container->set(\ValeApp\Application\Membership\SubscriptionService::class, new \ValeApp\Application\Membership\SubscriptionService(
            $container->get(DbalConnection::class),
            $container->get(\ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface::class),
            $container->get(\ValeApp\Domain\Membership\Repository\PlanRepositoryInterface::class),
            $stripe,
            null,
            null,
        ));

        $this->sendEvent($this->checkoutEvent());
        self::assertSame('active', $this->subscriptionStatus());

        $planA = $this->planId();
        self::$db->insert(VL_DB_PREFIX . 'membership_plans', [
            'name'          => 'Rollback Plan',
            'slug'          => 'rollback-' . bin2hex(random_bytes(4)),
            'price'         => '4.99',
            'plan_interval' => 'monthly',
            'gateway'       => 'stripe',
            'tag'           => 'rollback-tag',
            'is_active'     => 1,
        ]);
        $planB = (int) self::$db->lastInsertId();

        self::$db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            ['plan_id' => $planB, 'previous_plan_id' => $planA, 'plan_changed_at' => date('Y-m-d H:i:s')],
            ['gateway_subscription_id' => self::STRIPE_SUB_ID],
        );

        $response = $this->sendEvent($this->invoiceFailedEvent(499));
        self::assertSame(200, $response->getStatusCode());

        self::assertSame($planA, (int) self::$db->fetchOne(
            'SELECT plan_id FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [self::STRIPE_SUB_ID],
        ), 'The failed invoice must put the customer back on the old plan.');
        self::assertNull(self::$db->fetchOne(
            'SELECT previous_plan_id FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [self::STRIPE_SUB_ID],
        ));
        self::assertContains('POST /v1/invoices/in_e2e_failed/void', $calls, 'The uncollectible invoice must not be retried at the new price.');
        self::assertContains('POST /v1/subscriptions/' . self::STRIPE_SUB_ID, $calls);

        $note = self::$db->fetchOne(
            'SELECT note FROM ' . VL_DB_PREFIX . 'order_logs WHERE event = ? ORDER BY id DESC LIMIT 1',
            ['subscription_plan_change_rolled_back'],
        );
        self::assertIsString($note);
        self::assertStringContainsString('reverted to', $note);
    }

    public function testInvoicePaidRenewalExtendsTheMembershipAndRecordsTheOrder(): void
    {
        $this->sendEvent($this->checkoutEvent());
        self::assertSame('active', $this->subscriptionStatus());

        // The paid period has just run out; Stripe bills the next one.
        self::$db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            ['expires_at' => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')],
            ['gateway_subscription_id' => self::STRIPE_SUB_ID],
        );

        $response = $this->sendEvent($this->invoicePaidEvent(1999, 'in_renewal_1'));
        self::assertSame(200, $response->getStatusCode());

        $expiry = new \DateTimeImmutable((string) self::$db->fetchOne(
            'SELECT expires_at FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [self::STRIPE_SUB_ID],
        ));
        self::assertGreaterThan(new \DateTimeImmutable(), $expiry, 'A paid renewal must roll the period forward.');
        self::assertSame('active', $this->subscriptionStatus());

        $orders = self::$db->fetchAllAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'orders WHERE subscription_id = ? AND order_type = ?',
            [self::STRIPE_SUB_ID, 'subscription'],
        );
        self::assertCount(2, $orders, 'The renewal must add its own order next to the signup one.');
        self::assertContains(19.99, array_map(static fn (array $row): float => (float) $row['total'], $orders));
    }

    public function testZeroAmountTrialInvoiceDoesNotRecordAPayment(): void
    {
        $this->sendEvent($this->checkoutEvent());

        // A trial start sends a $0 invoice while the subscription still runs
        // on its trial end date.
        $trialEndsAt = (new \DateTimeImmutable('+3 days'))->format('Y-m-d H:i:s');
        self::$db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            ['status' => 'trialing', 'trial_ends_at' => $trialEndsAt, 'expires_at' => $trialEndsAt],
            ['gateway_subscription_id' => self::STRIPE_SUB_ID],
        );

        $response = $this->sendEvent($this->invoicePaidEvent(0, 'in_trial_1'));
        self::assertSame(200, $response->getStatusCode());

        self::assertSame('trialing', $this->subscriptionStatus(), 'A $0 invoice must not activate the trial early.');
        self::assertSame($trialEndsAt, self::$db->fetchOne(
            'SELECT expires_at FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [self::STRIPE_SUB_ID],
        ));
        self::assertCount(1, self::$db->fetchAllAssociative(
            'SELECT id FROM ' . VL_DB_PREFIX . 'orders WHERE subscription_id = ?',
            [self::STRIPE_SUB_ID],
        ), 'Only the signup order may exist.');
    }

    public function testAnUnpaidCheckoutSessionGrantsNothingUntilTheMoneyArrives(): void
    {
        $event                                     = $this->checkoutEvent();
        $event['data']['object']['payment_status'] = 'unpaid';
        $this->sendEvent($event);
        self::assertSame('', $this->subscriptionStatus());

        $event['type']                             = 'checkout.session.async_payment_succeeded';
        $event['data']['object']['payment_status'] = 'paid';
        $this->sendEvent($event);
        self::assertSame('active', $this->subscriptionStatus());
    }

    public function testADuplicateCheckoutEventCreatesOneSubscriptionAndOneOrder(): void
    {
        $this->sendEvent($this->checkoutEvent());
        $this->sendEvent($this->checkoutEvent());

        self::assertSame(1, $this->countRows('user_subscriptions', 'gateway_subscription_id'));
        self::assertSame(1, $this->countRows('orders', 'subscription_id'));
    }

    public function testTheWebhookOrderCarriesTheCustomerEmail(): void
    {
        $this->sendEvent($this->checkoutEvent());

        $billing = json_decode((string) self::$db->fetchOne(
            'SELECT billing FROM ' . VL_DB_PREFIX . 'orders WHERE subscription_id = ?',
            [self::STRIPE_SUB_ID],
        ), true);

        self::assertSame(
            self::$db->fetchOne('SELECT email FROM ' . VL_DB_PREFIX . 'users WHERE id = ?', [$this->userId()]),
            $billing['email'],
            'The public cancellation page finds the contract by this address.',
        );
    }

    public function testARepeatedCancellationNoticeKeepsTheCancellation(): void
    {
        $this->sendEvent($this->checkoutEvent());
        $this->sendEvent($this->subscriptionUpdatedEvent('active', true));
        self::assertSame('cancelling', $this->subscriptionStatus());

        $this->sendEvent($this->subscriptionUpdatedEvent('active', true));
        self::assertSame('cancelling', $this->subscriptionStatus());

        // The customer resumed the subscription in the Stripe portal.
        $this->sendEvent($this->subscriptionUpdatedEvent('active', false));
        self::assertSame('active', $this->subscriptionStatus());
    }

    public function testALateUpdateDoesNotReviveACancelledSubscription(): void
    {
        $this->sendEvent($this->checkoutEvent());
        $this->sendEvent([
            'type' => 'customer.subscription.deleted',
            'data' => ['object' => ['id' => self::STRIPE_SUB_ID, 'status' => 'canceled']],
        ]);

        $this->sendEvent($this->subscriptionUpdatedEvent('active', false));

        self::assertSame('cancelled', $this->subscriptionStatus());
        self::assertNotContains(self::PLAN_TAG, $this->subscriberTags());
    }

    public function testThePaidInvoiceRevivesATrialTheSweepAlreadyExpired(): void
    {
        $this->sendEvent($this->checkoutEvent());
        self::$db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            ['status' => 'expired', 'expires_at' => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')],
            ['gateway_subscription_id' => self::STRIPE_SUB_ID],
        );
        self::$db->executeStatement('DELETE FROM ' . VL_DB_PREFIX . 'newsletter_subscriber_tags WHERE tag = ?', [self::PLAN_TAG]);

        $this->sendEvent($this->invoicePaidEvent(999, 'in_first_real'));

        self::assertSame('active', $this->subscriptionStatus());
        self::assertContains(self::PLAN_TAG, $this->subscriberTags());
        self::assertGreaterThan(date('Y-m-d H:i:s'), $this->subscriptionField('expires_at'));
    }

    public function testARenewalChargedShortlyBeforeThePeriodEndIsNotLost(): void
    {
        $this->sendEvent($this->checkoutEvent());
        $end = (new \DateTimeImmutable('+2 hours'))->format('Y-m-d H:i:s');
        self::$db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            ['expires_at' => $end],
            ['gateway_subscription_id' => self::STRIPE_SUB_ID],
        );

        $this->sendEvent($this->invoicePaidEvent(999, 'in_early'));
        $renewed = $this->subscriptionField('expires_at');
        self::assertGreaterThan((new \DateTimeImmutable('+20 days'))->format('Y-m-d H:i:s'), $renewed);

        $this->sendEvent($this->invoicePaidEvent(999, 'in_early'));
        self::assertSame($renewed, $this->subscriptionField('expires_at'), 'A redelivery must not add a period.');
    }

    public function testAPaidInvoiceSettlesAnEarlierPlanChange(): void
    {
        $this->sendEvent($this->checkoutEvent());
        self::$db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            ['previous_plan_id' => $this->planId()],
            ['gateway_subscription_id' => self::STRIPE_SUB_ID],
        );

        $this->sendEvent($this->invoicePaidEvent(999, 'in_after_change'));

        self::assertSame('', $this->subscriptionField('previous_plan_id'));
    }

    private function countRows(string $table, string $column): int
    {
        return (int) self::$db->fetchOne(
            'SELECT COUNT(*) FROM ' . VL_DB_PREFIX . $table . ' WHERE ' . $column . ' = ?',
            [self::STRIPE_SUB_ID],
        );
    }

    private function subscriptionField(string $column): string
    {
        return (string) self::$db->fetchOne(
            'SELECT ' . $column . ' FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [self::STRIPE_SUB_ID],
        );
    }

    /** @return array<string, mixed> */
    private function subscriptionUpdatedEvent(string $status, bool $cancelAtPeriodEnd): array
    {
        return [
            'type' => 'customer.subscription.updated',
            'data' => ['object' => [
                'id'                   => self::STRIPE_SUB_ID,
                'status'               => $status,
                'cancel_at_period_end' => $cancelAtPeriodEnd,
            ]],
        ];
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
     * @return array<string, mixed>
     */
    private function invoicePaidEvent(int $amountPaid, string $invoiceId): array
    {
        return [
            'type' => 'invoice.paid',
            'data' => ['object' => [
                'id'           => $invoiceId,
                'subscription' => self::STRIPE_SUB_ID,
                'customer'     => 'cus_e2e_test',
                'amount_paid'  => $amountPaid,
                'currency'     => 'eur',
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceFailedEvent(int $amountDue): array
    {
        return [
            'type' => 'invoice.payment_failed',
            'data' => ['object' => [
                'id'             => 'in_e2e_failed',
                'subscription'   => self::STRIPE_SUB_ID,
                'customer'       => 'cus_e2e_test',
                'amount_due'     => $amountDue,
                'currency'       => 'eur',
                'billing_reason' => 'subscription_update',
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
        self::$db->executeStatement("DELETE FROM {$prefix}newsletter_subscriber_tags WHERE tag = ?", ['rollback-tag']);
        self::$db->executeStatement("DELETE FROM {$prefix}membership_plans WHERE slug LIKE 'rollback-%'");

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

    public function testAPlanChangeCoveredByCreditIsSettledWithoutARenewal(): void
    {
        $this->sendEvent($this->checkoutEvent());
        self::$db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            ['previous_plan_id' => $this->planId()],
            ['gateway_subscription_id' => self::STRIPE_SUB_ID],
        );
        $periodEnd = $this->subscriptionField('expires_at');

        $event = $this->invoicePaidEvent(0, 'in_downgrade');

        $event['data']['object']['billing_reason'] = 'subscription_update';
        $this->sendEvent($event);

        self::assertSame('', $this->subscriptionField('previous_plan_id'));
        self::assertSame($periodEnd, $this->subscriptionField('expires_at'));
    }
}
