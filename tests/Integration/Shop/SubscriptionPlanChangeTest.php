<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Shop;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Slim\App;
use ValeApp\Application\Mail\MailService;
use ValeApp\Application\Membership\SubscriptionService;
use ValeApp\Domain\Mail\Port\MailInterface;
use ValeApp\Domain\Mail\ValueObject\MailMessage;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Infrastructure\Payment\PayPalGateway;
use ValeApp\Infrastructure\Payment\StripeGateway;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Theme\ThemeManager;
use ValeApp\Infrastructure\Translation\Translator;

/**
 * A plan change updates the Stripe subscription and the local record in one
 * step, including the tag the subscriber carries.
 */
#[CoversNothing]
final class SubscriptionPlanChangeTest extends TestCase
{
    private const GATEWAY_ID  = 'sub_plan_change_test';
    private const PAYPAL_ID   = 'I-PLANCHANGE-TEST';
    private const APPROVED_ID = 'I-PLANCHANGE-APPROVED';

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

        self::assertNotEmpty(
            $service->changePlanOptions(['gateway' => 'paypal', 'status' => 'active', 'plan_id' => $planA->getId()]),
            'PayPal subscribers can schedule a change for the next period.',
        );
        self::assertSame([], $service->changePlanOptions(['gateway' => 'stripe', 'status' => 'cancelling']));
    }

    public function testPayPalPlanChangeIsScheduledForTheEndOfThePeriod(): void
    {
        [$userId, $planA, $planB] = $this->fixture();

        $service = $this->serviceStub($calls);
        $service->createSubscription($userId, $planA, 'paypal', self::PAYPAL_ID, 'active');

        self::assertSame('scheduled', $service->requestPlanChange($userId, $planB, 1999, 'EUR'));

        self::assertSame($planA->getId(), (int) $this->subscriptionFieldFor(self::PAYPAL_ID, 'plan_id'), 'Billing stays on the current plan.');
        self::assertSame($planB->getId(), (int) $this->subscriptionFieldFor(self::PAYPAL_ID, 'pending_plan_id'));
        self::assertNotNull($this->subscriptionFieldFor(self::PAYPAL_ID, 'pending_plan_effective_at'));
        self::assertSame($planB->getId(), (int) $service->findPendingPlanByUserId($userId)?->getId());

        self::assertTrue($service->cancelScheduledPlanChange($userId));
        self::assertNull($this->subscriptionFieldFor(self::PAYPAL_ID, 'pending_plan_id'));
        self::assertNull($service->findPendingPlanByUserId($userId));
        self::assertSame([], $calls, 'Scheduling must not call PayPal.');
    }

    public function testTerminatingATrialSubscriptionKillsItImmediately(): void
    {
        [$userId, $planA, $planB] = $this->fixture();

        $calls  = [];
        $stripe = new StripeGateway('sk_test_terminate', '', [], function (string $method, string $url) use (&$calls): array {
            $calls[] = $method . ' ' . parse_url($url, PHP_URL_PATH);

            return $this->respond(['id' => self::GATEWAY_ID, 'status' => 'canceled']);
        });

        $container = $this->app->getContainer();
        $service   = new SubscriptionService(
            $container->get(DbalConnection::class),
            $container->get(\ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface::class),
            $container->get(PlanRepositoryInterface::class),
            $stripe,
            null,
            null,
        );

        $service->createSubscription($userId, $planA, 'stripe', self::GATEWAY_ID, 'trialing', new \DateTimeImmutable('+3 days'));
        $service->assignTrialTag($this->subscriber($userId), $planA);

        $service->terminateByUserId($userId);

        self::assertSame('cancelled', (string) $this->subscriptionField('status'), 'Terminate must kill a trial immediately.');
        self::assertNull($this->subscriptionField('trial_ends_at'));
        self::assertSame(0, (int) $this->subscriptionField('cancel_at_period_end'));
        self::assertSame(['DELETE /v1/subscriptions/' . self::GATEWAY_ID], $calls);

        $tags = $this->subscriberTags($userId);
        self::assertNotContains('plan-a-tag', $tags);
        self::assertNotContains('plan-a-trial', $tags);
    }

    public function testSwitchingFromATrialToAPlanWithoutTrialStartsBillingNow(): void
    {
        [$userId, $planA, $planB] = $this->fixture();

        $bodies = [];
        $stripe = new StripeGateway('sk_test_trial_end', '', [], function (string $method, string $url, array $headers = [], ?string $body = null) use (&$bodies): array {
            if ($method === 'GET') {
                return $this->respond([
                    'id'    => self::GATEWAY_ID,
                    'items' => ['data' => [['id' => 'si_trial_1', 'price' => ['product' => 'prod_trial_1']]]],
                ]);
            }

            $bodies[] = (string) $body;

            return $this->respond(['id' => self::GATEWAY_ID, 'status' => 'active']);
        });

        $container = $this->app->getContainer();
        $service   = new SubscriptionService(
            $container->get(DbalConnection::class),
            $container->get(\ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface::class),
            $container->get(PlanRepositoryInterface::class),
            $stripe,
            null,
            null,
        );

        $service->createSubscription($userId, $planA, 'stripe', self::GATEWAY_ID, 'trialing', new \DateTimeImmutable('+3 days'));
        $service->assignTrialTag($this->subscriber($userId), $planA);

        $service->changePlan($userId, $planB, 499, 'EUR');

        $update = [];
        parse_str($bodies[0] ?? '', $update);

        self::assertSame('now', $update['trial_end'] ?? null, 'Stripe must end the trial so the first invoice is issued now.');
        self::assertSame('active', (string) $this->subscriptionField('status'));
        self::assertNull($this->subscriptionField('trial_ends_at'));
        self::assertNotNull($this->subscriptionField('expires_at'));
        self::assertContains('plan-b-tag', $this->subscriberTags($userId));
        self::assertNotContains('plan-a-trial', $this->subscriberTags($userId));
    }

    public function testAFailedInvoiceRollsThePlanBack(): void
    {
        [$userId, $planA, $planB] = $this->fixture();

        $bodies = [];
        $stripe = new StripeGateway('sk_test_rollback', '', [], function (string $method, string $url, array $headers = [], ?string $body = null) use (&$bodies): array {
            if ($method === 'GET') {
                return $this->respond([
                    'id'    => self::GATEWAY_ID,
                    'items' => ['data' => [['id' => 'si_rb', 'price' => ['product' => 'prod_rb']]]],
                ]);
            }

            $bodies[] = (string) $body;

            return $this->respond(['id' => self::GATEWAY_ID, 'status' => 'active']);
        });

        $container = $this->app->getContainer();
        $service   = new SubscriptionService(
            $container->get(DbalConnection::class),
            $container->get(\ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface::class),
            $container->get(PlanRepositoryInterface::class),
            $stripe,
            null,
            null,
        );

        $service->createSubscription($userId, $planA, 'stripe', self::GATEWAY_ID, 'active');
        $service->assignPlanTag($this->subscriber($userId), $planA);
        $service->changePlan($userId, $planB, 1999, 'EUR');

        self::assertSame($planA->getId(), (int) $this->subscriptionField('previous_plan_id'));

        // Stripe could not collect the proration invoice for the new plan.
        self::assertTrue($service->rollbackPlanChange(self::GATEWAY_ID, 'EUR'));

        self::assertSame($planA->getId(), (int) $this->subscriptionField('plan_id'));
        self::assertNull($this->subscriptionField('previous_plan_id'));

        $tags = $this->subscriberTags($userId);
        self::assertContains('plan-a-tag', $tags);
        self::assertNotContains('plan-b-tag', $tags);

        $rollbackBody = [];
        parse_str((string) end($bodies), $rollbackBody);
        self::assertSame('999', $rollbackBody['items'][0]['price_data']['unit_amount'] ?? null, 'The rollback must go back to the old price.');

        self::assertFalse($service->rollbackPlanChange(self::GATEWAY_ID, 'EUR'), 'A second rollback has nothing to revert.');
    }

    public function testAScheduledChangeUsesTheTrialEndDate(): void
    {
        [$userId, $planA, $planB] = $this->fixture();

        $service  = $this->serviceStub($calls);
        $trialEnd = new \DateTimeImmutable('+7 days');
        $service->createSubscription($userId, $planA, 'paypal', self::PAYPAL_ID, 'trialing', $trialEnd);

        $service->requestPlanChange($userId, $planB, 1999, 'EUR');

        self::assertSame(
            $trialEnd->format('Y-m-d H:i:s'),
            $this->subscriptionFieldFor(self::PAYPAL_ID, 'pending_plan_effective_at'),
        );
    }

    public function testAScheduledChangeIsNotAppliedBeforeItsDate(): void
    {
        [$userId, $planA, $planB] = $this->fixture();

        $service = $this->serviceStub($calls);
        $service->createSubscription($userId, $planA, 'paypal', self::PAYPAL_ID, 'active');
        $service->requestPlanChange($userId, $planB, 1999, 'EUR');

        self::assertSame(0, $service->processScheduledPlanChanges());
        self::assertSame('active', (string) $this->subscriptionFieldFor(self::PAYPAL_ID, 'status'));
        self::assertSame($planB->getId(), (int) $this->subscriptionFieldFor(self::PAYPAL_ID, 'pending_plan_id'));
    }

    public function testThePayPalAgreementIsClosedBeforeTheTrialCanCharge(): void
    {
        [$userId, $planA, $planB] = $this->fixture();

        $paypalCalls = [];
        $paypal      = new PayPalGateway('client', 'secret', true, '', '', '', function (string $method, string $url) use (&$paypalCalls): array {
            $paypalCalls[] = parse_url($url, PHP_URL_PATH);

            if (str_contains($url, '/oauth2/token')) {
                return $this->respond(['access_token' => 'fake', 'expires_in' => 3600]);
            }

            return $this->respond([]);
        });

        $mailer = $this->createMock(MailInterface::class);
        $mailer->expects(self::once())->method('send')->with(self::callback(static function (MailMessage $message): bool {
            return str_contains($message->subject, 'Approve') && str_contains($message->htmlBody, 'Plan B');
        }));

        $container   = $this->app->getContainer();
        $mailService = new MailService(
            $mailer,
            $container->get(\Slim\Views\Twig::class),
            $container->get(DbalSettingsRepository::class),
            $container->get(Translator::class),
            $container->get(ThemeManager::class),
        );

        $service  = $this->serviceStub($calls, $paypal, $mailService);
        $trialEnd = new \DateTimeImmutable('+12 hours');

        $service->createSubscription($userId, $planA, 'paypal', self::PAYPAL_ID, 'trialing', $trialEnd);
        $service->assignPlanTag($this->subscriber($userId), $planA);
        $service->requestPlanChange($userId, $planB, 1999, 'EUR');

        // The trial ends within the lead window, so the agreement is closed
        // before PayPal can charge the old plan.
        self::assertSame(1, $service->processScheduledPlanChanges());
        self::assertSame('cancelling', (string) $this->subscriptionFieldFor(self::PAYPAL_ID, 'status'));
        self::assertSame($planA->getId(), (int) $this->subscriptionFieldFor(self::PAYPAL_ID, 'plan_id'), 'The plan itself does not change until approval.');
        self::assertSame($planB->getId(), (int) $this->subscriptionFieldFor(self::PAYPAL_ID, 'pending_plan_id'));
        self::assertSame($trialEnd->format('Y-m-d H:i:s'), (string) $this->subscriptionFieldFor(self::PAYPAL_ID, 'expires_at'), 'Access must last until the trial ends.');
        self::assertContains('/v1/payments/billing-agreements/' . self::PAYPAL_ID . '/cancel', $paypalCalls);

        self::assertSame(0, $service->processScheduledPlanChanges(), 'A closed agreement must not be cancelled twice.');

        self::$db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            ['expires_at' => '2020-01-01 00:00:00'],
            ['gateway_subscription_id' => self::PAYPAL_ID],
        );

        self::assertSame(1, $service->processScheduledPlanChanges());
        self::assertSame('expired', (string) $this->subscriptionFieldFor(self::PAYPAL_ID, 'status'));
        self::assertNull($this->subscriptionFieldFor(self::PAYPAL_ID, 'pending_plan_id'));
        self::assertNotContains('plan-a-tag', $this->subscriberTags($userId));
    }

    public function testSchedulingWithoutAnUpcomingPeriodFails(): void
    {
        [$userId, $planA, $planB] = $this->fixture();

        self::$db->insert(VL_DB_PREFIX . 'user_subscriptions', [
            'user_id'                 => $userId,
            'plan_id'                 => $planA->getId(),
            'gateway'                 => 'paypal',
            'gateway_subscription_id' => self::PAYPAL_ID,
            'status'                  => 'active',
            'expires_at'              => '2020-01-01 00:00:00',
            'created_at'              => date('Y-m-d H:i:s'),
            'updated_at'              => date('Y-m-d H:i:s'),
        ]);

        $service = $this->serviceStub($calls);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no upcoming renewal');

        $service->requestPlanChange($userId, $planB, 1999, 'EUR');
    }

    public function testScheduledPayPalChangeClosesTheAgreementWhenThePeriodEnds(): void
    {
        [$userId, $planA, $planB] = $this->fixture();

        $paypalCalls = [];
        $paypal      = new PayPalGateway('client', 'secret', true, '', '', '', function (string $method, string $url) use (&$paypalCalls): array {
            $paypalCalls[] = parse_url($url, PHP_URL_PATH);

            if (str_contains($url, '/oauth2/token')) {
                return $this->respond(['access_token' => 'fake', 'expires_in' => 3600]);
            }

            return $this->respond([]);
        });

        $mailer = $this->createMock(MailInterface::class);
        $mailer->expects(self::once())->method('send')->with(self::callback(static function (MailMessage $message): bool {
            return str_contains($message->to, '@')
                && str_contains($message->subject, 'Approve')
                && str_contains($message->htmlBody, 'Plan B')
                && str_contains($message->htmlBody, 'Waiting for approval');
        }));

        $container   = $this->app->getContainer();
        $mailService = new MailService(
            $mailer,
            $container->get(\Slim\Views\Twig::class),
            $container->get(DbalSettingsRepository::class),
            $container->get(Translator::class),
            $container->get(ThemeManager::class),
        );

        $service = $this->serviceStub($calls, $paypal, $mailService);
        $service->createSubscription($userId, $planA, 'paypal', self::PAYPAL_ID, 'active');
        $service->assignPlanTag($this->subscriber($userId), $planA);

        $service->requestPlanChange($userId, $planB, 1999, 'EUR');

        self::$db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            ['pending_plan_effective_at' => '2020-01-01 00:00:00'],
            ['gateway_subscription_id' => self::PAYPAL_ID],
        );

        self::assertSame(1, $service->processScheduledPlanChanges());

        self::assertSame('expired', (string) $this->subscriptionFieldFor(self::PAYPAL_ID, 'status'));
        self::assertNull($this->subscriptionFieldFor(self::PAYPAL_ID, 'pending_plan_effective_at'));
        self::assertSame($planB->getId(), (int) $this->subscriptionFieldFor(self::PAYPAL_ID, 'pending_plan_id'), 'The intended plan is kept until it is approved.');
        self::assertNotContains('plan-a-tag', $this->subscriberTags($userId));
        self::assertContains('/v1/payments/billing-agreements/' . self::PAYPAL_ID . '/cancel', $paypalCalls);

        self::assertSame($planB->getId(), (int) $service->findPendingPlanByUserId($userId)?->getId());

        $service->createSubscription($userId, $planB, 'paypal', self::APPROVED_ID, 'active');
        self::assertNull($service->findPendingPlanByUserId($userId), 'Approving the plan clears the pending change.');
    }

    /**
     * @param list<string>|null $calls
     */
    private function serviceStub(?array &$calls, ?PayPalGateway $paypal = null, ?MailService $mail = null): SubscriptionService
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
            $paypal,
            $mail,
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
            ['plan_interval' => 'monthly', 'price' => '9.99', 'tag' => 'plan-a-tag', 'trial_days' => 3, 'trial_tag' => 'plan-a-trial'],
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
        return $this->subscriptionFieldFor(self::GATEWAY_ID, $column);
    }

    private function subscriptionFieldFor(string $gatewayId, string $column): mixed
    {
        $value = self::$db->fetchOne(
            'SELECT ' . $column . ' FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ? ORDER BY id DESC LIMIT 1',
            [$gatewayId],
        );

        return $value === false ? null : $value;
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
        self::$db->executeStatement(
            'DELETE FROM ' . $prefix . 'user_subscriptions WHERE gateway_subscription_id IN (?, ?, ?)',
            [self::GATEWAY_ID, self::PAYPAL_ID, self::APPROVED_ID],
        );
        self::$db->executeStatement('DELETE FROM ' . $prefix . 'newsletter_subscriber_tags WHERE tag IN (?, ?, ?)', ['plan-a-tag', 'plan-b-tag', 'plan-a-trial']);
        self::$db->executeStatement("DELETE FROM {$prefix}membership_plans WHERE slug LIKE 'plan-b-%' OR slug LIKE 'lifetime-%'");
    }
}
